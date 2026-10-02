<?php

/**
 * Course sidebar facts (#509): the Scheduling facts, the People block's
 * partners, and History (who requested and last modified the course, plus
 * its effective date, responsibility and service line).
 *
 * courseFactsLoad() does the three lookups that used to run at the top of
 * course.php; courseFacts() is a pure function deciding what each block shows;
 * the renderers present it. The two History person cards share one renderer
 * (they were copy-pasted). Escaping contract (#391): data is raw, the
 * template escapes once.
 */

require_once __DIR__ . '/../helpers.php'; // docInfoIcon(), profilePlaceholder()

/**
 * @param array<string, mixed> $course
 * @return array<string, mixed> courseFacts() output
 */
function courseFactsLoad(PDO $db, array $course): array
{
    $person = static function (mixed $personId) use ($db): ?array {
        if (empty($personId)) {
            return null;
        }
        $stmt = $db->prepare("SELECT idir, name, preferred_name, last_name, title, profile_image FROM people WHERE id = ?");
        $stmt->execute([$personId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    };

    $stmt = $db->prepare("
        SELECT dp.id, dp.name, dp.status
        FROM development_partners dp
        INNER JOIN courses_development_partners cdp ON dp.id = cdp.development_partner_id
        WHERE cdp.course_id = ?
        ORDER BY dp.name
    ");
    $stmt->execute([(string)$course['course_id']]);

    return courseFacts(
        $course,
        $person($course['requested_by_person_id'] ?? null),
        $person($course['modified_by_person_id'] ?? null),
        $stmt->fetchAll(PDO::FETCH_ASSOC)
    );
}

/**
 * @param array<string, mixed> $course
 * @param array<string, mixed>|null $requestedBy A people row
 * @param array<string, mixed>|null $modifiedBy A people row
 * @param list<array<string, mixed>> $devPartners
 * @return array{
 *     scheduling: ?array{duration: string, times: ?array{start: string, end: string}, enrollment: ?array{min: int, max: int}},
 *     partner: ?array{id: int, name: string},
 *     devPartners: list<array{id: string, name: string, status: string}>,
 *     history: ?array{requested: ?array{date: string, imported: bool, person: ?array{idir: string, name: string, title: string, hasPhoto: bool}}, modified: ?array{date: string, person: ?array{idir: string, name: string, title: string, hasPhoto: bool}}, rows: list<array{label: string, value: string}>}
 * }
 */
function courseFacts(array $course, ?array $requestedBy, ?array $modifiedBy, array $devPartners): array
{
    $text = static fn (string $field): string => (string)($course[$field] ?? '');
    $card = static fn (?array $p): ?array => $p === null ? null : [
        'idir' => (string)$p['idir'],
        'name' => displayName($p),
        'title' => (string)($p['title'] ?? ''),
        'hasPhoto' => !empty($p['profile_image']),
    ];

    $scheduling = null;
    if ($text('class_days') || $text('start_time') || $text('end_time') || $text('min_enroll') || $text('max_enroll')) {
        $scheduling = [
            'duration' => $text('class_days'),
            'times' => ($text('start_time') || $text('end_time')) ? ['start' => $text('start_time'), 'end' => $text('end_time')] : null,
            'enrollment' => ($text('min_enroll') || $text('max_enroll'))
                ? ['min' => (int)($course['min_enroll'] ?? 0), 'max' => (int)($course['max_enroll'] ?? 0)]
                : null,
        ];
    }

    $rows = [];
    foreach (['effective_date' => 'Effective', 'responsibility' => 'Responsibility', 'service_line' => 'Service Line'] as $field => $label) {
        if ($text($field)) {
            $rows[] = ['label' => $label, 'value' => $text($field)];
        }
    }

    // The section shows when there is a requester, a modifier, or any fact —
    // a bare modified_at alone does not open it (unchanged from before).
    $history = null;
    if ($requestedBy !== null || $modifiedBy !== null || $text('requested') || $rows) {
        $history = [
            'requested' => ($requestedBy !== null || $text('requested')) ? [
                'date' => $text('requested'),
                'imported' => $requestedBy !== null && strcasecmp((string)$requestedBy['idir'], 'Imported') === 0,
                'person' => $card($requestedBy),
            ] : null,
            'modified' => ($modifiedBy !== null || $text('modified_at')) ? [
                'date' => $text('modified_at'),
                'person' => $card($modifiedBy),
            ] : null,
            'rows' => $rows,
        ];
    }

    return [
        'scheduling' => $scheduling,
        'partner' => $text('partner_name') ? ['id' => (int)($course['learninghub_partner_id'] ?? 0), 'name' => $text('partner_name')] : null,
        'devPartners' => array_map(
            static fn (array $dp): array => ['id' => (string)$dp['id'], 'name' => (string)$dp['name'], 'status' => (string)$dp['status']],
            $devPartners
        ),
        'history' => $history,
    ];
}

/** @param array{scheduling: ?array{duration: string, times: ?array{start: string, end: string}, enrollment: ?array{min: int, max: int}}} $facts */
function courseSchedulingFactsRender(array $facts): void
{
    $s = $facts['scheduling'];
    if ($s === null) {
        return;
    }
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    ?>
<h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Scheduling<?= docInfoIcon('docs/guides/class-scheduling.md', 'About class scheduling') ?></h2>
<div class="p-2 bg-body-secondary rounded small" data-pf-anchor="course-scheduling">
    <?php if ($s['duration']) : // truthy, as before: a '0' duration is not shown ?>
        <div class="d-flex justify-content-between"><span class="text-body-secondary">Duration</span><span><?= $e($s['duration']) ?> day(s)</span></div>
    <?php endif; ?>
    <?php if ($s['times'] !== null) : ?>
        <div class="d-flex justify-content-between"><span class="text-body-secondary">Times</span><span><?= $e($s['times']['start']) ?> &ndash; <?= $e($s['times']['end']) ?></span></div>
    <?php endif; ?>
    <?php if ($s['enrollment'] !== null) : ?>
        <div class="d-flex justify-content-between"><span class="text-body-secondary">Enrollment</span><span><?= $s['enrollment']['min'] ?: '?' ?> &ndash; <?= $s['enrollment']['max'] ?: '?' ?></span></div>
    <?php endif; ?>
</div>
    <?php
}

/**
 * The People heading and the partner cards beneath it (the course team or
 * partner contacts follow, rendered separately).
 *
 * @param array{partner: ?array{id: int, name: string}, devPartners: list<array{id: string, name: string, status: string}>} $facts
 * @param array{base: string} $ctx
 */
function coursePartnersRender(array $facts, array $ctx): void
{
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    $base = $ctx['base'];
    ?>
<h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">People</h2>
    <?php if ($facts['partner'] !== null) : ?>
<div class="p-2 bg-body-secondary rounded mb-2 d-flex align-items-center gap-2" data-pf-anchor="course-partner">
    <i class="bi bi-building fs-3 text-body-secondary" aria-hidden="true"></i>
    <div>
        <div class="text-body-secondary small">Corporate Partner</div>
        <a href="<?= $base ?>/partner_view.php?id=<?= $facts['partner']['id'] ?>" class="text-decoration-none fw-semibold"><?= $e($facts['partner']['name']) ?></a>
    </div>
</div>
    <?php endif; ?>
    <?php if ($facts['devPartners']) : ?>
<div class="p-2 bg-body-secondary rounded mb-2" data-pf-anchor="course-development-partners">
    <div class="text-body-secondary fw-semibold mb-1">Development Partners</div>
        <?php foreach ($facts['devPartners'] as $dp) : ?>
        <div class="small">
            <a href="<?= $base ?>/partners-development/view.php?id=<?= urlencode($dp['id']) ?>" class="text-decoration-none"><?= $e($dp['name']) ?></a>
            <?php if ($dp['status'] !== 'active') : ?>
                <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= $e(ucfirst($dp['status'])) ?></span>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
</div>
    <?php endif; ?>
    <?php
}

/**
 * @param array{history: ?array{requested: ?array{date: string, imported: bool, person: ?array{idir: string, name: string, title: string, hasPhoto: bool}}, modified: ?array{date: string, person: ?array{idir: string, name: string, title: string, hasPhoto: bool}}, rows: list<array{label: string, value: string}>}} $facts
 * @param array{base: string} $ctx
 */
function courseHistoryRender(array $facts, array $ctx): void
{
    $h = $facts['history'];
    if ($h === null) {
        return;
    }
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    $base = $ctx['base'];
    $heading = static fn (string $label, string $date): string =>
        $label . ($date !== '' ? ' ' . date('M j, Y', (int)strtotime($date)) : '');
    $personCard = static function (array $p) use ($e, $base): void {
        $profileUrl = $base . '/person.php?id=' . urlencode($p['idir']); ?>
    <div class="d-flex align-items-center gap-2">
        <a href="<?= $profileUrl ?>" class="flex-shrink-0" aria-hidden="true" tabindex="-1">
            <?php if ($p['hasPhoto']) : ?>
                <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($p['idir']) ?>" alt="" class="rounded-circle" width="36" height="36" style="object-fit: cover;">
            <?php else : ?>
                <?= profilePlaceholder($p['name'], 36) ?>
            <?php endif; ?>
        </a>
        <div style="min-width: 0;">
            <a href="<?= $profileUrl ?>" class="text-decoration-none fw-semibold small d-block text-truncate"><?= $e($p['name']) ?></a>
            <?php if ($p['title'] !== '') : ?>
                <div class="text-body-secondary text-truncate" style="font-size: 0.75rem;"><?= $e($p['title']) ?></div>
            <?php endif; ?>
        </div>
    </div>
        <?php
    };
    ?>
<div data-pf-anchor="course-history">
<h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">History</h2>
    <?php if ($h['requested'] !== null) : ?>
<div class="p-2 bg-body-tertiary rounded mb-2">
    <div class="small text-body-secondary text-uppercase fw-semibold mb-1"><?= $heading('Requested', $h['requested']['date']) ?></div>
        <?php if ($h['requested']['imported']) : ?>
    <div class="small text-body-secondary">Imported from legacy system</div>
        <?php elseif ($h['requested']['person'] !== null) :
            $personCard($h['requested']['person']);
        endif; ?>
</div>
    <?php endif; ?>
    <?php if ($h['modified'] !== null) : ?>
<div class="p-2 bg-body-tertiary rounded mb-2">
    <div class="small text-body-secondary text-uppercase fw-semibold mb-1"><?= $heading('Modified', $h['modified']['date']) ?></div>
        <?php if ($h['modified']['person'] !== null) {
            $personCard($h['modified']['person']);
        } ?>
</div>
    <?php endif; ?>
    <?php if ($h['rows']) : ?>
<div class="p-2 bg-body-secondary rounded small">
        <?php foreach ($h['rows'] as $row) : ?>
    <div class="d-flex justify-content-between"><span class="text-body-secondary"><?= $e($row['label']) ?></span><span><?= $e($row['value']) ?></span></div>
        <?php endforeach; ?>
</div>
    <?php endif; ?>
</div><!-- /[data-pf-anchor="course-history"] -->
    <?php
}
