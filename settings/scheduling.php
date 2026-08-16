<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/scheduling_gate.php';

// Super-admin only
requireAuth(true);

$base = APP_BASE_PATH;
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $enabled = isset($_POST['scheduling_enabled']) && $_POST['scheduling_enabled'] === '1';
        schedulingSetEnabled($enabled);
        $message = $enabled
            ? 'Class scheduling is now live for everyone.'
            : 'Class scheduling is hidden. Super users can still preview it.';
        $messageType = 'success';
    }

    if ($message) {
        redirectWithFlash($base . '/settings/scheduling.php', $message, $messageType);
    }
}

$flash = getFlash();
if ($flash) {
    $message = $flash['message'];
    $messageType = $flash['type'];
}

$enabled = schedulingIsEnabled();

$page_title = 'Class Scheduling Settings';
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
                        <a class="nav-link active" href="<?= $base ?>/settings/scheduling.php">Class Scheduling</a>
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
                    <h1 class="mb-2">Class Scheduling</h1>
                    <p class="text-body-secondary mb-0">
                        Turn the tentative class scheduling sub-app on or off for the whole app. While it is
                        off, the <code><?= $base ?>/scheduling/</code> tools, the navbar link, and the
                        course-page Scheduling tab stay hidden from everyone except super users, who can
                        preview the feature before launch.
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
                        <?php if ($enabled) : ?>
                            <span class="badge text-bg-success">Live for everyone</span>
                        <?php else : ?>
                            <span class="badge text-bg-secondary">Hidden (super preview only)</span>
                        <?php endif; ?>
                    </div>
                    <div class="card-body">
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="save">

                            <div class="form-check form-switch mb-4">
                                <input class="form-check-input" type="checkbox" role="switch"
                                       id="schedulingEnabled" name="scheduling_enabled" value="1"
                                       <?= $enabled ? 'checked' : '' ?>>
                                <label class="form-check-label" for="schedulingEnabled">
                                    Enable class scheduling
                                </label>
                                <div class="form-text">
                                    When on, admins get the Scheduling dashboard and course tab, and
                                    facilitators get their <code>My Schedule</code> page. When off, all of
                                    that is hidden and direct links return a "Scheduling Unavailable" page —
                                    except for super users, who keep full access to preview it.
                                </div>
                            </div>

                            <button type="submit" class="btn btn-primary">Save Setting</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
