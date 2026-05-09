<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/scheduler.php';

requireAuth(true);

$base = APP_BASE_PATH;
$message = '';
$messageType = '';

syncScheduledTaskDefinitions($db);
$registry = scheduledTaskRegistry();

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';
    $taskKey = $_POST['key'] ?? '';
    $taskDefinition = $taskKey !== '' ? scheduledTaskDefinition($taskKey) : null;

    if (($action === 'toggle' || $action === 'run_now' || $action === 'update') && $taskDefinition === null) {
        redirectWithFlash($base . '/settings/scheduler.php', 'That task is not part of the trusted scheduler registry.', 'danger');
    } elseif ($action === 'toggle' && $taskKey) {
        $current = $db->prepare("SELECT enabled FROM scheduled_tasks WHERE key = ?");
        $current->execute([$taskKey]);
        $row = $current->fetch();
        if ($row) {
            $newState = $row['enabled'] ? 0 : 1;
            $db->prepare("UPDATE scheduled_tasks SET enabled = ? WHERE key = ?")->execute([$newState, $taskKey]);
            redirectWithFlash($base . '/settings/scheduler.php', ($newState ? 'Enabled' : 'Disabled') . ': ' . $taskKey, 'success');
        }
    } elseif ($action === 'run_now' && $taskKey) {
        $taskStmt = $db->prepare("SELECT * FROM scheduled_tasks WHERE key = ?");
        $taskStmt->execute([$taskKey]);
        $task = $taskStmt->fetch();

        if ($task) {
            launchTrustedScheduledTaskInBackground($taskKey);
            redirectWithFlash($base . '/settings/scheduler.php', "Started: {$task['label']}. Refresh this page to see results.", 'info');
        }
    } elseif ($action === 'update' && $taskKey) {
        $schedule = trim($_POST['schedule'] ?? '');

        $cronError = validateCronSchedule($schedule);
        if (!$schedule) {
            redirectWithFlash($base . '/settings/scheduler.php', 'Schedule is required.', 'danger');
        } elseif ($cronError) {
            redirectWithFlash($base . '/settings/scheduler.php', $cronError, 'danger');
        } else {
            $runsPerDay = cronRunsPerDay($schedule);
            $freqNote = $runsPerDay > 24 ? " (fires ~{$runsPerDay}x/day)" : '';
            $db->prepare("UPDATE scheduled_tasks SET schedule = ? WHERE key = ?")
                ->execute([$schedule, $taskKey]);
            redirectWithFlash($base . '/settings/scheduler.php', "Updated schedule for '{$taskDefinition['label']}'.{$freqNote}", 'success');
        }
    }
}

// Flash messages
$flash = getFlash();
if ($flash) {
    $message = $flash['message'];
    $messageType = $flash['type'];
}

// Load tasks
$allTasks = $db->query("SELECT * FROM scheduled_tasks ORDER BY sort_order")->fetchAll();
$tasks = [];
$orphanTasks = [];
foreach ($allTasks as $task) {
    $definition = scheduledTaskDefinition($task['key']);
    if ($definition === null) {
        $orphanTasks[] = $task;
        continue;
    }
    $task['trusted_command'] = scheduledTaskCommandDisplay($definition);
    $tasks[] = $task;
}

// Edit mode
$editTask = null;
if (isset($_GET['edit'])) {
    $editStmt = $db->prepare("SELECT * FROM scheduled_tasks WHERE key = ?");
    $editStmt->execute([$_GET['edit']]);
    $candidate = $editStmt->fetch();
    if ($candidate && scheduledTaskDefinition($candidate['key']) !== null) {
        $candidate['trusted_command'] = scheduledTaskCommandDisplay(scheduledTaskDefinition($candidate['key']));
        $editTask = $candidate;
    }
}

// Human-readable schedule descriptions
function describeSchedule(string $schedule): string
{
    return match ($schedule) {
        '* * * * *' => 'Every minute',
        '0 * * * *' => 'Hourly',
        default => (function () use ($schedule) {
            $f = preg_split('/\s+/', $schedule);
            if (count($f) !== 5) {
                return $schedule;
            }
            $parts = [];
            // Step patterns
            if (str_starts_with($f[0], '*/')) {
                return 'Every ' . substr($f[0], 2) . ' minutes';
            }
            if ($f[0] !== '*' && str_starts_with($f[1], '*/')) {
                return 'Every ' . substr($f[1], 2) . ' hours';
            }
            // Minute wildcard with fixed minute = hourly at :NN
            if ($f[1] === '*' && $f[0] !== '*' && !str_contains($f[0], '/')) {
                return 'Hourly at :' . str_pad($f[0], 2, '0', STR_PAD_LEFT);
            }
            // Day of week
            $days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
            if ($f[4] !== '*') {
                $parts[] = $days[(int)$f[4]] ?? $f[4];
            }
            // Time
            if ($f[1] !== '*' && $f[0] !== '*') {
                $parts[] = sprintf('%d:%02d', (int)$f[1], (int)$f[0]);
            } elseif ($f[1] !== '*') {
                $parts[] = sprintf('%d:00', (int)$f[1]);
            }
            // Daily/monthly
            if ($f[4] === '*' && $f[2] === '*') {
                $parts[] = 'daily';
            }
            return implode(' ', $parts) ?: $schedule;
        })(),
    };
}

$page_title = 'Scheduled Tasks';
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
                        <a class="nav-link active" href="<?= $base ?>/settings/scheduler.php">Scheduled Tasks</a>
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
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h1 class="mb-2">Scheduled Tasks</h1>
                            <p class="text-body-secondary mb-0">Manage schedules for the trusted background tasks shipped with the app. One cron entry runs them all.</p>
                        </div>
                        <code class="small">* * * * * php tools/run_scheduler.php</code>
                    </div>
                </div>

                <?php if ($message) : ?>
                    <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
                <?php endif; ?>

                <?php if (!empty($orphanTasks)) : ?>
                <div class="alert alert-warning">
                    Ignoring <?= count($orphanTasks) ?> database task<?= count($orphanTasks) === 1 ? '' : 's' ?> that are not in the trusted code registry.
                </div>
                <?php endif; ?>

                <?php if ($editTask) : ?>
                <!-- Edit Task Form -->
                <div class="card bg-body-tertiary-subtle mb-4">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h5 mb-0">Edit: <?= htmlspecialchars($editTask['label']) ?></h2>
                        <a href="<?= $base ?>/settings/scheduler.php" class="btn btn-sm btn-outline-secondary">Cancel</a>
                    </div>
                    <div class="card-body">
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="update">
                            <input type="hidden" name="key" value="<?= htmlspecialchars($editTask['key']) ?>">
                            <div class="row">
                                <div class="col-md-3 mb-3">
                                    <label class="form-label">Key</label>
                                    <input type="text" class="form-control" value="<?= htmlspecialchars($editTask['key']) ?>" disabled>
                                </div>
                                <div class="col-md-5 mb-3">
                                    <label class="form-label">Trusted Command</label>
                                    <input type="text" class="form-control" value="<?= htmlspecialchars($editTask['trusted_command']) ?>" disabled>
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label class="form-label">Platform</label>
                                    <input type="text" class="form-control" value="<?= htmlspecialchars(ucfirst($editTask['platform'])) ?>" disabled>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="edit_schedule" class="form-label">Schedule <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="edit_schedule" name="schedule" required value="<?= htmlspecialchars($editTask['schedule']) ?>">
                                <div class="form-text">5-field cron expression: <code>minute hour day-of-month month day-of-week</code></div>
                            </div>
                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-primary">Save Changes</button>
                                <a href="<?= $base ?>/settings/scheduler.php" class="btn btn-outline-secondary">Cancel</a>
                            </div>
                        </form>
                    </div>
                </div>
                <?php endif; ?>

                <div class="card bg-body-tertiary-subtle">
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead class="table-dark-subtle">
                                    <tr>
                                        <th scope="col">Task</th>
                                        <th scope="col">Schedule</th>
                                        <th scope="col">Platform</th>
                                        <th scope="col">Last Run</th>
                                        <th scope="col">Next Run</th>
                                        <th scope="col">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($tasks as $task) : ?>
                                        <tr class="<?= $task['enabled'] ? '' : 'opacity-50' ?>">
                                            <td>
                                                <strong><?= htmlspecialchars($task['label']) ?></strong>
                                                <br><code class="small text-body-secondary"><?= htmlspecialchars($task['trusted_command']) ?></code>
                                            </td>
                                            <td>
                                                <?php $rpd = cronRunsPerDay($task['schedule']); ?>
                                                <span class="small"><?= htmlspecialchars(describeSchedule($task['schedule'])) ?></span>
                                                <?php if ($rpd > 24) : ?>
                                                    <span class="badge bg-warning-subtle text-warning-emphasis"><?= $rpd ?>x/day</span>
                                                <?php endif; ?>
                                                <br><code class="small text-body-secondary"><?= htmlspecialchars($task['schedule']) ?></code>
                                            </td>
                                            <td>
                                                <?php if ($task['platform'] === 'windows') : ?>
                                                    <span class="badge bg-info-subtle text-info-emphasis">Windows</span>
                                                <?php elseif ($task['platform'] === 'linux') : ?>
                                                    <span class="badge bg-secondary-subtle text-body-emphasis">Linux</span>
                                                <?php else : ?>
                                                    <span class="badge bg-secondary-subtle text-body-emphasis">Any</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($task['last_run_at']) : ?>
                                                    <span class="small"><?= htmlspecialchars($task['last_run_at']) ?></span>
                                                    <br>
                                                    <?php if ((int)$task['last_exit_code'] === 0) : ?>
                                                        <span class="badge bg-success-subtle text-success-emphasis">OK</span>
                                                    <?php else : ?>
                                                        <span class="badge bg-danger-subtle text-danger-emphasis">Exit <?= (int)$task['last_exit_code'] ?></span>
                                                    <?php endif; ?>
                                                    <span class="text-body-secondary small"><?= round((float)$task['last_duration_seconds'], 1) ?>s</span>
                                                <?php else : ?>
                                                    <span class="text-body-secondary small">Never</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($task['next_run_at']) : ?>
                                                    <span class="small"><?= htmlspecialchars($task['next_run_at']) ?></span>
                                                <?php elseif ($task['enabled']) : ?>
                                                    <span class="small"><?= nextRunTime($task['schedule'], new DateTimeImmutable())->format('Y-m-d H:i') ?></span>
                                                <?php else : ?>
                                                    <span class="text-body-secondary small">Disabled</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div class="d-flex gap-1">
                                                    <form method="post" class="d-inline">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="action" value="toggle">
                                                        <input type="hidden" name="key" value="<?= htmlspecialchars($task['key']) ?>">
                                                        <button type="submit" class="btn btn-sm btn-outline-<?= $task['enabled'] ? 'warning' : 'success' ?>">
                                                            <?= $task['enabled'] ? 'Disable' : 'Enable' ?>
                                                        </button>
                                                    </form>
                                                    <a href="<?= $base ?>/settings/scheduler.php?edit=<?= urlencode($task['key']) ?>" class="btn btn-sm btn-outline-secondary">Edit</a>
                                                    <form method="post" class="d-inline">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="action" value="run_now">
                                                        <input type="hidden" name="key" value="<?= htmlspecialchars($task['key']) ?>">
                                                        <button type="submit" class="btn btn-sm btn-outline-primary">Run Now</button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                        <?php if ($task['last_output']) : ?>
                                            <tr>
                                                <td colspan="6" class="p-0">
                                                    <details class="px-3 py-2">
                                                        <summary class="small text-body-secondary">Last output</summary>
                                                        <pre class="small bg-body-secondary p-2 rounded mt-2 mb-0" style="max-height: 300px; overflow: auto;"><?= htmlspecialchars($task['last_output']) ?></pre>
                                                    </details>
                                                </td>
                                            </tr>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
