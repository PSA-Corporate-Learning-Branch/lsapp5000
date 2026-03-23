<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth(true);

$pageTitle = 'Sync History';
$courseId = $_GET['course_id'] ?? null;
?>

<!DOCTYPE html>
<html lang="en" data-bs-theme="auto">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <link href="<?= APP_BASE_PATH ?>/assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="<?= APP_BASE_PATH ?>/assets/vendor/bootstrap-icons/font/bootstrap-icons.css" rel="stylesheet">
    <script src="<?= APP_BASE_PATH ?>/assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
</head>
<body>
    <?php include __DIR__ . '/../includes/nav.php'; ?>

    <main id="main-content">
    <div class="container-fluid mt-4">
        <div class="row">
            <div class="col-12">
                <h1 class="mb-4">
                    <i class="bi bi-clock-history me-2"></i>
                    Synchronization History
                </h1>

                <?php if ($courseId) : ?>
                    <?php
                    // Get course details
                    $stmt = $db->prepare("SELECT CourseName FROM courses WHERE CourseID = ?");
                    $stmt->execute([$courseId]);
                    $course = $stmt->fetch();
                    ?>
                    <div class="alert alert-info">
                        <i class="bi bi-info-circle me-2"></i>
                        Showing changes for course: <strong><?= htmlspecialchars($course['CourseName'] ?? $courseId) ?></strong>
                        <a href="history.php" class="btn btn-sm btn-outline-secondary ms-2">View All</a>
                    </div>
                <?php endif; ?>

                <!-- Recent Sync Runs -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Recent Sync Runs</h2>
                    </div>
                    <div class="card-body">
                        <?php
                        $syncStmt = $db->query("
                            SELECT
                                sync_id,
                                started_at,
                                completed_at,
                                status,
                                feed_courses_processed,
                                database_courses_checked,
                                new_courses,
                                updated_courses,
                                reactivated_courses,
                                unchanged_courses,
                                removed_from_hub
                            FROM sync_runs
                            ORDER BY started_at DESC
                            LIMIT 10
                        ");
                        $syncRuns = $syncStmt->fetchAll();
                        ?>

                        <div class="table-responsive">
                            <table class="table table-sm">
                                <thead>
                                    <tr>
                                        <th>Sync ID</th>
                                        <th>Started</th>
                                        <th>Status</th>
                                        <th class="text-center">New</th>
                                        <th class="text-center">Updated</th>
                                        <th class="text-center">Reactivated</th>
                                        <th class="text-center">Unchanged</th>
                                        <th class="text-center">Removed</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($syncRuns as $run) : ?>
                                        <tr>
                                            <td><code><?= $run['sync_id'] ?></code></td>
                                            <td><?= date('M j, Y g:i A', strtotime($run['started_at'])) ?></td>
                                            <td>
                                                <span class="badge bg-<?= $run['status'] === 'completed' ? 'success' : 'warning text-dark' ?>">
                                                    <?= ucfirst($run['status']) ?>
                                                </span>
                                            </td>
                                            <td class="text-center"><?= $run['new_courses'] ?></td>
                                            <td class="text-center"><?= $run['updated_courses'] ?></td>
                                            <td class="text-center"><?= $run['reactivated_courses'] ?></td>
                                            <td class="text-center"><?= $run['unchanged_courses'] ?></td>
                                            <td class="text-center"><?= $run['removed_from_hub'] ?></td>
                                            <td>
                                                <a href="#sync-<?= $run['sync_id'] ?>" class="btn btn-sm btn-outline-primary">View Changes</a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Course Changes -->
                <div class="card">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Course Changes</h2>
                    </div>
                    <div class="card-body">
                        <?php
                        $whereClause = '';
                        $params = [];

                        if ($courseId) {
                            $whereClause = 'WHERE cc.course_id = ?';
                            $params[] = $courseId;
                        }

                        $changesStmt = $db->prepare("
                            SELECT
                                cc.*,
                                sr.started_at as sync_date
                            FROM course_changes cc
                            JOIN sync_runs sr ON cc.sync_id = sr.sync_id
                            $whereClause
                            ORDER BY cc.created_at DESC, cc.course_id, cc.change_id
                            LIMIT 100
                        ");
                        $changesStmt->execute($params);
                        $changes = $changesStmt->fetchAll();
                        ?>

                        <?php if (empty($changes)) : ?>
                            <div class="alert alert-info">
                                <i class="bi bi-info-circle me-2"></i>
                                No course changes found.
                            </div>
                        <?php else : ?>
                            <div class="table-responsive">
                                <table class="table table-sm">
                                    <thead>
                                        <tr>
                                            <th>Date</th>
                                            <th>Course</th>
                                            <th>Change Type</th>
                                            <th>Field</th>
                                            <th>Old Value</th>
                                            <th>New Value</th>
                                            <th>Reason</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php
                                        $currentSyncId = null;
                                        foreach ($changes as $change) :
                                            if ($currentSyncId !== $change['sync_id']) {
                                                $currentSyncId = $change['sync_id'];
                                                ?>
                                                <tr id="sync-<?= $change['sync_id'] ?>">
                                                    <td colspan="7" class="bg-light-subtle">
                                                        <strong>Sync Run #<?= $change['sync_id'] ?></strong> -
                                                        <?= date('M j, Y g:i A', strtotime($change['sync_date'])) ?>
                                                    </td>
                                                </tr>
                                                <?php
                                            }
                                            ?>
                                        <tr>
                                            <td><?= date('M j g:i A', strtotime($change['created_at'])) ?></td>
                                            <td>
                                                <a href="../course.php?id=<?= urlencode($change['course_id']) ?>" class="text-decoration-none">
                                                    <?= htmlspecialchars($change['course_name']) ?>
                                                </a>
                                                <br>
                                                <small class="text-body-secondary"><?= htmlspecialchars($change['course_id']) ?></small>
                                            </td>
                                            <td>
                                                <?php
                                                $badgeClass = match ($change['change_type']) {
                                                    'new' => 'bg-success',
                                                    'updated' => 'bg-primary',
                                                    'reactivated' => 'bg-info',
                                                    'removed_from_hub' => 'bg-warning text-dark',
                                                    'persisted_inactive' => 'bg-secondary',
                                                    default => 'bg-light'
                                                };
                                            ?>
                                                <span class="badge <?= $badgeClass ?>">
                                                    <?= ucfirst(str_replace('_', ' ', $change['change_type'])) ?>
                                                </span>
                                            </td>
                                            <td>
                                                <?php if ($change['field_name']) : ?>
                                                    <code><?= htmlspecialchars($change['field_name']) ?></code>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($change['old_value']) : ?>
                                                    <span class="text-body-secondary" title="<?= htmlspecialchars($change['old_value']) ?>">
                                                        <?= htmlspecialchars(strlen($change['old_value']) > 50 ? substr($change['old_value'], 0, 47) . '...' : $change['old_value']) ?>
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($change['new_value']) : ?>
                                                    <span title="<?= htmlspecialchars($change['new_value']) ?>">
                                                        <?= htmlspecialchars(strlen($change['new_value']) > 50 ? substr($change['new_value'], 0, 47) . '...' : $change['new_value']) ?>
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($change['change_reason']) : ?>
                                                    <small class="text-body-secondary"><?= htmlspecialchars($change['change_reason']) ?></small>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    </main>
</body>
</html>
