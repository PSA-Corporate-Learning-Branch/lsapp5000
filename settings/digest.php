<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/app_settings.php';

requireAuth(true);

$message = '';
$messageType = '';
$base = APP_BASE_PATH;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $action = $_POST['action'] ?? '';

    if ($action === 'save_time') {
        $raw = trim((string)($_POST['digest_send_time'] ?? ''));
        if (!preg_match('/^\d{2}:\d{2}$/', $raw)) {
            $message = 'Send time must be in HH:MM format (24-hour).';
            $messageType = 'danger';
        } else {
            [$h, $m] = array_map('intval', explode(':', $raw));
            if ($h < 0 || $h > 23 || $m < 0 || $m > 59) {
                $message = 'Send time is out of range.';
                $messageType = 'danger';
            } else {
                setAppSetting('digest_send_time', sprintf('%02d:%02d', $h, $m));
                $message = 'Digest send time updated.';
                $messageType = 'success';
            }
        }
    } elseif ($action === 'run_now') {
        $projectRoot = dirname(__DIR__);
        $script = $projectRoot . '/tools/process_daily_notification_digests.php';
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' --force 2>&1';
        $output = shell_exec($cmd);
        $message = "Processor run. Output:\n" . trim((string)$output);
        $messageType = 'info';
    }

    if ($message) {
        $_SESSION['_digest_flash'] = ['message' => $message, 'type' => $messageType];
        header('Location: ' . $base . '/settings/digest.php');
        exit;
    }
}

if (!empty($_SESSION['_digest_flash'])) {
    $message = $_SESSION['_digest_flash']['message'];
    $messageType = $_SESSION['_digest_flash']['type'];
    unset($_SESSION['_digest_flash']);
}

$currentTime = getAppSetting('digest_send_time') ?: '16:30';
$pendingCount = (int)$db->query("
    SELECT COUNT(*) FROM notification_digest_items WHERE status = 'pending'
")->fetchColumn();
$optedInCount = (int)$db->query("
    SELECT COUNT(*) FROM people WHERE email_notification_mode = 'daily_digest' AND Status = 'Active'
")->fetchColumn();
$eligibleTemplates = (int)$db->query("
    SELECT COUNT(*) FROM email_templates WHERE allow_daily_digest = 1
")->fetchColumn();

$page_title = 'Digest Settings';
include __DIR__ . '/../includes/header.php';
?>
<div class="container-fluid">
    <div class="row">
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Settings</h2>
            <ul class="nav flex-column">
                <li class="nav-item"><a class="nav-link" href="<?= $base ?>/settings/demographic-api.php">Demographic API</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= $base ?>/settings/ches-email.php">CHES Email</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= $base ?>/settings/github.php">GitHub</a></li>
                <li class="nav-item"><a class="nav-link active" href="<?= $base ?>/settings/digest.php">Daily Digest</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= $base ?>/settings/scheduler.php">Scheduled Tasks</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= $base ?>/settings/backup-status.php">Backup Status</a></li>
            </ul>
            <hr>
            <a href="<?= $base ?>/settings/" class="btn btn-sm btn-outline-secondary w-100">
                <i class="bi bi-arrow-left"></i> All Settings
            </a>
        </div>

        <div class="col-md-9 p-4">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2">Daily Notification Digest</h1>
                <p class="text-body-secondary mb-0">Configure when the end-of-day digest is built and sent.</p>
            </div>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible" role="alert">
                    <pre class="mb-0" style="white-space: pre-wrap;"><?= htmlspecialchars($message) ?></pre>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="card h-100">
                        <div class="card-body">
                            <div class="small text-body-secondary">Opted-in recipients</div>
                            <div class="h3 mb-0"><?= $optedInCount ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card h-100">
                        <div class="card-body">
                            <div class="small text-body-secondary">Digest-eligible templates</div>
                            <div class="h3 mb-0"><?= $eligibleTemplates ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card h-100">
                        <div class="card-body">
                            <div class="small text-body-secondary">Pending items (all dates)</div>
                            <div class="h3 mb-0"><?= $pendingCount ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><h2 class="h5 mb-0">Send Time</h2></div>
                <div class="card-body">
                    <p class="text-body-secondary">
                        The scheduler runs every minute, but the processor only builds and queues
                        digests when the clock matches this time. 24-hour format, local Pacific.
                    </p>
                    <form method="post" class="row g-2 align-items-end">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="save_time">
                        <div class="col-auto">
                            <label for="digest_send_time" class="form-label">Send at</label>
                            <input type="time" class="form-control" id="digest_send_time" name="digest_send_time"
                                   value="<?= htmlspecialchars($currentTime) ?>" required>
                        </div>
                        <div class="col-auto">
                            <button type="submit" class="btn btn-primary">Save Time</button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><h2 class="h5 mb-0">Run Now (for testing)</h2></div>
                <div class="card-body">
                    <p class="text-body-secondary mb-3">
                        Bypass the send-time gate and run the processor right now. It will bundle all
                        currently-pending items for today into a digest email per opted-in person and
                        queue them for CHES delivery.
                    </p>
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="run_now">
                        <button type="submit" class="btn btn-outline-primary">
                            <i class="bi bi-play-fill"></i> Run Digest Processor Now
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
