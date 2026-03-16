<?php

/**
 * Emailer Dashboard
 * Lists newsletters (recurring) and one-off emails with management actions.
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
            $message = 'Status updated.';
            $messageType = 'success';
        } elseif ($action === 'delete') {
            $id = (int)$_POST['newsletter_id'];
            $confirmed = ($_POST['confirm_delete'] ?? '') === 'yes';

            $checkStmt = $nlDb->prepare("SELECT COUNT(*) FROM subscriptions WHERE newsletter_id = ?");
            $checkStmt->execute([$id]);
            $count = (int)$checkStmt->fetchColumn();

            if ($count > 0 && !$confirmed) {
                throw new Exception("Has $count subscribers. Confirm deletion to proceed.");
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
                $message = 'Deleted.';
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

// Get all with stats
$all = $nlDb->query("
    SELECT
        n.*,
        COUNT(DISTINCT CASE WHEN s.status = 'active' THEN s.email END) as active_count,
        COUNT(DISTINCT CASE WHEN s.status = 'unsubscribed' THEN s.email END) as unsubscribed_count,
        COUNT(DISTINCT s.email) as total_count,
        MAX(ls.created_at) as last_sync,
        (SELECT COUNT(*) FROM email_campaigns WHERE newsletter_id = n.id) as campaign_count
    FROM newsletters n
    LEFT JOIN subscriptions s ON n.id = s.newsletter_id
    LEFT JOIN last_sync ls ON n.id = ls.newsletter_id
    GROUP BY n.id
    ORDER BY n.created_at DESC
")->fetchAll();

$newsletters = array_filter($all, fn($n) => ($n['type'] ?? 'newsletter') === 'newsletter');
$oneOffs = array_filter($all, fn($n) => ($n['type'] ?? 'newsletter') === 'one-off');

$page_title = 'Emailer';
include __DIR__ . '/../includes/header.php';

// Shared card renderer
function renderCard(array $nl, string $base, bool $isOneOff = false): void
{
    $dashUrl = $base . '/newsletters/newsletter_dashboard.php?newsletter_id=' . $nl['id'];
    ?>
    <div class="col-md-6 mb-3">
        <div class="card h-100 <?= $nl['is_active'] ? 'border-start border-success border-3' : 'border-start border-danger border-3' ?>">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start mb-2">
                    <h3 class="h5 mb-0">
                        <a href="<?= htmlspecialchars($dashUrl) ?>" class="text-decoration-none">
                            <?= htmlspecialchars($nl['name']) ?>
                        </a>
                        <?php if (!$nl['is_active']) : ?>
                            <span class="badge bg-danger ms-1">Inactive</span>
                        <?php endif; ?>
                    </h3>
                    <div class="dropdown">
                        <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button"
                                data-bs-toggle="dropdown" aria-expanded="false">Actions</button>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="<?= htmlspecialchars($dashUrl) ?>"><i class="bi bi-bar-chart"></i> Dashboard</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/newsletters/send_newsletter.php?newsletter_id=<?= $nl['id'] ?>"><i class="bi bi-envelope"></i> <?= $isOneOff ? 'Compose & Send' : 'Send Newsletter' ?></a></li>
                            <?php if (!$isOneOff && !empty($nl['form_id'])) : ?>
                            <li><a class="dropdown-item" href="<?= $base ?>/newsletters/sync_subscriptions.php?newsletter_id=<?= $nl['id'] ?>"><i class="bi bi-arrow-repeat"></i> Sync Subscriptions</a></li>
                            <?php endif; ?>
                            <li><a class="dropdown-item" href="<?= $base ?>/newsletters/import_csv.php?newsletter_id=<?= $nl['id'] ?>"><i class="bi bi-upload"></i> Import CSV</a></li>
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
                    <p class="text-body-secondary small mb-2"><?= htmlspecialchars($nl['description']) ?></p>
                <?php endif; ?>

                <div class="d-flex gap-3 mb-2">
                    <div>
                        <span class="h4 mb-0"><?= $nl['active_count'] ?></span>
                        <span class="text-body-secondary small">recipients</span>
                    </div>
                    <?php if (!$isOneOff && $nl['campaign_count'] > 0) : ?>
                    <div>
                        <span class="h4 mb-0"><?= $nl['campaign_count'] ?></span>
                        <span class="text-body-secondary small">campaigns</span>
                    </div>
                    <?php endif; ?>
                    <?php if ($isOneOff && $nl['campaign_count'] > 0) : ?>
                    <div>
                        <span class="badge bg-success-subtle text-success-emphasis">Sent</span>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="text-body-secondary small">
                    Created <?= date('M j, Y', strtotime($nl['created_at'])) ?>
                    <?php if (!$isOneOff && $nl['last_sync']) : ?>
                        &bull; Last sync: <?= date('M j H:i', strtotime($nl['last_sync'])) ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
}
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/">Dashboard</a></li>
            <li class="breadcrumb-item active">Emailer</li>
        </ol>
    </nav>

    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="mb-1">Emailer</h1>
            <p class="text-body-secondary mb-0">Newsletters and one-off email campaigns</p>
        </div>
        <?php if (isSuperUser()) : ?>
        <div class="dropdown">
            <button class="btn btn-primary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                <i class="bi bi-plus-lg"></i> New
            </button>
            <ul class="dropdown-menu">
                <li>
                    <a class="dropdown-item" href="<?= $base ?>/newsletters/newsletter_edit.php?type=newsletter">
                        <i class="bi bi-newspaper"></i> Newsletter
                        <br><small class="text-body-secondary">Recurring emails with subscriber sync</small>
                    </a>
                </li>
                <li><hr class="dropdown-divider"></li>
                <li>
                    <a class="dropdown-item" href="<?= $base ?>/newsletters/newsletter_edit.php?type=one-off">
                        <i class="bi bi-send"></i> One-off Email
                        <br><small class="text-body-secondary">Single send to an imported list</small>
                    </a>
                </li>
            </ul>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($message) : ?>
        <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible" role="alert">
            <?= htmlspecialchars($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if (empty($all)) : ?>
        <div class="card bg-body-tertiary-subtle">
            <div class="card-body text-center py-5">
                <p class="h5 text-body-secondary mb-3">No newsletters or emails configured yet.</p>
                <?php if (isSuperUser()) : ?>
                    <p class="text-body-secondary">Get started by creating a newsletter or one-off email above.</p>
                <?php endif; ?>
            </div>
        </div>
    <?php else : ?>

        <!-- Newsletters -->
        <?php if (!empty($newsletters)) : ?>
        <h2 class="h5 mb-3"><i class="bi bi-newspaper"></i> Newsletters</h2>
        <div class="row mb-4">
            <?php foreach ($newsletters as $nl) : ?>
                <?php renderCard($nl, $base, false); ?>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- One-off Emails -->
        <?php if (!empty($oneOffs)) : ?>
        <h2 class="h5 mb-3"><i class="bi bi-send"></i> One-off Emails</h2>
        <div class="row mb-4">
            <?php foreach ($oneOffs as $nl) : ?>
                <?php renderCard($nl, $base, true); ?>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
