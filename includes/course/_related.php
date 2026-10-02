<?php

/**
 * Related Courses panel of the course.php sidebar (#509).
 *
 * courseRelatedLoad() owns the queries and the grouping into display headings
 * (both used to live in the markup); courseRelatedRender() presents supplied
 * data, shared by the full page and the htmx related fragment. The actions
 * live in includes/course_relationship_service.php.
 *
 * Deliberate changes from the inline section:
 *   - The add form's candidate list (every other course) is only loaded for
 *     someone who can add; it was queried for every viewer.
 *   - The heading count is the number of courses listed, after the
 *     dedupe below — not the raw row count, which could double-count a pair.
 */

require_once __DIR__ . '/../actor.php';
require_once __DIR__ . '/../helpers.php'; // docInfoIcon()
require_once __DIR__ . '/../course_relationship_service.php';

/**
 * @return array{
 *     groups: list<array{label: string, removable: bool, typeId: int, items: list<array{course_id: string, title: string, status: string}>}>,
 *     total: int,
 *     types: list<array{id: int, name: string}>,
 *     candidates: list<array{course_id: string, course_name: string}>,
 *     canManage: bool
 * }
 */
function courseRelatedLoad(PDO $db, string $courseId, Actor $actor): array
{
    // A directional type splits into a forward heading (outgoing — this course
    // owns the edge, so it is removable here) and an inverse heading (incoming,
    // read-only); a symmetric type collapses into one heading, removable from
    // either side.
    $groups = [];
    $seen = [];
    foreach (getRelatedCoursesForCourse($db, $courseId) as $rc) {
        $typeId = (int)$rc['relationship_type_id'];
        if ($rc['directionality'] === 'symmetric') {
            [$key, $label, $removable] = ['sym-' . $typeId, (string)$rc['type_name'], true];
        } elseif ($rc['direction'] === 'outgoing') {
            [$key, $label, $removable] = ['out-' . $typeId, (string)$rc['type_name'], true];
        } else {
            $label = ($rc['inverse_name'] ?? '') !== '' ? (string)$rc['inverse_name'] : $rc['type_name'] . ' (incoming)';
            [$key, $removable] = ['in-' . $typeId, false];
        }
        $groups[$key] ??= ['label' => $label, 'removable' => $removable, 'typeId' => $typeId, 'items' => []];
        // Dedupe within a heading by the other course. Canonicalization normally
        // guarantees one symmetric row per pair, but a type flipped
        // directional->symmetric while reciprocal edges already existed could
        // surface both directions — never list a course twice.
        if (isset($seen[$key][$rc['other_course_id']])) {
            continue;
        }
        $seen[$key][$rc['other_course_id']] = true;
        $groups[$key]['items'][] = [
            'course_id' => (string)$rc['other_course_id'],
            'title' => (string)($rc['other_course_title'] ?? $rc['other_course_id']),
            'status' => (string)($rc['other_course_status'] ?? ''),
        ];
    }
    $groups = array_values($groups);

    $canManage = $actor->isAdmin();
    $types = [];
    $candidates = [];
    if ($canManage) {
        foreach (listRelationshipTypes($db) as $type) {
            $types[] = ['id' => (int)$type['id'], 'name' => (string)$type['name']];
        }
        $stmt = $db->prepare("SELECT course_id, course_name FROM courses WHERE course_id <> ? ORDER BY course_name, course_id");
        $stmt->execute([$courseId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $candidates[] = ['course_id' => (string)$row['course_id'], 'course_name' => (string)($row['course_name'] ?? $row['course_id'])];
        }
    }

    return [
        'groups' => $groups,
        'total' => array_sum(array_map(fn ($g) => count($g['items']), $groups)),
        'types' => $types,
        'candidates' => $candidates,
        'canManage' => $canManage,
    ];
}

/**
 * @param array{
 *     groups: list<array{label: string, removable: bool, typeId: int, items: list<array{course_id: string, title: string, status: string}>}>,
 *     total: int,
 *     types: list<array{id: int, name: string}>,
 *     candidates: list<array{course_id: string, course_name: string}>,
 *     canManage: bool
 * } $data
 * @param array{base: string, courseId: string, csrfToken: string, message: string, messageType: string} $ctx
 */
function courseRelatedRender(array $data, array $ctx): void
{
    $base = $ctx['base'];
    $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    $postUrl = $e($base . '/course.php?id=' . urlencode($ctx['courseId']));
    $csrf = '<input type="hidden" name="csrf_token" value="' . $e($ctx['csrfToken']) . '">';
    ?>
<div id="course-related-section" data-pf-anchor="course-related">
<h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">Related Courses<?= docInfoIcon('docs/guides/course-relationships.md', 'About course relationships') ?>
    <?php if ($data['total'] > 0) : ?>
        <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= $data['total'] ?></span>
    <?php endif; ?>
</h2>

    <?php if ($ctx['message'] !== '') : ?>
    <div class="alert alert-<?= $e($ctx['messageType'] ?: 'info') ?> py-1 px-2 small mb-2" role="alert"><?= $e($ctx['message']) ?></div>
    <?php endif; ?>

    <?php foreach ($data['groups'] as $group) : ?>
    <div class="mb-2">
        <div class="text-body-secondary fw-semibold small"><?= $e($group['label']) ?></div>
        <?php foreach ($group['items'] as $item) : ?>
        <div class="d-flex justify-content-between align-items-start p-2 bg-body-secondary rounded mb-1">
            <div class="text-truncate">
                <a href="<?= $e($base . '/course.php?id=' . urlencode($item['course_id'])) ?>" class="text-decoration-none small"><?= $e($item['title']) ?></a>
                <?php if ($item['status'] !== '' && $item['status'] !== 'Active') : ?>
                    <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= $e($item['status']) ?></span>
                <?php endif; ?>
            </div>
            <?php if ($group['removable'] && $data['canManage']) : ?>
            <form method="post" action="<?= $postUrl ?>" class="d-inline flex-shrink-0"
                  hx-post="<?= $postUrl ?>" hx-target="#course-related-section" hx-swap="outerHTML">
                <?= $csrf ?>
                <input type="hidden" name="action" value="remove_related">
                <input type="hidden" name="related_course_id" value="<?= $e($item['course_id']) ?>">
                <input type="hidden" name="relationship_type_id" value="<?= $group['typeId'] ?>">
                <button type="submit" class="btn btn-sm py-0 px-1 border-0 text-danger" aria-label="Remove relationship"><i class="bi bi-trash"></i></button>
            </form>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endforeach; ?>

    <?php if ($data['total'] === 0) : ?>
    <p class="text-body-secondary small">No related courses yet.</p>
    <?php endif; ?>

    <?php if ($data['canManage'] && $data['types'] && $data['candidates']) : ?>
    <details>
        <summary class="btn btn-sm btn-outline-success w-100">Add a related course</summary>
        <div class="p-2 mt-2 border rounded">
            <form method="post" action="<?= $postUrl ?>"
                  hx-post="<?= $postUrl ?>" hx-target="#course-related-section" hx-swap="outerHTML">
                <?= $csrf ?>
                <input type="hidden" name="action" value="add_related">
                <label for="add-related-type" class="form-label small mb-1">Relationship</label>
                <select name="relationship_type_id" id="add-related-type" class="form-select form-select-sm mb-1" required>
                    <?php foreach ($data['types'] as $type) : ?>
                        <option value="<?= $type['id'] ?>"><?= $e($type['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <label for="add-related-course" class="form-label small mb-1">Course</label>
                <select name="related_course_id" id="add-related-course" class="form-select form-select-sm mb-1" required>
                    <option value="">-- Select Course --</option>
                    <?php foreach ($data['candidates'] as $candidate) : ?>
                        <option value="<?= $e($candidate['course_id']) ?>"><?= $e($candidate['course_name'] . ' (' . $candidate['course_id'] . ')') ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-sm btn-success w-100">Add Relationship</button>
            </form>
        </div>
    </details>
    <?php endif; ?>
</div><!-- /#course-related-section -->
    <?php
}
