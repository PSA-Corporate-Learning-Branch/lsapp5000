<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/scheduler.php';

requireAuth(true);

$base = APP_BASE_PATH;
$message = '';
$messageType = '';

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';
    $taskKey = $_POST['key'] ?? '';

    if ($action === 'toggle' && $taskKey) {
        $current = $db->prepare("SELECT enabled FROM scheduled_tasks WHERE key = ?");
        $current->execute([$taskKey]);
        $row = $current->fetch();
        if ($row) {
            $newState = $row['enabled'] ? 0 : 1;
            $db->prepare("UPDATE scheduled_tasks SET enabled = ? WHERE key = ?")->execute([$newState, $taskKey]);
            $message = ($newState ? 'Enabled' : 'Disabled') . ': ' . $taskKey;
            $messageType = 'success';
        }
    } elseif ($action === 'run_now' && $taskKey) {
        $taskStmt = $db->prepare("SELECT * FROM scheduled_tasks WHERE key = ?");
        $taskStmt->execute([$taskKey]);
        $task = $taskStmt->fetch();

        if ($task) {
            $projectRoot = dirname(__DIR__) . '/';
            $command = PHP_BINARY . ' ' . $projectRoot . $task['command'];
            $startTime = microtime(true);

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $process = proc_open($command, $descriptors, $pipes, $projectRoot);
            if (is_resource($process)) {
                fclose($pipes[0]);
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exitCode = proc_close($process);
                $duration = round(microtime(true) - $startTime, 2);

                $output = trim($stdout . ($stderr ? "\n--- STDERR ---\n" . $stderr : ''));
                $lastOutput = mb_strlen($output) > 4096 ? '...' . mb_substr($output, -4093) : $output;

                $now = new DateTimeImmutable();
                $nextRun = nextRunTime($task['schedule'], $now);
                $db->prepare("UPDATE scheduled_tasks SET last_run_at = ?, last_duration_seconds = ?, last_exit_code = ?, last_output = ?, next_run_at = ? WHERE key = ?")
                    ->execute([$now->format('Y-m-d H:i:s'), $duration, $exitCode, $lastOutput, $nextRun->format('Y-m-d H:i:s'), $taskKey]);

                $message = "Ran {$task['label']}: exit code $exitCode ({$duration}s)";
                $messageType = $exitCode === 0 ? 'success' : 'danger';
            } else {
                $message = "Failed to start: {$task['label']}";
                $messageType = 'danger';
            }
        }
    } elseif ($action === 'create') {
        $newKey = trim($_POST['key'] ?? '');
        $label = sanitizeText($_POST['label'] ?? '');
        $command = trim($_POST['command'] ?? '');
        $schedule = trim($_POST['schedule'] ?? '');
        $platform = $_POST['platform'] ?? 'any';

        if (!$newKey || !$label || !$command || !$schedule) {
            $message = 'Key, label, command, and schedule are required.';
            $messageType = 'danger';
        } elseif (!preg_match('/^[a-z0-9_]+$/', $newKey)) {
            $message = 'Key must be lowercase alphanumeric with underscores only.';
            $messageType = 'danger';
        } elseif (!preg_match('/^[0-9*\/,\- ]+$/', $schedule) || count(preg_split('/\s+/', $schedule)) !== 5) {
            $message = 'Invalid cron expression.';
            $messageType = 'danger';
        } elseif (!in_array($platform, ['any', 'linux', 'windows'])) {
            $message = 'Invalid platform.';
            $messageType = 'danger';
        } else {
            $existing = $db->prepare("SELECT 1 FROM scheduled_tasks WHERE key = ?");
            $existing->execute([$newKey]);
            if ($existing->fetchColumn()) {
                $message = "Task key '$newKey' already exists.";
                $messageType = 'danger';
            } else {
                $maxSort = (int)$db->query("SELECT COALESCE(MAX(sort_order), 0) FROM scheduled_tasks")->fetchColumn();
                $db->prepare("INSERT INTO scheduled_tasks (key, label, command, schedule, platform, sort_order) VALUES (?, ?, ?, ?, ?, ?)")
                    ->execute([$newKey, $label, $command, $schedule, $platform, $maxSort + 1]);
                $message = "Task '$label' created.";
                $messageType = 'success';
            }
        }
    } elseif ($action === 'update' && $taskKey) {
        $label = sanitizeText($_POST['label'] ?? '');
        $command = trim($_POST['command'] ?? '');
        $schedule = trim($_POST['schedule'] ?? '');
        $platform = $_POST['platform'] ?? 'any';

        if (!$label || !$command || !$schedule) {
            $message = 'Label, command, and schedule are required.';
            $messageType = 'danger';
        } elseif (!preg_match('/^[0-9*\/,\- ]+$/', $schedule) || count(preg_split('/\s+/', $schedule)) !== 5) {
            $message = 'Invalid cron expression.';
            $messageType = 'danger';
        } elseif (!in_array($platform, ['any', 'linux', 'windows'])) {
            $message = 'Invalid platform.';
            $messageType = 'danger';
        } else {
            $db->prepare("UPDATE scheduled_tasks SET label = ?, command = ?, schedule = ?, platform = ? WHERE key = ?")
                ->execute([$label, $command, $schedule, $platform, $taskKey]);
            $message = "Task '$label' updated.";
            $messageType = 'success';
        }
    } elseif ($action === 'delete' && $taskKey) {
        $db->prepare("DELETE FROM scheduled_tasks WHERE key = ?")->execute([$taskKey]);
        $message = "Task '$taskKey' deleted.";
        $messageType = 'success';
    }

    header("Location: {$base}/settings/scheduler.php" . ($message ? '?msg=' . urlencode($message) . '&mt=' . $messageType : ''));
    exit;
}

// Flash messages
if (isset($_GET['msg'])) {
    $message = $_GET['msg'];
    $messageType = $_GET['mt'] ?? 'success';
}

// Load tasks
$tasks = $db->query("SELECT * FROM scheduled_tasks ORDER BY sort_order")->fetchAll();

// Edit mode
$editTask = null;
if (isset($_GET['edit'])) {
    $editStmt = $db->prepare("SELECT * FROM scheduled_tasks WHERE key = ?");
    $editStmt->execute([$_GET['edit']]);
    $editTask = $editStmt->fetch();
}
$createMode = isset($_GET['create']);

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
                        <a class="nav-link" href="<?= $base ?>/settings/ches-email.php">CHES Email</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/github.php">GitHub</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link active" href="<?= $base ?>/settings/scheduler.php">Scheduled Tasks</a>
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
                            <p class="text-body-secondary mb-0">Manage automated background tasks. One cron entry runs them all.</p>
                        </div>
                        <div class="d-flex align-items-center gap-3">
                            <code class="small">* * * * * php tools/run_scheduler.php</code>
                            <?php if (!$editTask && !$createMode) : ?>
                                <a href="<?= $base ?>/settings/scheduler.php?create" class="btn btn-primary">New Task</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <?php if ($message) : ?>
                    <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
                <?php endif; ?>

                <?php if ($createMode) : ?>
                <!-- Create Task Form -->
                <div class="card bg-body-tertiary-subtle mb-4">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h5 mb-0">New Task</h2>
                        <a href="<?= $base ?>/settings/scheduler.php" class="btn btn-sm btn-outline-secondary">Cancel</a>
                    </div>
                    <div class="card-body">
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="create">
                            <div class="row">
                                <div class="col-md-4 mb-3">
                                    <label for="key" class="form-label">Key <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="key" name="key" required pattern="[a-z0-9_]+" placeholder="my_task">
                                    <div class="form-text">Lowercase, underscores only. Used as the lock file name and log file name.</div>
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label for="label" class="form-label">Label <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="label" name="label" required placeholder="My Background Task">
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label for="platform" class="form-label">Platform</label>
                                    <select class="form-select" id="platform" name="platform">
                                        <option value="any">Any</option>
                                        <option value="linux">Linux</option>
                                        <option value="windows">Windows</option>
                                    </select>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="command" class="form-label">Command <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="command" name="command" required placeholder="tools/my_task.php --batch=10">
                                <div class="form-text">Relative path from project root. The scheduler prepends <code>php</code> and the project path.</div>
                            </div>
                            <div class="mb-3">
                                <label for="schedule" class="form-label">Schedule <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="schedule" name="schedule" required placeholder="0 */6 * * *" pattern="[0-9*/,\- ]+">
                                <div class="form-text">5-field cron expression: <code>minute hour day-of-month month day-of-week</code></div>
                            </div>
                            <button type="submit" class="btn btn-primary">Create Task</button>
                        </form>
                    </div>
                </div>

                <?php elseif ($editTask) : ?>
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
                                <div class="col-md-4 mb-3">
                                    <label class="form-label">Key</label>
                                    <input type="text" class="form-control" value="<?= htmlspecialchars($editTask['key']) ?>" disabled>
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label for="edit_label" class="form-label">Label <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="edit_label" name="label" required value="<?= htmlspecialchars($editTask['label']) ?>">
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label for="edit_platform" class="form-label">Platform</label>
                                    <select class="form-select" id="edit_platform" name="platform">
                                        <option value="any" <?= $editTask['platform'] === 'any' ? 'selected' : '' ?>>Any</option>
                                        <option value="linux" <?= $editTask['platform'] === 'linux' ? 'selected' : '' ?>>Linux</option>
                                        <option value="windows" <?= $editTask['platform'] === 'windows' ? 'selected' : '' ?>>Windows</option>
                                    </select>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="edit_command" class="form-label">Command <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="edit_command" name="command" required value="<?= htmlspecialchars($editTask['command']) ?>">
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
                        <hr>
                        <form method="post" class="text-end">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="key" value="<?= htmlspecialchars($editTask['key']) ?>">
                            <button type="submit" class="btn btn-outline-danger btn-sm">Delete Task</button>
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
                                        <tr class="<?= $task['enabled'] ? '' : 'table-secondary' ?>">
                                            <td>
                                                <strong><?= htmlspecialchars($task['label']) ?></strong>
                                                <br><code class="small text-body-secondary"><?= htmlspecialchars($task['command']) ?></code>
                                            </td>
                                            <td>
                                                <span class="small"><?= htmlspecialchars(describeSchedule($task['schedule'])) ?></span>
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
