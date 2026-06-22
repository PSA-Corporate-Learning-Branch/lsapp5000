<?php

/**
 * Content Inventory — "Course content folder" card (shared component).
 *
 * Lets an admin assign the current root folder to a course (courses.legacy_content_folder
 * + legacy_content_source) and surfaces any course already claiming this folder name.
 * Included by folder-detail.php and files.php.
 *
 * Expects in the including scope:
 *   PDO    $db              main course database
 *   PDO    $liDb            content-inventory database
 *   string $base            APP_BASE_PATH
 *   string $assignFolder    the root folder NAME to assign (e.g. "time-leave")
 *   string $source          the page's content source ('' = all sources)
 *   string $assignReturnUrl URL to return to after assign/unassign (the including page)
 *
 * Assign/unassign forms post to controller.php (actions assign_course / unassign_course).
 */

require_once __DIR__ . '/../../includes/course_service.php';

// Resolve the source to record. A course's content source is a single tree; when the view
// spans all sources, pick the folder's actual source from the inventory.
$assignSource = $source;
if ($assignSource === '') {
    // $assignFolder may be a deep relative path; the source lives on the root folder.
    $srcStmt = $liDb->prepare("SELECT DISTINCT source FROM files WHERE root_folder = ? LIMIT 2");
    $srcStmt->execute([explode('/', $assignFolder)[0]]);
    $folderSources = $srcStmt->fetchAll(PDO::FETCH_COLUMN);
    $assignSource = count($folderSources) === 1 ? (string) $folderSources[0] : 'learning';
}
$assignSourceLabel = getContentInventorySource($assignSource)['label'] ?? $assignSource;

// Show every course claiming this folder name regardless of source (each tagged with its
// own source) so a different-source assignment can't hide.
$assignedCourses = coursesAssignedToFolderAnySource($db, $assignFolder);
$unassignedCourses = isAdmin() ? coursesWithoutLegacyContentFolder($db) : [];

if (isAdmin() || !empty($assignedCourses)) : ?>
<div class="card mt-3">
    <div class="card-body">
        <h2 class="h6 mb-3"><i class="bi bi-mortarboard me-1" aria-hidden="true"></i>Course content folder</h2>

        <?php if (!empty($assignedCourses)) : ?>
            <p class="small text-body-secondary mb-2">This folder is the content folder for:</p>
            <ul class="list-group mb-3">
                <?php foreach ($assignedCourses as $ac) : ?>
                <li class="list-group-item d-flex align-items-center justify-content-between gap-2">
                    <span>
                        <a href="<?= $base ?>/course.php?id=<?= urlencode($ac['course_id']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars($ac['course_name'] ?? $ac['course_id']) ?></a>
                        <?php if (!empty($ac['course_short'])) :
                            ?><code class="small text-body-secondary ms-1"><?= htmlspecialchars($ac['course_short']) ?></code><?php
                        endif; ?>
                        <?php if (!empty($ac['status'])) :
                            ?><span class="badge bg-secondary-subtle text-body-emphasis ms-1"><?= htmlspecialchars($ac['status']) ?></span><?php
                        endif; ?>
                        <span class="badge bg-info-subtle text-info-emphasis ms-1"><?= htmlspecialchars(getContentInventorySource($ac['legacy_content_source'] ?? 'learning')['label'] ?? ($ac['legacy_content_source'] ?? '')) ?></span>
                    </span>
                    <?php if (isAdmin()) : ?>
                    <form method="post" action="<?= $base ?>/content-inventory/controller.php" class="m-0">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="unassign_course">
                        <input type="hidden" name="course_id" value="<?= htmlspecialchars($ac['course_id']) ?>">
                        <input type="hidden" name="return_url" value="<?= htmlspecialchars($assignReturnUrl) ?>">
                        <button type="submit" class="btn btn-outline-secondary btn-sm text-nowrap" title="Remove this folder assignment">
                            <i class="bi bi-x-lg me-1" aria-hidden="true"></i>Unassign
                        </button>
                    </form>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if (isAdmin()) : ?>
            <?php if (!empty($unassignedCourses)) : ?>
            <form method="post" action="<?= $base ?>/content-inventory/controller.php" class="row g-2 align-items-end">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="assign_course">
                <input type="hidden" name="path" value="<?= htmlspecialchars($assignFolder) ?>">
                <input type="hidden" name="source" value="<?= htmlspecialchars($assignSource) ?>">
                <input type="hidden" name="return_url" value="<?= htmlspecialchars($assignReturnUrl) ?>">
                <div class="col-sm">
                    <label for="assign-course" class="form-label small fw-semibold mb-1"><?= !empty($assignedCourses) ? 'Also assign to another course' : 'Assign this folder to a course' ?></label>
                    <select class="form-select form-select-sm" id="assign-course" name="course_id" required>
                        <option value="">Choose an active course&hellip;</option>
                        <?php foreach ($unassignedCourses as $uc) : ?>
                        <option value="<?= htmlspecialchars($uc['course_id']) ?>"><?= htmlspecialchars($uc['course_name'] ?? $uc['course_id']) ?><?= !empty($uc['course_short']) ? ' (' . htmlspecialchars($uc['course_short']) . ')' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">
                        Sets the course&rsquo;s legacy content folder to <code><?= htmlspecialchars($assignFolder) ?></code> (<?= htmlspecialchars($assignSourceLabel) ?>).
                        <?= number_format(count($unassignedCourses)) ?> active course<?= count($unassignedCourses) !== 1 ? 's' : '' ?> without a folder.
                    </div>
                </div>
                <div class="col-sm-auto">
                    <button type="submit" class="btn btn-primary btn-sm text-nowrap"><i class="bi bi-link-45deg me-1" aria-hidden="true"></i>Assign</button>
                </div>
            </form>
            <?php else : ?>
            <p class="small text-body-secondary mb-0">All active courses already have a content folder assigned.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
