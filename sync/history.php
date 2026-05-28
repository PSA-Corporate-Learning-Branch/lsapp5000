<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth(1);

$base = APP_BASE_PATH;

// Active tab — default to 'courses'
$activeTab = $_GET['tab'] ?? 'courses';
if (!in_array($activeTab, ['courses', 'enrolment'], true)) {
    $activeTab = 'courses';
}

$syncType = $activeTab === 'enrolment' ? 'enrolment' : 'course';

// Filter parameters
$courseId = $_GET['course_id'] ?? '';
$changeType = $_GET['change_type'] ?? '';
$syncId = $_GET['sync_id'] ?? '';

// Get sync runs for the active tab
$syncRunsStmt = $db->prepare("
    SELECT sync_id, started_at, status,
           new_courses, updated_courses, reactivated_courses,
           unchanged_courses, removed_from_hub,
           classes_parsed, classes_updated, log_file_path
    FROM sync_runs
    WHERE sync_type = ?
    ORDER BY started_at DESC
    LIMIT 20
");
$syncRunsStmt->execute([$syncType]);
$syncRuns = $syncRunsStmt->fetchAll();

// Course-specific: filter options and change log
$changeTypes = [];
$changes = [];
$totalChanges = 0;
$filteredCourseName = '';

if ($activeTab === 'courses') {
    $changeTypes = $db->query("
        SELECT DISTINCT change_type FROM course_changes ORDER BY change_type
    ")->fetchAll(PDO::FETCH_COLUMN);

    $conditions = [];
    $params = [];

    if ($courseId) {
        $conditions[] = 'cc.course_id = :course_id';
        $params[':course_id'] = $courseId;
    }
    if ($changeType) {
        $conditions[] = 'cc.change_type = :change_type';
        $params[':change_type'] = $changeType;
    }
    if ($syncId) {
        $conditions[] = 'cc.sync_id = :sync_id';
        $params[':sync_id'] = $syncId;
    }

    $whereClause = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

    $changesStmt = $db->prepare("
        SELECT cc.*, sr.started_at as sync_date
        FROM course_changes cc
        JOIN sync_runs sr ON cc.sync_id = sr.sync_id
        $whereClause
        ORDER BY cc.created_at DESC, cc.course_id, cc.change_id
        LIMIT 200
    ");
    $changesStmt->execute($params);
    $changes = $changesStmt->fetchAll();
    $totalChanges = count($changes);

    if ($courseId) {
        $stmt = $db->prepare("SELECT course_name FROM courses WHERE course_id = ?");
        $stmt->execute([$courseId]);
        $row = $stmt->fetch();
        $filteredCourseName = $row['course_name'] ?? $courseId;
    }
}

$page_title = 'Sync History';
include __DIR__ . '/../includes/header.php';
?>

<style>
.collapse-horizontal {
    transition: none !important;
}
#mainContent {
    transition: none !important;
}
@media (max-width: 768px) {
    #filterSidebar {
        position: fixed;
        top: 0;
        left: 0;
        height: 100vh;
        z-index: 1050;
        width: 300px !important;
    }
    #mainContent {
        margin-left: 0 !important;
        width: 100% !important;
    }
}
</style>

<div class="container-fluid">
    <div class="row">
        <!-- Collapsible Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4 collapse collapse-horizontal show" id="filterSidebar" style="min-height: 100vh;">

            <!-- Sync Type Navigation -->
            <h2 class="h5 mb-3">Sync Type</h2>
            <div class="list-group mb-4">
                <a href="<?= $base ?>/sync/?tab=courses" class="list-group-item list-group-item-action">
                    Course Catalog Sync
                </a>
                <a href="<?= $base ?>/sync/?tab=enrolment" class="list-group-item list-group-item-action">
                    Enrolment Number Sync
                </a>
                <a href="<?= $base ?>/sync/history.php?tab=courses" class="list-group-item list-group-item-action <?= $activeTab === 'courses' ? 'active' : '' ?>">
                    <i class="bi bi-clock-history me-1" aria-hidden="true"></i> Course Sync History
                </a>
                <a href="<?= $base ?>/sync/history.php?tab=enrolment" class="list-group-item list-group-item-action <?= $activeTab === 'enrolment' ? 'active' : '' ?>">
                    <i class="bi bi-clock-history me-1" aria-hidden="true"></i> Enrolment Sync History
                </a>
            </div>

            <?php if ($activeTab === 'courses') : ?>
            <h2 class="h5 mb-4">Filters</h2>

            <form method="get" action="">
                <input type="hidden" name="tab" value="courses">
                <!-- Course search -->
                <div class="mb-4">
                    <label for="course_id" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Course ID</label>
                    <input type="text" class="form-control" id="course_id" name="course_id"
                           value="<?= htmlspecialchars($courseId) ?>"
                           placeholder="e.g. COURSE001">
                </div>

                <!-- Change Type -->
                <?php if (!empty($changeTypes)) : ?>
                <div class="mb-4">
                    <label for="change_type" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Change Type</label>
                    <select class="form-select" id="change_type" name="change_type">
                        <option value="">All Types</option>
                        <?php foreach ($changeTypes as $type) : ?>
                        <option value="<?= htmlspecialchars($type) ?>"
                                <?= $changeType === $type ? 'selected' : '' ?>>
                            <?= ucfirst(str_replace('_', ' ', htmlspecialchars($type))) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <!-- Sync Run -->
                <?php if (!empty($syncRuns)) : ?>
                <div class="mb-4">
                    <label for="sync_id" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Sync Run</label>
                    <select class="form-select" id="sync_id" name="sync_id">
                        <option value="">All Runs</option>
                        <?php foreach ($syncRuns as $run) : ?>
                        <option value="<?= htmlspecialchars($run['sync_id']) ?>"
                                <?= $syncId === (string)$run['sync_id'] ? 'selected' : '' ?>>
                            <?= date('M j, Y g:i A', strtotime($run['started_at'])) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <button type="submit" class="btn btn-primary w-100 mb-2">Apply Filters</button>
                <a href="history.php?tab=courses" class="btn btn-secondary w-100 mb-4">Clear All</a>
            </form>
            <?php endif; ?>

            <!-- Recent Sync Runs summary -->
            <?php if (!empty($syncRuns)) : ?>
            <h2 class="h5 mb-3 mt-4">Recent Runs</h2>
                <?php foreach (array_slice($syncRuns, 0, 5) as $run) :
                    $runStatusClass = match ($run['status']) {
                        'completed' => 'bg-success-subtle text-success-emphasis',
                        'error' => 'bg-danger-subtle text-danger-emphasis',
                        'running' => 'bg-warning-subtle text-warning-emphasis',
                        default => 'bg-secondary-subtle text-body-emphasis'
                    };
    ?>
            <div class="mb-2 small">
                <span class="badge <?= $runStatusClass ?>"><?= ucfirst(htmlspecialchars($run['status'])) ?></span>
                <span class="text-body-secondary"><?= date('M j g:i A', strtotime($run['started_at'])) ?></span>
                    <?php if ($activeTab === 'enrolment') :
                        $parsed = (int)($run['classes_parsed'] ?? 0);
                        $updated = (int)($run['classes_updated'] ?? 0);
                        ?>
                <br><span class="text-body-secondary ms-4"><?= $parsed ?> parsed, <?= $updated ?> updated</span>
                    <?php else :
                        $runChanges = ($run['new_courses'] ?? 0) + ($run['updated_courses'] ?? 0)
                             + ($run['reactivated_courses'] ?? 0) + ($run['removed_from_hub'] ?? 0);
                        if ($runChanges > 0) : ?>
                <br><a href="?tab=courses&sync_id=<?= urlencode($run['sync_id']) ?>" class="text-body-secondary ms-4"><?= $runChanges ?> change<?= $runChanges !== 1 ? 's' : '' ?></a>
                        <?php endif;
                    endif; ?>
            </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <!-- Main Content -->
        <div class="col p-4" id="mainContent">
            <!-- Header -->
            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                <div class="d-flex align-items-center justify-content-between">
                    <div class="d-flex align-items-center">
                        <button class="btn btn-outline-secondary me-3" type="button"
                                data-bs-toggle="collapse" data-bs-target="#filterSidebar"
                                aria-expanded="true" aria-controls="filterSidebar"
                                aria-label="Toggle sidebar">
                            <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                        </button>
                        <div>
                            <h1 class="mb-2"><?= $activeTab === 'enrolment' ? 'Enrolment' : 'Course' ?> Sync History</h1>
                            <p class="text-body-secondary mb-0">
                                <?php if ($activeTab === 'enrolment') : ?>
                                    ELM enrolment synchronization runs
                                <?php elseif ($filteredCourseName) : ?>
                                    Changes for <strong><?= htmlspecialchars($filteredCourseName) ?></strong>
                                    — <?= number_format($totalChanges) ?> result<?= $totalChanges !== 1 ? 's' : '' ?>
                                <?php else : ?>
                                    Course catalog synchronization changes
                                    — <?= number_format($totalChanges) ?> result<?= $totalChanges !== 1 ? 's' : '' ?>
                                <?php endif; ?>
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Sync Runs Table -->
            <div class="card mt-3">
                <div class="card-header">
                    <h2 class="h5 mb-0">Sync Runs</h2>
                </div>
                <div class="card-body">
                    <?php if (empty($syncRuns)) : ?>
                        <p class="text-body-secondary mb-0">No sync runs recorded yet.</p>
                    <?php elseif ($activeTab === 'enrolment') : ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle">
                            <thead>
                                <tr>
                                    <th>Started</th>
                                    <th>Status</th>
                                    <th class="text-center">Classes Parsed</th>
                                    <th class="text-center">Classes Updated</th>
                                    <th>Log</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($syncRuns as $run) : ?>
                                <tr>
                                    <td><?= date('M j, Y g:i A', strtotime($run['started_at'])) ?></td>
                                    <td>
                                        <?php
                                        $badgeClass = match ($run['status']) {
                                            'completed' => 'bg-success-subtle text-success-emphasis',
                                            'error' => 'bg-danger-subtle text-danger-emphasis',
                                            'running' => 'bg-warning-subtle text-warning-emphasis',
                                            default => 'bg-secondary-subtle text-body-emphasis'
                                        };
    ?>
                                        <span class="badge <?= $badgeClass ?>">
                                            <?= ucfirst(htmlspecialchars($run['status'])) ?>
                                        </span>
                                    </td>
                                    <td class="text-center"><?= (int)($run['classes_parsed'] ?? 0) ?></td>
                                    <td class="text-center"><?= (int)($run['classes_updated'] ?? 0) ?></td>
                                    <td>
                                        <?php if ($run['log_file_path']) : ?>
                                            <a href="view_log.php?file=<?= urlencode($run['log_file_path']) ?>" class="btn btn-sm btn-outline-primary" target="_blank">View Log</a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php else : ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle">
                            <thead>
                                <tr>
                                    <th>Started</th>
                                    <th>Status</th>
                                    <th class="text-center">New</th>
                                    <th class="text-center">Updated</th>
                                    <th class="text-center">Reactivated</th>
                                    <th class="text-center">Unchanged</th>
                                    <th class="text-center">Removed</th>
                                    <th><span class="visually-hidden">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($syncRuns as $run) : ?>
                                <tr>
                                    <td><?= date('M j, Y g:i A', strtotime($run['started_at'])) ?></td>
                                    <td>
                                        <span class="badge bg-<?= $run['status'] === 'completed' ? 'success' : 'warning text-dark' ?>">
                                            <?= ucfirst(htmlspecialchars($run['status'])) ?>
                                        </span>
                                    </td>
                                    <td class="text-center"><?= (int)$run['new_courses'] ?></td>
                                    <td class="text-center"><?= (int)$run['updated_courses'] ?></td>
                                    <td class="text-center"><?= (int)$run['reactivated_courses'] ?></td>
                                    <td class="text-center"><?= (int)$run['unchanged_courses'] ?></td>
                                    <td class="text-center"><?= (int)$run['removed_from_hub'] ?></td>
                                    <td>
                                        <a href="?tab=courses&sync_id=<?= urlencode($run['sync_id']) ?>" class="btn btn-sm btn-outline-primary">View Changes</a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($activeTab === 'courses') : ?>
            <!-- Course Changes Table -->
            <div class="card mt-3">
                <div class="card-header">
                    <h2 class="h5 mb-0">Course Changes</h2>
                </div>
                <div class="card-body">
                    <?php if (empty($changes)) : ?>
                        <p class="text-body-secondary mb-0">No course changes found.</p>
                    <?php else : ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle">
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
                                <tr>
                                    <th colspan="7" scope="colgroup" class="bg-body-secondary-subtle">
                                        Sync Run #<?= htmlspecialchars($change['sync_id']) ?> &mdash;
                                        <?= date('M j, Y g:i A', strtotime($change['sync_date'])) ?>
                                    </th>
                                </tr>
                                        <?php
                                    }
                                    $badgeClass = match ($change['change_type']) {
                                        'new' => 'bg-success',
                                        'updated' => 'bg-primary',
                                        'reactivated' => 'bg-info',
                                        'removed_from_hub' => 'bg-warning text-dark',
                                        'persisted_inactive' => 'bg-secondary',
                                        default => 'bg-secondary-subtle text-body-emphasis'
                                    };
                                    ?>
                                <tr>
                                    <td class="text-nowrap"><?= date('M j g:i A', strtotime($change['created_at'])) ?></td>
                                    <td>
                                        <a href="<?= $base ?>/course.php?id=<?= urlencode($change['course_id']) ?>" class="text-decoration-none">
                                            <?= htmlspecialchars($change['course_name']) ?>
                                        </a>
                                        <br><small class="text-body-secondary"><?= htmlspecialchars($change['course_id']) ?></small>
                                    </td>
                                    <td>
                                        <span class="badge <?= $badgeClass ?>">
                                            <?= ucfirst(str_replace('_', ' ', htmlspecialchars($change['change_type']))) ?>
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
                                                <?= htmlspecialchars(mb_strlen($change['old_value']) > 50 ? mb_substr($change['old_value'], 0, 47) . '...' : $change['old_value']) ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($change['new_value']) : ?>
                                            <span title="<?= htmlspecialchars($change['new_value']) ?>">
                                                <?= htmlspecialchars(mb_strlen($change['new_value']) > 50 ? mb_substr($change['new_value'], 0, 47) . '...' : $change['new_value']) ?>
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
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var sidebar = document.getElementById('filterSidebar');
    var mainContent = document.getElementById('mainContent');
    var toggleButton = document.querySelector('[data-bs-target="#filterSidebar"]');
    var SIDEBAR_KEY = 'syncHistory_sidebarVisible';

    function saveSidebarState(isVisible) {
        localStorage.setItem(SIDEBAR_KEY, isVisible ? 'true' : 'false');
    }

    function updateLayout(sidebarVisible) {
        if (window.innerWidth >= 768) {
            if (sidebarVisible) {
                mainContent.classList.remove('col-12');
                mainContent.classList.add('col');
            } else {
                mainContent.classList.remove('col');
                mainContent.classList.add('col-12');
            }
        }
    }

    var saved = localStorage.getItem(SIDEBAR_KEY);
    if (saved === 'false') {
        sidebar.classList.remove('show');
        updateLayout(false);
        toggleButton.setAttribute('aria-expanded', 'false');
    } else {
        updateLayout(true);
    }

    sidebar.addEventListener('shown.bs.collapse', function() {
        updateLayout(true);
        toggleButton.setAttribute('aria-expanded', 'true');
        saveSidebarState(true);
    });
    sidebar.addEventListener('hidden.bs.collapse', function() {
        updateLayout(false);
        toggleButton.setAttribute('aria-expanded', 'false');
        saveSidebarState(false);
    });
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
