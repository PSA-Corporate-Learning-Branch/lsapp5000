<?php

/**
 * Course notes section of course.php (#509).
 *
 * The first course.php section extracted on the dashboard-widget pattern: a
 * loader that owns the query and a renderer that only presents supplied data.
 * course.php renders the same template for the full page and for the htmx
 * notes fragment, choosing the fragment before any page output starts. The
 * note actions themselves live in includes/course_service.php.
 *
 * Deliberate changes from the original inline section:
 *   - Owners see edit/delete on their own notes. The page compared a dropped
 *     `created_by` column, so only admins ever saw the controls.
 *   - Edit opens in a native <details> instead of an inline onclick toggle, so
 *     it works without JavaScript.
 */

require_once __DIR__ . '/../actor.php';
require_once __DIR__ . '/../Parsedown.php';

/**
 * @return array{notes: list<array{id: int, note: string, author: string, created_at: string, edited: bool, can_manage: bool}>}
 */
function courseNotesLoad(PDO $db, string $courseId, Actor $actor): array
{
    $stmt = $db->prepare("
        SELECT cn.id, cn.note, cn.created_by_id, cn.created_at, cn.updated_at,
               p.name AS author_name, p.preferred_name, p.last_name
        FROM courses_notes cn
        LEFT JOIN people p ON p.id = cn.created_by_id
        WHERE cn.course_id = ?
        ORDER BY cn.created_at DESC
    ");
    $stmt->execute([$courseId]);

    $notes = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['preferred_name'] && $row['last_name']) {
            $author = $row['preferred_name'] . ' ' . $row['last_name'];
        } else {
            $author = $row['author_name'] ?: 'Unknown';
        }
        $notes[] = [
            'id' => (int)$row['id'],
            'note' => (string)$row['note'],
            'author' => (string)$author,
            'created_at' => (string)$row['created_at'],
            'edited' => !empty($row['updated_at']),
            // Display only — editCourseNote()/deleteCourseNote() enforce it.
            'can_manage' => (int)$row['created_by_id'] === $actor->personId || $actor->isAdmin(),
        ];
    }

    return ['notes' => $notes];
}

/**
 * Bootstrap alert class for a note action's outcome. Request-boundary
 * presentation, kept out of the actions themselves.
 */
function courseNoteAlertType(string $action, string $status): string
{
    return match ($status) {
        'success' => $action === 'delete_note' ? 'warning' : 'success',
        'not_found' => 'warning',
        default => 'danger',
    };
}

/**
 * @param array{notes: list<array{id: int, note: string, author: string, created_at: string, edited: bool, can_manage: bool}>} $data
 * @param array{base: string, courseId: string, csrfToken: string, message: string, messageType: string} $ctx
 */
function courseNotesRender(array $data, array $ctx): void
{
    $notes = $data['notes'];
    $postUrl = $ctx['base'] . '/course.php?id=' . urlencode($ctx['courseId']);
    $csrf = '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($ctx['csrfToken']) . '">';
    $parsedown = new Parsedown();
    $parsedown->setSafeMode(true);
    ?>
<div class="card mb-3" id="course-notes-section">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Notes
            <?php if (count($notes) > 0) : ?>
                <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= count($notes) ?></span>
            <?php endif; ?>
        </h2>
    </div>
    <div class="card-body">
        <?php if ($ctx['message'] !== '') : ?>
            <div class="alert alert-<?= htmlspecialchars($ctx['messageType']) ?> py-2 small" role="alert">
                <?= htmlspecialchars($ctx['message']) ?>
            </div>
        <?php endif; ?>

        <details class="mb-3">
            <summary class="btn btn-sm btn-outline-success">Add a note</summary>
            <div class="p-2 mt-2 border rounded">
                <form method="post" action="<?= htmlspecialchars($postUrl) ?>"
                      hx-post="<?= htmlspecialchars($postUrl) ?>" hx-target="#course-notes-section" hx-swap="outerHTML">
                    <?= $csrf ?>
                    <input type="hidden" name="action" value="add_note">
                    <div class="mb-2">
                        <textarea name="note" class="form-control form-control-sm" rows="3" placeholder="Write a note..." aria-label="Course note" data-easymde data-easymde-min-height="100px"></textarea>
                    </div>
                    <button type="submit" class="btn btn-sm btn-success">Add Note</button>
                </form>
            </div>
        </details>

        <?php foreach ($notes as $note) : ?>
            <div class="mb-2 p-2 bg-body-secondary rounded small">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <strong><?= htmlspecialchars($note['author']) ?></strong>
                    <div class="d-flex gap-1">
                        <span class="text-body-tertiary" style="font-size: 0.75rem;">
                            <?= date('M j, Y g:ia', (int)strtotime($note['created_at'])) ?>
                            <?= $note['edited'] ? ' (edited)' : '' ?>
                        </span>
                        <?php if ($note['can_manage']) : ?>
                            <form method="post" action="<?= htmlspecialchars($postUrl) ?>" class="d-inline"
                                  hx-post="<?= htmlspecialchars($postUrl) ?>" hx-target="#course-notes-section" hx-swap="outerHTML">
                                <?= $csrf ?>
                                <input type="hidden" name="action" value="delete_note">
                                <input type="hidden" name="note_id" value="<?= $note['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-1 border-0"
                                        aria-label="Delete note"><i class="bi bi-trash"></i></button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="text-body-secondary"><?= $parsedown->text($note['note']) ?></div>

                <?php if ($note['can_manage']) : ?>
                    <details class="mt-1">
                        <summary class="text-body-secondary"><i class="bi bi-pencil" aria-hidden="true"></i> Edit note</summary>
                        <form method="post" action="<?= htmlspecialchars($postUrl) ?>" class="mt-2"
                              hx-post="<?= htmlspecialchars($postUrl) ?>" hx-target="#course-notes-section" hx-swap="outerHTML">
                            <?= $csrf ?>
                            <input type="hidden" name="action" value="edit_note">
                            <input type="hidden" name="note_id" value="<?= $note['id'] ?>">
                            <textarea name="note" class="form-control form-control-sm mb-1" rows="2" aria-label="Edit course note" data-easymde data-easymde-min-height="100px"><?= htmlspecialchars($note['note']) ?></textarea>
                            <button type="submit" class="btn btn-sm btn-primary">Save</button>
                        </form>
                    </details>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

        <?php if (empty($notes)) : ?>
            <p class="text-body-secondary small mb-0">No notes yet.</p>
        <?php endif; ?>
    </div>
</div><!-- /#course-notes-section -->
    <?php
}
