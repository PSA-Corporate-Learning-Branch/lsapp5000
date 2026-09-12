<?php

/**
 * Shared helpers for the analytics/ sub-app pages (#424): query-string state
 * (range + source), a query-string builder that preserves it, course-name
 * lookup, and the common sidebar. Pages bootstrap themselves (auth.php,
 * db_connection.php, analytics_db.php) and call requireAuth() — read access is
 * role 0, this is "view" data about our own content. Functions take explicit
 * parameters; nothing here relies on caller scope.
 */

require_once __DIR__ . '/analytics_db.php';
require_once __DIR__ . '/analytics_chart.php';

/**
 * Resolve the common query-string state.
 *
 * @param array<string, mixed> $query $_GET
 * @return array{range: array{preset: string, from: string, to: string, label: string}, source: string, sources: array<string, array<string, mixed>>, settings: array{horizon_days: int, retention_days: int, ignore_usernames: list<string>, ignore_paths: list<string>}, identifiable_from: string, approx_note: string}
 */
function analyticsPageState(array $query): array
{
    $sources = analyticsLogSources();
    $source = (string)($query['source'] ?? '');
    if ($source !== '' && !isset($sources[$source])) {
        $source = '';
    }
    $settings = analyticsLoadSettings();
    $identifiableFrom = analyticsIdentifiableFrom(null, $settings['horizon_days']);
    return [
        'range' => analyticsRange((string)($query['range'] ?? '30d'), analyticsDateParam($query['from'] ?? null), analyticsDateParam($query['to'] ?? null)),
        'source' => $source,
        'sources' => $sources,
        'settings' => $settings,
        'identifiable_from' => $identifiableFrom,
        'approx_note' => 'Unique visitors before ' . date('j M Y', strtotime($identifiableFrom)) . ' are counted per period from frozen rollups (visitor keys are removed after '
            . $settings['horizon_days'] . ' days), so people who return across periods count more than once — read ≈ figures as an upper bound.',
    ];
}

/**
 * "≈" marker for an approximate figure, with the explanation on hover.
 */
function analyticsApproxMark(bool $approx, string $note): string
{
    return $approx ? '<abbr title="' . htmlspecialchars($note) . '" class="text-decoration-none">≈</abbr>' : '';
}

/**
 * Render a unique-visitor figure.
 *
 * Three states, and the third is the point: a count whose underlying visitor
 * keys were destroyed before the data behind it changed cannot be recomputed,
 * so we show "unknown" rather than a number we know the data no longer
 * supports. `$row['visitors_known'] === false` marks those (see month_state).
 *
 * @param array<string, mixed> $row
 */
function analyticsVisitorsCell(array $row, string $approxNote = ''): string
{
    if (array_key_exists('visitors_known', $row) && $row['visitors_known'] === false) {
        return '<abbr title="Unavailable: identifying data needed for this count was removed, or attribution changed after de-identification. This can follow a sanitized backup restore or identity expiry during an import outage. Hit counts are unaffected." class="text-decoration-none text-body-secondary">&mdash;</abbr>';
    }
    return analyticsApproxMark(!empty($row['visitors_approx']), $approxNote) . number_format((int)$row['visitors']);
}

/**
 * Query string carrying the current range/source, with overrides.
 *
 * @param array{range: array{preset: string, from: string, to: string, label: string}, source: string} $state
 * @param array<string, string|int|null> $overrides
 */
function analyticsQs(array $state, array $overrides = []): string
{
    $params = ['range' => $state['range']['preset']];
    if ($state['range']['preset'] === 'custom') {
        $params['from'] = $state['range']['from'];
        $params['to'] = $state['range']['to'];
    }
    if ($state['source'] !== '') {
        $params['source'] = $state['source'];
    }
    foreach ($overrides as $k => $v) {
        if ($v === null || $v === '') {
            unset($params[$k]);
        } else {
            $params[$k] = (string)$v;
        }
    }
    return http_build_query($params);
}

/**
 * course_id => course_name for a set of ids (main DB). Nulls (unattributed
 * rows from array_column) are skipped.
 *
 * @param list<string|null> $ids
 * @return array<string, string>
 */
function analyticsCourseNames(PDO $db, array $ids): array
{
    $ids = array_values(array_unique(array_filter($ids, fn($i) => $i !== null && $i !== '')));
    if ($ids === []) {
        return [];
    }
    $out = [];
    foreach (array_chunk($ids, 400) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("SELECT course_id, course_name FROM courses WHERE course_id IN ($ph)");
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string)$r['course_id']] = (string)$r['course_name'];
        }
    }
    return $out;
}

/**
 * The sub-app sidebar: navigation, range + source filter form, source status.
 *
 * @param array{range: array{preset: string, from: string, to: string, label: string}, source: string, sources: array<string, array<string, mixed>>} $state
 * @param array<string, array<string, mixed>> $status analyticsSourceStatus()
 */
function analyticsRenderSidebar(string $base, string $active, array $state, array $status, string $formAction): void
{
    $nav = [
        'index' => ['Overview', 'index.php', 'bi-speedometer2'],
        'pages' => ['Pages', 'pages.php', 'bi-file-earmark-text'],
        'ministries' => ['Ministries', 'ministries.php', 'bi-building'],
        'unattributed' => ['Unattributed', 'unattributed.php', 'bi-question-circle'],
        'attribution' => ['Attribution rules', 'attribution.php', 'bi-diagram-3'],
        'beacon' => ['Beacon (drop-in)', 'beacon.php', 'bi-broadcast'],
    ];
    $qs = analyticsQs($state);
    ?>
    <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
        <h2 class="h6 mb-3">Analytics</h2>
        <nav aria-label="Analytics sections" class="mb-4">
            <ul class="nav flex-column">
                <?php foreach ($nav as $key => [$label, $file, $icon]) : ?>
                <li class="nav-item">
                    <a class="nav-link px-0 py-1 <?= $active === $key ? 'fw-semibold' : '' ?>" <?= $active === $key ? 'aria-current="page"' : '' ?>
                       href="<?= $base ?>/analytics/<?= $file ?>?<?= htmlspecialchars($qs) ?>">
                        <i class="bi <?= $icon ?> me-1" aria-hidden="true"></i><?= $label ?>
                    </a>
                </li>
                <?php endforeach; ?>
            </ul>
        </nav>

        <h3 class="h6 mb-2">Filters</h3>
        <form method="get" action="<?= htmlspecialchars($formAction) ?>" class="mb-4">
            <?php foreach ($_GET as $k => $v) :
                if (in_array($k, ['range', 'from', 'to', 'source', 'page'], true) || !is_string($v)) {
                    continue;
                } ?>
            <input type="hidden" name="<?= htmlspecialchars((string)$k) ?>" value="<?= htmlspecialchars($v) ?>">
            <?php endforeach; ?>
            <div class="mb-2">
                <label for="f-range" class="form-label small mb-1">Date range</label>
                <select id="f-range" name="range" class="form-select form-select-sm">
                    <?php foreach (['30d' => 'Last 30 days', '90d' => 'Last 90 days', '365d' => 'Last 12 months', 'all' => 'All time', 'custom' => 'Custom…'] as $k => $label) : ?>
                    <option value="<?= $k ?>" <?= $state['range']['preset'] === $k ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($state['range']['preset'] === 'custom') : ?>
            <div class="mb-2">
                <label for="f-from" class="form-label small mb-1">From</label>
                <input type="date" id="f-from" name="from" value="<?= htmlspecialchars($state['range']['from']) ?>" class="form-control form-control-sm">
            </div>
            <div class="mb-2">
                <label for="f-to" class="form-label small mb-1">To</label>
                <input type="date" id="f-to" name="to" value="<?= htmlspecialchars($state['range']['to']) ?>" class="form-control form-control-sm">
            </div>
            <?php endif; ?>
            <?php if (count($state['sources']) > 1) : ?>
            <div class="mb-2">
                <label for="f-source" class="form-label small mb-1">Source</label>
                <select id="f-source" name="source" class="form-select form-select-sm">
                    <option value="">All sources</option>
                    <?php foreach ($state['sources'] as $key => $s) : ?>
                    <option value="<?= htmlspecialchars($key) ?>" <?= $state['source'] === $key ? 'selected' : '' ?>><?= htmlspecialchars($s['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <button type="submit" class="btn btn-sm btn-primary">Apply</button>
        </form>

        <h3 class="h6 mb-2">Sources<?php if (isSuperUser()) :
            ?> <a href="<?= $base ?>/settings/analytics.php" class="small fw-normal ms-1">settings</a><?php
                                   endif; ?></h3>
        <ul class="list-unstyled small mb-0">
            <?php foreach ($status as $key => $s) : ?>
            <li class="mb-2">
                <div class="fw-semibold"><?= htmlspecialchars($s['label']) ?></div>
                <?php if (!$s['enabled']) : ?>
                <div class="text-body-secondary">Not configured</div>
                <?php elseif (!$s['readable']) : ?>
                <div class="text-danger">Log folder not readable</div>
                <?php else : ?>
                <div class="text-body-secondary">
                    <?= number_format($s['hits']) ?> hits stored<br>
                    <?php if ($s['last_ingested_ts']) : ?>
                    ingested to <?= htmlspecialchars(date('j M H:i', strtotime($s['last_ingested_ts'] . ' UTC'))) ?>
                    <?php else : ?>
                    nothing ingested yet
                    <?php endif; ?>
                    <?php if (!empty($s['last_run']['error'])) : ?>
                    <br><span class="text-danger"><?= htmlspecialchars((string)$s['last_run']['error']) ?></span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php
}
