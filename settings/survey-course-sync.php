<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/surveys_db.php';
require_once __DIR__ . '/../includes/survey_course_sync_service.php';

// Super-admin only, like the rest of the settings hub
requireAuth(true);

$base = APP_BASE_PATH;
$pageUrl = $base . '/settings/survey-course-sync.php';
$message = '';
$messageType = '';
$surveysDb = getSurveysDb();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    if (($_POST['action'] ?? '') === 'run_now') {
        // Run in-request rather than via the background launcher: it is one
        // query plus a handful of inserts, and the admin wants the answer now.
        try {
            $result = runSurveyCourseSync($db, $surveysDb);
            $lines = surveyCourseSyncReportLines($result, false);
            $warnings = count($result['duplicates']) + count($result['invalid']);
            redirectWithFlash($pageUrl, end($lines), $warnings > 0 ? 'warning' : 'success');
        } catch (Throwable $e) {
            redirectWithFlash($pageUrl, 'Course survey sync failed: ' . $e->getMessage(), 'danger');
        }
    }
}

$flash = getFlash();
if ($flash) {
    $message = $flash['message'];
    $messageType = $flash['type'];
}

// Preview: what a run would do right now
$preview = runSurveyCourseSync($db, $surveysDb, true);

// Surveys still waiting on an admin (form secret + activation)
$pendingSurveys = $surveysDb->query("
    SELECT id, form_id, name, course_id, created_at
    FROM surveys
    WHERE status = 'pending'
    ORDER BY created_at DESC, id DESC
")->fetchAll();

// Course names live in the main DB; surveys.db only holds the course_id.
$pendingCourseNames = [];
$pendingCourseIds = array_values(array_unique(array_filter(array_column($pendingSurveys, 'course_id'))));
if ($pendingCourseIds !== []) {
    $placeholders = implode(',', array_fill(0, count($pendingCourseIds), '?'));
    $namesStmt = $db->prepare("SELECT course_id, course_name FROM courses WHERE course_id IN ($placeholders)");
    $namesStmt->execute($pendingCourseIds);
    $pendingCourseNames = $namesStmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

$taskStmt = $db->prepare("SELECT schedule, enabled, last_run_at, last_exit_code, last_output FROM scheduled_tasks WHERE key = ?");
$taskStmt->execute(['survey_course_sync']);
$task = $taskStmt->fetch() ?: null;

/**
 * Link a course id to its course page.
 */
function surveyCourseSyncCourseLink(string $base, string $courseId, string $courseName): string
{
    $label = $courseName !== '' ? $courseName : $courseId;
    return '<a href="' . htmlspecialchars($base . '/course.php?id=' . rawurlencode($courseId)) . '">'
        . htmlspecialchars($label) . '</a>';
}

$page_title = 'Course Survey Sync';
include __DIR__ . '/../includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
                <h2 class="h5 mb-4">Settings</h2>
                <ul class="nav flex-column">
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/demographic-api.php">Demographic API</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/email-notifications.php">Email Notifications</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/github.php">GitHub</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/page-feedback.php">Page Feedback</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/scheduling.php">Class Scheduling</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link active" aria-current="page" href="<?= $base ?>/settings/survey-course-sync.php">Course Survey Sync</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/scheduler.php">Scheduled Tasks</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/backup-status.php">Backup Status</a>
                    </li>
                </ul>
                <hr>
                <a href="<?= $base ?>/settings/" class="btn btn-sm btn-outline-secondary w-100">
                    <i class="bi bi-arrow-left"></i> All Settings
                </a>
            </div>

            <!-- Main Content -->
            <div class="col-md-9 p-4">
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <h1 class="mb-2">Course Survey Sync<?= docInfoIcon('docs/guides/surveys.md', 'About surveys') ?></h1>
                    <p class="text-body-secondary mb-0">
                        Adds a <strong>pending</strong> survey for every Active course whose CHEFS form ID
                        doesn't have one yet. Existing surveys are never changed. An admin then adds the
                        form secret and activates the survey before responses can be synced.
                    </p>
                </div>

                <?php if ($message) : ?>
                    <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible" role="alert">
                        <?= htmlspecialchars($message) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <div class="card mb-4">
                    <div class="card-header d-flex align-items-center justify-content-between">
                        <h2 class="h5 mb-0">Run</h2>
                        <?php if ($task === null) : ?>
                            <span class="badge text-bg-secondary">Not scheduled</span>
                        <?php elseif ((int) $task['enabled'] === 1) : ?>
                            <span class="badge text-bg-success">Scheduled</span>
                        <?php else : ?>
                            <span class="badge text-bg-secondary">Scheduled task disabled</span>
                        <?php endif; ?>
                    </div>
                    <div class="card-body">
                        <dl class="row mb-3">
                            <dt class="col-sm-4">Schedule</dt>
                            <dd class="col-sm-8">
                                <?php if ($task !== null) : ?>
                                    <code><?= htmlspecialchars($task['schedule']) ?></code>
                                    — <a href="<?= $base ?>/settings/scheduler.php">change in Scheduled Tasks</a>
                                <?php else : ?>
                                    The scheduler registers this task on its next run.
                                <?php endif; ?>
                            </dd>
                            <dt class="col-sm-4">Last scheduled run</dt>
                            <dd class="col-sm-8">
                                <?php if (!empty($task['last_run_at'])) : ?>
                                    <?= htmlspecialchars($task['last_run_at']) ?>
                                    <?php if ((int) $task['last_exit_code'] === 0) : ?>
                                        <span class="badge bg-success-subtle text-success-emphasis">OK</span>
                                    <?php else : ?>
                                        <span class="badge bg-danger-subtle text-danger-emphasis">Exit <?= (int) $task['last_exit_code'] ?></span>
                                    <?php endif; ?>
                                <?php else : ?>
                                    Never
                                <?php endif; ?>
                            </dd>
                        </dl>
                        <?php if (!empty($task['last_output'])) : ?>
                            <details class="mb-3">
                                <summary>Output of the last scheduled run</summary>
                                <pre class="bg-body-tertiary border rounded p-2 mt-2 mb-0 small"><?= htmlspecialchars($task['last_output']) ?></pre>
                            </details>
                        <?php endif; ?>

                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="run_now">
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-arrow-repeat" aria-hidden="true"></i> Run sync now
                            </button>
                            <span class="form-text ms-2">
                                <?= count($preview['to_add']) ?> survey(s) would be added.
                            </span>
                        </form>
                    </div>
                </div>

                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Would be added (<?= count($preview['to_add']) ?>)</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary small">
                            <?= $preview['checked'] ?> Active course(s) have a CHEFS form ID;
                            <?= $preview['existing'] ?> already have a survey.
                        </p>
                        <?php if ($preview['to_add'] === []) : ?>
                            <p class="mb-0">Nothing to add — every Active course's form already has a survey.</p>
                        <?php else : ?>
                            <div class="table-responsive">
                                <table class="table table-sm mb-0">
                                    <thead>
                                        <tr><th scope="col">Course</th><th scope="col">CHEFS form ID</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($preview['to_add'] as $row) : ?>
                                            <tr>
                                                <td><?= surveyCourseSyncCourseLink($base, $row['course_id'], $row['course_name']) ?></td>
                                                <td><code><?= htmlspecialchars($row['form_id']) ?></code></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($preview['duplicates'] !== [] || $preview['invalid'] !== []) : ?>
                    <div class="card mb-4 border-warning-subtle">
                        <div class="card-header bg-warning-subtle text-warning-emphasis">
                            <h2 class="h5 mb-0">Needs attention (<?= count($preview['duplicates']) + count($preview['invalid']) ?>)</h2>
                        </div>
                        <div class="card-body">
                            <p class="text-body-secondary small">
                                These courses are skipped until their CHEFS form ID is fixed on the course.
                            </p>
                            <div class="table-responsive">
                                <table class="table table-sm mb-0">
                                    <thead>
                                        <tr><th scope="col">Course</th><th scope="col">CHEFS form ID</th><th scope="col">Problem</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($preview['duplicates'] as $row) : ?>
                                            <tr>
                                                <td><?= surveyCourseSyncCourseLink($base, $row['course_id'], $row['course_name']) ?></td>
                                                <td><code><?= htmlspecialchars($row['form_id']) ?></code></td>
                                                <td>Same form as <?= surveyCourseSyncCourseLink($base, $row['other_course_id'], $row['other_course_name']) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        <?php foreach ($preview['invalid'] as $row) : ?>
                                            <tr>
                                                <td><?= surveyCourseSyncCourseLink($base, $row['course_id'], $row['course_name']) ?></td>
                                                <td><code><?= htmlspecialchars(json_encode($row['form_id']) ?: '') ?></code></td>
                                                <td>Not a valid CHEFS form ID (expected a lowercase UUID, no spaces)</td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Pending surveys (<?= count($pendingSurveys) ?>)</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary small">
                            Added but not yet configured. Open each one to enter its CHEFS form secret and activate it.
                        </p>
                        <?php if ($pendingSurveys === []) : ?>
                            <p class="mb-0">No pending surveys.</p>
                        <?php else : ?>
                            <div class="table-responsive">
                                <table class="table table-sm mb-0">
                                    <thead>
                                        <tr>
                                            <th scope="col">Course</th>
                                            <th scope="col">CHEFS form ID</th>
                                            <th scope="col">Added</th>
                                            <th scope="col"><span class="visually-hidden">Actions</span></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($pendingSurveys as $survey) : ?>
                                            <?php $courseId = (string) ($survey['course_id'] ?? ''); ?>
                                            <tr>
                                                <td>
                                                    <?php if ($courseId === '') : ?>
                                                        <span class="text-body-secondary">No course</span>
                                                    <?php elseif (array_key_exists($courseId, $pendingCourseNames)) : ?>
                                                        <?= surveyCourseSyncCourseLink($base, $courseId, (string) $pendingCourseNames[$courseId]) ?>
                                                    <?php else : ?>
                                                        <span class="text-body-secondary"><?= htmlspecialchars($courseId) ?> (course not found)</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td><code><?= htmlspecialchars($survey['form_id']) ?></code></td>
                                                <td><?= htmlspecialchars($survey['created_at']) ?></td>
                                                <td class="text-end">
                                                    <a href="<?= $base ?>/surveys/edit.php?id=<?= (int) $survey['id'] ?>" class="btn btn-sm btn-outline-primary">Configure<span class="visually-hidden"> survey for <?= htmlspecialchars((string) ($pendingCourseNames[$courseId] ?? '') ?: $survey['form_id']) ?></span></a>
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
<?php include __DIR__ . '/../includes/footer.php'; ?>
