<?php
/**
 * Course Changes Widget
 * Shows recent changes for a specific course
 *
 * Usage: include this file and call renderCourseChangesWidget($db, $courseId)
 */

function renderCourseChangesWidget($db, $courseId, $limit = 5)
{
    $stmt = $db->prepare("
        SELECT
            cc.*,
            sr.started_at as sync_date
        FROM course_changes cc
        JOIN sync_runs sr ON cc.sync_id = sr.sync_id
        WHERE cc.course_id = ?
        ORDER BY cc.created_at DESC
        LIMIT ?
    ");
    $stmt->execute([$courseId, $limit]);
    $changes = $stmt->fetchAll();

    if (empty($changes)) {
        echo '<div class="alert alert-info mb-0">
                <i class="bi bi-info-circle me-2"></i>
                No synchronization changes recorded for this course.
              </div>';
        return;
    }
    ?>

    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h6 class="mb-0">
                <i class="bi bi-clock-history me-2"></i>
                Recent Changes
            </h6>
            <a href="sync/history.php?course_id=<?= urlencode($courseId) ?>" class="btn btn-sm btn-outline-primary">
                View All
            </a>
        </div>
        <div class="card-body">
            <div class="timeline">
                <?php foreach ($changes as $change) : ?>
                    <div class="timeline-item mb-3">
                        <div class="d-flex align-items-start">
                            <div class="flex-shrink-0">
                                <?php
                                $iconClass = match ($change['change_type']) {
                                    'new' => 'bi-plus-circle text-success',
                                    'updated' => 'bi-pencil-square text-primary',
                                    'reactivated' => 'bi-arrow-clockwise text-info',
                                    'removed_from_hub' => 'bi-dash-circle text-warning',
                                    'persisted_inactive' => 'bi-pause-circle text-secondary',
                                    default => 'bi-circle text-body-secondary'
                                };
    ?>
                                <i class="<?= $iconClass ?> fs-5"></i>
                            </div>
                            <div class="flex-grow-1 ms-3">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <strong class="text-capitalize">
                                        <?= str_replace('_', ' ', $change['change_type']) ?>
                                    </strong>
                                    <small class="text-body-secondary">
                                        <?= date('M j, g:i A', strtotime($change['created_at'])) ?>
                                    </small>
                                </div>

                                <?php if ($change['field_name']) : ?>
                                    <div class="mb-2">
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis">
                                            <?= htmlspecialchars($change['field_name']) ?>
                                        </span>
                                    </div>
                                <?php endif; ?>

                                <?php if ($change['old_value'] && $change['new_value'] && $change['old_value'] !== $change['new_value']) : ?>
                                    <div class="change-details">
                                        <div class="row">
                                            <div class="col-6">
                                                <small class="text-body-secondary d-block">Before:</small>
                                                <div class="p-2 bg-light-subtle rounded border-start border-3 border-danger">
                                                    <small><?= htmlspecialchars(strlen($change['old_value']) > 100 ? substr($change['old_value'], 0, 97) . '...' : $change['old_value']) ?></small>
                                                </div>
                                            </div>
                                            <div class="col-6">
                                                <small class="text-body-secondary d-block">After:</small>
                                                <div class="p-2 bg-light-subtle rounded border-start border-3 border-success">
                                                    <small><?= htmlspecialchars(strlen($change['new_value']) > 100 ? substr($change['new_value'], 0, 97) . '...' : $change['new_value']) ?></small>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                <?php endif; ?>

                                <?php if ($change['change_reason']) : ?>
                                    <div class="mt-2">
                                        <small class="text-body-secondary">
                                            <i class="bi bi-info-circle me-1"></i>
                                            <?= htmlspecialchars($change['change_reason']) ?>
                                        </small>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <style>
    .timeline-item:not(:last-child) {
        border-bottom: 1px solid var(--bs-border-color);
        padding-bottom: 1rem;
    }
    .change-details .border-start {
        border-width: 3px !important;
    }
    </style>
    <?php
}
?>