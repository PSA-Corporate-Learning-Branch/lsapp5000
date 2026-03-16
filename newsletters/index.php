<?php

/**
 * Newsletters Dashboard
 * Lists all configured newsletters with statistics and management actions.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

requireAuth();

$base = APP_BASE_PATH;
$nlDb = getNewsletterDb();

$message = '';
$messageType = '';

// Handle POST actions (superadmin only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isSuperUser()) {
    requireCSRFToken();

    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'toggle_active') {
            $id = (int)$_POST['newsletter_id'];
            $nlDb->prepare("UPDATE newsletters SET is_active = NOT is_active, updated_at = datetime('now') WHERE id = ?")->execute([$id]);
            $message = 'Newsletter status updated.';
            $messageType = 'success';
        } elseif ($action === 'delete') {
            $id = (int)$_POST['newsletter_id'];
            $confirmed = ($_POST['confirm_delete'] ?? '') === 'yes';

            $count = $nlDb->prepare("SELECT COUNT(*) FROM subscriptions WHERE newsletter_id = ?")->execute([$id]) ? $nlDb->query("SELECT COUNT(*) FROM subscriptions WHERE newsletter_id = $id")->fetchColumn() : 0;
            $checkStmt = $nlDb->prepare("SELECT COUNT(*) FROM subscriptions WHERE newsletter_id = ?");
            $checkStmt->execute([$id]);
            $count = (int)$checkStmt->fetchColumn();

            if ($count > 0 && !$confirmed) {
                throw new Exception("Newsletter has $count subscribers. Confirm deletion to proceed.");
            }

            $nlDb->beginTransaction();
            try {
                $nlDb->prepare("DELETE FROM email_queue WHERE campaign_id IN (SELECT id FROM email_campaigns WHERE newsletter_id = ?)")->execute([$id]);
                $nlDb->prepare("DELETE FROM email_campaigns WHERE newsletter_id = ?")->execute([$id]);
                $nlDb->prepare("DELETE FROM subscription_history WHERE newsletter_id = ?")->execute([$id]);
                $nlDb->prepare("DELETE FROM subscriptions WHERE newsletter_id = ?")->execute([$id]);
                $nlDb->prepare("DELETE FROM last_sync WHERE newsletter_id = ?")->execute([$id]);
                $nlDb->prepare("DELETE FROM newsletters WHERE id = ?")->execute([$id]);
                $nlDb->commit();
                $message = $count > 0 ? "Newsletter and $count subscribers deleted." : 'Newsletter deleted.';
                $messageType = 'success';
            } catch (Exception $e) {
                $nlDb->rollBack();
                throw $e;
            }
        }
    } catch (Exception $e) {
        $message = $e->getMessage();
        $messageType = 'danger';
    }
}

// Get all newsletters with stats
$newsletters = $nlDb->query("
    SELECT
        n.*,
        COUNT(DISTINCT CASE WHEN s.status = 'active' THEN s.email END) as active_count,
        COUNT(DISTINCT CASE WHEN s.status = 'unsubscribed' THEN s.email END) as unsubscribed_count,
        COUNT(DISTINCT s.email) as total_count,
        MAX(ls.created_at) as last_sync
    FROM newsletters n
    LEFT JOIN subscriptions s ON n.id = s.newsletter_id
    LEFT JOIN last_sync ls ON n.id = ls.newsletter_id
    GROUP BY n.id
    ORDER BY n.created_at DESC
")->fetchAll();

$page_title = 'Newsletter Manager';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/">Dashboard</a></li>
            <li class="breadcrumb-item active">Newsletters</li>
        </ol>
    </nav>

    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="mb-1">Newsletters</h1>
            <p class="text-body-secondary mb-0">Manage newsletter configurations and subscriptions</p>
        </div>
        <?php if (isSuperUser()) : ?>
        <a href="<?= $base ?>/newsletters/newsletter_edit.php" class="btn btn-primary">
            <i class="bi bi-plus-lg"></i> Add Newsletter
        </a>
        <?php endif; ?>
    </div>

    <?php if ($message) : ?>
        <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible" role="alert">
            <?= htmlspecialchars($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if (empty($newsletters)) : ?>
        <div class="card bg-body-tertiary-subtle">
            <div class="card-body text-center py-5">
                <p class="h5 text-body-secondary mb-3">No newsletters configured yet.</p>
                <?php if (isSuperUser()) : ?>
                    <a href="<?= $base ?>/newsletters/newsletter_edit.php" class="btn btn-primary">Add your first newsletter</a>
                <?php endif; ?>
            </div>
        </div>
    <?php else : ?>
        <div class="row g-4">
            <?php foreach ($newsletters as $nl) : ?>
            <div class="col-md-6">
                <div class="card h-100 <?= $nl['is_active'] ? 'border-start border-success border-3' : 'border-start border-danger border-3' ?>">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <h2 class="h5 mb-0">
                                <a href="<?= $base ?>/newsletters/newsletter_dashboard.php?newsletter_id=<?= $nl['id'] ?>" class="text-decoration-none">
                                    <?= htmlspecialchars($nl['name']) ?>
                                </a>
                                <?php if (!$nl['is_active']) : ?>
                                    <span class="badge bg-danger ms-1">Inactive</span>
                                <?php endif; ?>
                            </h2>
                            <div class="dropdown">
                                <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button"
                                        data-bs-toggle="dropdown" aria-expanded="false"
                                        aria-label="Actions for <?= htmlspecialchars($nl['name']) ?>">
                                    Actions
                                </button>
                                <ul class="dropdown-menu">
                                    <li><a class="dropdown-item" href="<?= $base ?>/newsletters/newsletter_dashboard.php?newsletter_id=<?= $nl['id'] ?>"><i class="bi bi-bar-chart"></i> Dashboard</a></li>
                                    <li><a class="dropdown-item" href="<?= $base ?>/newsletters/send_newsletter.php?newsletter_id=<?= $nl['id'] ?>"><i class="bi bi-envelope"></i> Send Newsletter</a></li>
                                    <?php if (!empty($nl['form_id'])) : ?>
                                    <li><a class="dropdown-item" href="<?= $base ?>/newsletters/sync_subscriptions.php?newsletter_id=<?= $nl['id'] ?>"><i class="bi bi-arrow-repeat"></i> Sync Subscriptions</a></li>
                                    <li><a class="dropdown-item" href="https://submit.digital.gov.bc.ca/app/form/submit?f=<?= htmlspecialchars($nl['form_id']) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Subscription Form</a></li>
                                    <?php endif; ?>
                                    <?php if (isSuperUser()) : ?>
                                    <li><hr class="dropdown-divider"></li>
                                    <li><a class="dropdown-item" href="<?= $base ?>/newsletters/newsletter_edit.php?id=<?= $nl['id'] ?>"><i class="bi bi-pencil"></i> Edit</a></li>
                                    <li>
                                        <form method="post">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="toggle_active">
                                            <input type="hidden" name="newsletter_id" value="<?= $nl['id'] ?>">
                                            <button type="submit" class="dropdown-item">
                                                <?= $nl['is_active'] ? '<i class="bi bi-pause-circle"></i> Deactivate' : '<i class="bi bi-play-circle"></i> Activate' ?>
                                            </button>
                                        </form>
                                    </li>
                                    <li>
                                        <form method="post">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="newsletter_id" value="<?= $nl['id'] ?>">
                                            <?php if ($nl['total_count'] > 0) : ?>
                                                <input type="hidden" name="confirm_delete" value="yes">
                                            <?php endif; ?>
                                            <button type="submit" class="dropdown-item text-danger"><i class="bi bi-trash"></i> Delete</button>
                                        </form>
                                    </li>
                                    <?php endif; ?>
                                </ul>
                            </div>
                        </div>

                        <?php if ($nl['description']) : ?>
                            <p class="text-body-secondary small mb-3"><?= htmlspecialchars($nl['description']) ?></p>
                        <?php endif; ?>

                        <div class="d-flex gap-3 mb-3">
                            <div>
                                <span class="h4 mb-0"><?= $nl['active_count'] ?></span>
                                <span class="text-body-secondary small">subscribers</span>
                            </div>
                            <?php if ($nl['unsubscribed_count'] > 0) : ?>
                            <div>
                                <span class="h4 mb-0 text-body-secondary"><?= $nl['unsubscribed_count'] ?></span>
                                <span class="text-body-secondary small">unsubscribed</span>
                            </div>
                            <?php endif; ?>
                        </div>

                        <div class="text-body-secondary small">
                            Created <?= date('M j, Y', strtotime($nl['created_at'])) ?>
                            &bull; Last sync: <?= $nl['last_sync'] ? date('M j, Y H:i', strtotime($nl['last_sync'])) : 'Never' ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
