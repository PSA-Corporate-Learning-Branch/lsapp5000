<?php

/**
 * Dashboard layout persistence (#264).
 *
 * The DB half of the dashboard widget system. The pure registry/encode/decode
 * layer lives in dashboard_widgets.php and knows nothing about storage; this
 * file is the only place that touches people.dashboard_widgets.
 *
 * Takes IDIR as the service argument and resolves to the people.id FK
 * internally, matching every post-#108 service.
 */

require_once __DIR__ . '/dashboard_widgets.php';
require_once __DIR__ . '/people_picker_service.php';

/**
 * Read a person's stored layout string. Returns null when they have never
 * customized (which resolveDashboardLayout() renders as the default) or when
 * the IDIR matches no person.
 *
 * Read fresh rather than from getCurrentUser()'s cached people row: that row is
 * snapshotted at login, so it would serve a stale layout for the rest of the
 * session after a save.
 */
function getDashboardLayoutRaw(PDO $db, string $idir): ?string
{
    $stmt = $db->prepare('SELECT dashboard_widgets FROM people WHERE idir = ? COLLATE NOCASE');
    $stmt->execute([$idir]);
    $value = $stmt->fetchColumn();
    if ($value === false || $value === null || $value === '') {
        return null;
    }
    return (string)$value;
}

/**
 * Persist a layout for a person. An empty layout is stored as the 'none'
 * sentinel, not NULL — "I removed every widget" must survive as a choice rather
 * than decaying back into the default on the next page load.
 *
 * @param list<array{slug: string, width: int}> $layout
 * @return array{message: string, type: string}
 */
function saveDashboardLayout(PDO $db, string $idir, array $layout): array
{
    $personId = resolvePersonId($db, $idir);
    if ($personId === null) {
        return ['message' => 'Your profile could not be found, so the layout was not saved.', 'type' => 'danger'];
    }

    $stmt = $db->prepare('UPDATE people SET dashboard_widgets = ? WHERE id = ?');
    $stmt->execute([encodeDashboardLayout($layout), $personId]);

    if ($layout === []) {
        return ['message' => 'Dashboard layout saved — every widget is hidden.', 'type' => 'success'];
    }

    $count = count($layout);
    return ['message' => "Dashboard layout saved — $count widget" . ($count === 1 ? '' : 's') . '.', 'type' => 'success'];
}

/**
 * Clear a person's layout, returning them to the default. NULL (not 'none') is
 * the "never customized" state, so this genuinely undoes customization rather
 * than storing an empty choice.
 *
 * @return array{message: string, type: string}
 */
function resetDashboardLayout(PDO $db, string $idir): array
{
    $personId = resolvePersonId($db, $idir);
    if ($personId === null) {
        return ['message' => 'Your profile could not be found, so the layout was not reset.', 'type' => 'danger'];
    }

    $db->prepare('UPDATE people SET dashboard_widgets = NULL WHERE id = ?')->execute([$personId]);
    return ['message' => 'Dashboard reset to the default layout.', 'type' => 'success'];
}
