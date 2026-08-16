<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/page_feedback_service.php';

requireAuth(true);

$base = APP_BASE_PATH;
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $accepting = isset($_POST['accepting_new']) && $_POST['accepting_new'] === '1';
        $closeAtRaw = trim($_POST['close_at'] ?? '');
        $closedMessage = (string)($_POST['closed_message'] ?? '');

        $closeAtIso = null;
        if ($closeAtRaw !== '') {
            // <input type="datetime-local"> sends "YYYY-MM-DDTHH:MM" in the user's local time.
            // Persist exactly that — pageFeedbackProcessAutoClose() interprets it the same way.
            try {
                $dt = new DateTimeImmutable($closeAtRaw);
                $closeAtIso = $dt->format('Y-m-d H:i:s');
            } catch (Exception $e) {
                $message = 'Invalid close-at date/time.';
                $messageType = 'danger';
            }
        }

        if ($messageType !== 'danger') {
            pageFeedbackSetAcceptingNew($accepting);
            pageFeedbackSetCloseAt($closeAtIso);
            pageFeedbackSetClosedMessage(sanitizeText($closedMessage));
            $message = 'Feedback settings saved.';
            $messageType = 'success';
        }
    } elseif ($action === 'clear_close_at') {
        pageFeedbackSetCloseAt(null);
        $message = 'Scheduled close cleared.';
        $messageType = 'info';
    }

    if ($message) {
        redirectWithFlash($base . '/settings/page-feedback.php', $message, $messageType);
    }
}

$flash = getFlash();
if ($flash) {
    $message = $flash['message'];
    $messageType = $flash['type'];
}

$accepting = pageFeedbackIsAcceptingNew();
$closeAt = pageFeedbackCloseAt();
$closedMessage = pageFeedbackClosedMessage();
$closeAtFormValue = '';
if ($closeAt !== null) {
    try {
        $closeAtFormValue = (new DateTimeImmutable($closeAt))->format('Y-m-d\TH:i');
    } catch (Exception $e) {
        $closeAtFormValue = '';
    }
}

$page_title = 'Page Feedback Settings';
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
                        <a class="nav-link active" href="<?= $base ?>/settings/page-feedback.php">Page Feedback</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/scheduling.php">Class Scheduling</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/scheduler.php">Scheduled Tasks</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/settings/analytics.php">Analytics</a>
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
                    <h1 class="mb-2">Page Feedback</h1>
                    <p class="text-body-secondary mb-0">
                        Pause new feedback while you triage. Existing threads stay open for comments,
                        moderation, and the dashboard at <code><?= $base ?>/feedback/</code>.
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
                        <h2 class="h5 mb-0">Status</h2>
                        <?php if ($accepting) : ?>
                            <span class="badge text-bg-success">Accepting new feedback</span>
                        <?php else : ?>
                            <span class="badge text-bg-secondary">New feedback paused</span>
                        <?php endif; ?>
                    </div>
                    <div class="card-body">
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="save">

                            <div class="form-check form-switch mb-4">
                                <input class="form-check-input" type="checkbox" role="switch"
                                       id="acceptingNew" name="accepting_new" value="1"
                                       <?= $accepting ? 'checked' : '' ?>>
                                <label class="form-check-label" for="acceptingNew">
                                    Accept new feedback
                                </label>
                                <div class="form-text">
                                    When off, the floating Feedback button is shown disabled.
                                    Existing threads remain fully functional including comments and attachments.
                                </div>
                            </div>

                            <div class="mb-4">
                                <label for="closeAt" class="form-label">Auto-close on (optional)</label>
                                <input type="datetime-local" class="form-control" id="closeAt"
                                       name="close_at" value="<?= htmlspecialchars($closeAtFormValue) ?>">
                                <div class="form-text">
                                    If set, the scheduler will turn off "Accept new feedback" once this time passes,
                                    then clear the field. Leave blank for no schedule.
                                </div>
                            </div>

                            <div class="mb-4">
                                <label for="closedMessage" class="form-label">Closed-state message</label>
                                <textarea class="form-control" id="closedMessage" name="closed_message" rows="3"
                                          maxlength="500"><?= htmlspecialchars($closedMessage) ?></textarea>
                                <div class="form-text">
                                    Shown as the disabled button's tooltip and returned by the API when creation is blocked.
                                </div>
                            </div>

                            <button type="submit" class="btn btn-primary">Save Settings</button>
                        </form>

                        <?php if ($closeAt !== null) : ?>
                            <form method="post" class="mt-3">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="clear_close_at">
                                <button type="submit" class="btn btn-sm btn-outline-secondary">Clear scheduled close</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
