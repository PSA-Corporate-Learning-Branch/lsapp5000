<?php

/**
 * Course Team panel of the course.php sidebar (#509).
 *
 * Same split as the other sections: courseTeamLoad() owns the queries (they
 * used to run from inside the markup) and courseTeamRender() presents supplied
 * data, shared by the full page and the htmx team fragment. The actions live
 * in includes/course_service.php.
 *
 * The people picker is a shared widget whose helper queries its own options,
 * so the loader renders it and hands the template the finished HTML; the
 * template itself never touches the database.
 *
 * Escaping contract (#391): every value in $data is raw; the template escapes
 * exactly once.
 */

require_once __DIR__ . '/../actor.php';
require_once __DIR__ . '/../helpers.php'; // peoplePickerField(), profilePlaceholder()

/**
 * @return array{
 *     members: list<array{idir: string, name: string, title: string, hasPhoto: bool, roles: list<array{role: string, date: string}>}>,
 *     former: list<array{idir: string, name: string, role: string, date: string, ended_at: string}>,
 *     hasSteward: bool,
 *     hasDeveloper: bool,
 *     roles: list<array{name: string, required: bool}>,
 *     canManage: bool,
 *     pickerHtml: string
 * }
 */
function courseTeamLoad(PDO $db, string $courseId, Actor $actor): array
{
    $roles = [];
    $roleOrder = [];
    $roleRows = $db->query("SELECT name, importance, sort_order FROM course_team_roles ORDER BY sort_order, name")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($roleRows as $r) {
        $roles[] = ['name' => (string)$r['name'], 'required' => $r['importance'] === 'required'];
        $roleOrder[$r['name']] = (int)$r['sort_order'];
    }

    // Every assignment, active and retired; ended_at IS NULL means still on the team.
    $stmt = $db->prepare("
        SELECT cp.role, cp.date, cp.ended_at,
               p.idir, p.name, p.preferred_name, p.last_name, p.title, p.profile_image
        FROM courses_people cp
        JOIN people p ON p.id = cp.person_id
        WHERE cp.course_id = ?
        ORDER BY cp.role, cp.date DESC
    ");
    $stmt->execute([$courseId]);

    // Person-centric: each person's active roles, plus their retired stints.
    // Someone with both appears on the team AND under former members.
    $people = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $idir = (string)$row['idir'];
        $people[$idir] ??= [
            'idir' => $idir,
            'name' => displayName($row),
            'title' => (string)($row['title'] ?? ''),
            'hasPhoto' => !empty($row['profile_image']),
            'roles' => [],
            'history' => [],
        ];
        if ($row['ended_at'] === null) {
            $people[$idir]['roles'][] = ['role' => (string)$row['role'], 'date' => (string)$row['date']];
        } else {
            $people[$idir]['history'][] = [
                'idir' => $idir,
                'name' => $people[$idir]['name'],
                'role' => (string)$row['role'],
                'date' => (string)$row['date'],
                'ended_at' => (string)$row['ended_at'],
            ];
        }
    }

    $members = [];
    $former = [];
    $activeRoles = [];
    foreach ($people as $person) {
        array_push($former, ...$person['history']);
        if ($person['roles'] === []) {
            continue;
        }
        usort($person['roles'], fn ($a, $b) => ($roleOrder[$a['role']] ?? 999) <=> ($roleOrder[$b['role']] ?? 999));
        foreach ($person['roles'] as $held) {
            $activeRoles[$held['role']] = true;
        }
        unset($person['history']);
        $members[] = $person;
    }

    return [
        'members' => $members,
        'former' => $former,
        'hasSteward' => isset($activeRoles['Course Steward']),
        'hasDeveloper' => isset($activeRoles['Developer']),
        'roles' => $roles,
        'canManage' => $actor->isAdmin(),
        'pickerHtml' => peoplePickerField($db, [
            'name' => 'member_person',
            'scope' => 'active',
            'label' => 'Pick a person to add',
            'placeholder' => 'Type a name or IDIR…',
            'required' => true,
        ]),
    ];
}

/**
 * @param array{
 *     members: list<array{idir: string, name: string, title: string, hasPhoto: bool, roles: list<array{role: string, date: string}>}>,
 *     former: list<array{idir: string, name: string, role: string, date: string, ended_at: string}>,
 *     hasSteward: bool,
 *     hasDeveloper: bool,
 *     roles: list<array{name: string, required: bool}>,
 *     canManage: bool,
 *     pickerHtml: string
 * } $data
 * @param array{base: string, courseId: string, csrfToken: string, message: string, messageType: string} $ctx
 */
function courseTeamRender(array $data, array $ctx): void
{
    $base = $ctx['base'];
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    $postUrl = $e($base . '/course.php?id=' . urlencode($ctx['courseId']));
    $csrf = '<input type="hidden" name="csrf_token" value="' . $e($ctx['csrfToken']) . '">';
    $assignmentFields = static fn (string $idir, string $role, string $date): string =>
        '<input type="hidden" name="member_idir" value="' . $e($idir) . '">'
        . '<input type="hidden" name="member_role" value="' . $e($role) . '">'
        . '<input type="hidden" name="member_date" value="' . $e($date) . '">';
    ?>
<div id="course-team-section">
<h3 class="h6 text-body-secondary mt-3 mb-2">Course Team<?= docInfoIcon('docs/guides/course-team-roles.md', 'About Course Team Roles') ?></h3>
    <?php if ($ctx['message'] !== '') : ?>
    <div class="alert alert-<?= $e($ctx['messageType']) ?> py-1 px-2 small mb-2" role="alert"><?= $e($ctx['message']) ?></div>
    <?php endif; ?>

    <?php if (!$data['hasSteward']) : ?>
    <div class="alert alert-danger py-1 px-2 small mb-2" role="alert">
        <i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>No Course Steward assigned
    </div>
    <?php endif; ?>
    <?php if (!$data['hasDeveloper']) : ?>
    <div class="alert alert-warning py-1 px-2 small mb-2" role="alert">
        <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>No Developer assigned
    </div>
    <?php endif; ?>

    <?php if ($data['members']) : ?>
        <?php foreach ($data['members'] as $member) :
            $profileUrl = $e($base . '/person.php?id=' . urlencode($member['idir'])); ?>
        <div class="mb-2 p-2 bg-body-secondary rounded">
            <div class="d-flex align-items-center gap-2">
                <a href="<?= $profileUrl ?>" class="flex-shrink-0" aria-hidden="true" tabindex="-1">
                    <?php if ($member['hasPhoto']) : ?>
                        <img src="<?= $e($base . '/profile-image.php?id=' . urlencode($member['idir'])) ?>" alt="" class="rounded-circle" width="36" height="36" style="object-fit: cover;">
                    <?php else : ?>
                        <?= profilePlaceholder($member['name'], 36) ?>
                    <?php endif; ?>
                </a>
                <div style="min-width: 0; flex: 1;">
                    <a href="<?= $profileUrl ?>" class="text-decoration-none fw-semibold small d-block text-truncate"><?= $e($member['name']) ?></a>
                    <?php if ($member['title'] !== '') : ?>
                        <div class="text-body-secondary text-truncate" style="font-size: 0.75rem;"><?= $e($member['title']) ?></div>
                    <?php endif; ?>
                    <div class="d-flex flex-wrap gap-1 mt-1 align-items-center">
                        <?php foreach ($member['roles'] as $held) : ?>
                            <span class="badge bg-secondary-subtle text-secondary-emphasis d-inline-flex align-items-center gap-1">
                                <?= $e($held['role']) ?>
                                <?php if ($data['canManage']) : ?>
                                <form method="post" action="<?= $postUrl ?>" class="d-inline"
                                      hx-post="<?= $postUrl ?>" hx-target="#course-team-section" hx-swap="outerHTML"
                                      hx-confirm="<?= $e('Retire ' . $member['name'] . ' from ' . $held['role'] . '? Their service record will be preserved.') ?>">
                                    <?= $csrf ?>
                                    <input type="hidden" name="action" value="retire_team_member">
                                    <?= $assignmentFields($member['idir'], $held['role'], $held['date']) ?>
                                    <button type="submit" class="btn-close btn-close-sm" style="font-size: 0.55rem;" aria-label="<?= $e('Retire from ' . $held['role']) ?>" title="<?= $e('Retire from ' . $held['role']) ?>"></button>
                                </form>
                                <?php endif; ?>
                            </span>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    <?php else : ?>
    <p class="text-body-secondary small">No team members assigned.</p>
    <?php endif; ?>

    <?php if ($data['former']) : ?>
    <details class="mt-3">
        <summary class="text-body-secondary small" style="cursor: pointer;">Former members (<?= count(array_unique(array_column($data['former'], 'idir'))) ?>)</summary>
        <?php foreach ($data['former'] as $prev) : ?>
            <div class="d-flex align-items-center gap-2 mt-2 ms-2 small">
                <a href="<?= $e($base . '/person.php?id=' . urlencode($prev['idir'])) ?>" class="text-decoration-none text-truncate" style="min-width: 0; flex: 1;">
                    <?= $e($prev['name']) ?>
                </a>
                <span class="badge bg-secondary-subtle text-secondary-emphasis" style="font-size: 0.65rem;"><?= $e($prev['role']) ?></span>
                <span class="text-body-tertiary" style="font-size: 0.7rem;">
                    <?= $e(substr($prev['date'], 0, 10)) ?>–<?= $e(substr($prev['ended_at'], 0, 10)) ?>
                </span>
                <?php if ($data['canManage']) : ?>
                <form method="post" action="<?= $postUrl ?>" class="d-inline"
                      hx-post="<?= $postUrl ?>" hx-target="#course-team-section" hx-swap="outerHTML"
                      hx-confirm="<?= $e('Reinstate ' . $prev['name'] . ' as ' . $prev['role'] . '?') ?>">
                    <?= $csrf ?>
                    <input type="hidden" name="action" value="reinstate_team_member">
                    <?= $assignmentFields($prev['idir'], $prev['role'], $prev['date']) ?>
                    <button type="submit" class="btn btn-sm text-success py-0 px-1 border-0" aria-label="Reinstate" title="Reinstate"><i class="bi bi-arrow-counterclockwise"></i></button>
                </form>
                <form method="post" action="<?= $postUrl ?>" class="d-inline"
                      hx-post="<?= $postUrl ?>" hx-target="#course-team-section" hx-swap="outerHTML"
                      hx-confirm="Permanently delete this historical entry? (Use only to undo a mistaken add — retiring preserves the record.)">
                    <?= $csrf ?>
                    <input type="hidden" name="action" value="delete_team_history">
                    <?= $assignmentFields($prev['idir'], $prev['role'], $prev['date']) ?>
                    <button type="submit" class="btn btn-sm text-danger py-0 px-1 border-0" aria-label="Permanently delete" title="Permanently delete"><i class="bi bi-trash3"></i></button>
                </form>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </details>
    <?php endif; ?>

<details class="mb-3">
    <summary class="btn btn-sm btn-outline-success w-100">Add team member</summary>
    <div class="p-2 mt-2 border rounded">
        <!-- The <people-picker> auto-submits this form on selection;
             hx-post makes that a partial swap of #course-team-section.
             Falls back to a normal submit + reload with no JS. -->
        <form method="post" action="<?= $postUrl ?>"
              hx-post="<?= $postUrl ?>" hx-target="#course-team-section" hx-swap="outerHTML">
            <?= $csrf ?>
            <input type="hidden" name="action" value="add_team_member">
            <div class="mb-2">
                <label class="form-label" for="member_role">Role <span class="text-danger" aria-hidden="true">*</span></label>
                <select name="member_role" id="member_role" class="form-select form-select-sm" required aria-label="New team member role">
                    <option value="">Select role...</option>
                    <?php foreach ($data['roles'] as $role) : ?>
                        <option value="<?= $e($role['name']) ?>"><?= $e($role['name']) ?><?= $role['required'] ? ' *' : '' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?= $data['pickerHtml'] ?>
        </form>
    </div>
</details>
</div><!-- /#course-team-section -->
    <?php
}
