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

// Filters
$typeFilter = $_GET['type'] ?? '';
$search = $_GET['search'] ?? '';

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

// Apply filters
$filtered = $all;
if ($typeFilter) {
    $filtered = array_filter($filtered, fn($n) => ($n['type'] ?? 'newsletter') === $typeFilter);
}
if ($search) {
    $searchLower = strtolower($search);
    $filtered = array_filter($filtered, fn($n) => str_contains(strtolower($n['name'] ?? ''), $searchLower) || str_contains(strtolower($n['description'] ?? ''), $searchLower));
}

$newsletterCount = count(array_filter($all, fn($n) => ($n['type'] ?? 'newsletter') === 'newsletter'));
$oneOffCount = count(array_filter($all, fn($n) => ($n['type'] ?? 'newsletter') === 'one-off'));

$page_title = 'Emailer';
include __DIR__ . '/../includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar Filters -->
            <div class="col-md-3 bg-body-tertiary-subtle border-end p-4" style="min-height: 100vh;">
                <h2 class="h5 mb-4">Filters</h2>

                <form method="get">
                    <div class="mb-4">
                        <label for="search" class="form-label">Search</label>
                        <input type="text" class="form-control" id="search" name="search"
                               value="<?= htmlspecialchars($search) ?>"
                               placeholder="Name or description...">
                    </div>

                    <div class="mb-4">
                        <label class="form-label">Type</label>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="type" id="type_all" value=""
                                   <?= $typeFilter === '' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="type_all">All (<?= count($all) ?>)</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="type" id="type_newsletter" value="newsletter"
                                   <?= $typeFilter === 'newsletter' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="type_newsletter">Newsletters (<?= $newsletterCount ?>)</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="type" id="type_oneoff" value="one-off"
                                   <?= $typeFilter === 'one-off' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="type_oneoff">One-off Emails (<?= $oneOffCount ?>)</label>
                        </div>
                    </div>

                    <div class="d-grid gap-2">
                        <button type="submit" class="btn btn-primary">Apply Filters</button>
                        <a href="<?= $base ?>/newsletters/" class="btn btn-outline-secondary">Clear All</a>
                    </div>
                </form>

                <?php if (isSuperUser()) : ?>
                <hr>
                <h2 class="h6 mb-3">Create New</h2>
                <div class="d-grid gap-2">
                    <a href="<?= $base ?>/newsletters/newsletter_edit.php?type=newsletter" class="btn btn-outline-primary">
                        <i class="bi bi-newspaper"></i> Newsletter
                    </a>
                    <a href="<?= $base ?>/newsletters/newsletter_edit.php?type=one-off" class="btn btn-outline-primary">
                        <i class="bi bi-send"></i> One-off Email
                    </a>
                </div>
                <?php endif; ?>
            </div>

            <!-- Main Content -->
            <div class="col-md-9 p-4">
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h1 class="mb-2">Emailer</h1>
                            <p class="text-body-secondary mb-0">Newsletters and one-off email campaigns</p>
                        </div>
                        <div class="text-body-emphasis">
                            <strong><?= count($filtered) ?></strong> shown
                        </div>
                    </div>
                </div>

                <?php if ($message) : ?>
                    <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible" role="alert">
                        <?= htmlspecialchars($message) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <?php if (empty($filtered)) : ?>
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-body text-center py-5">
                            <p class="h5 text-body-secondary mb-3">No items found</p>
                            <p class="text-body-secondary mb-0">Try adjusting your filters or create a new newsletter or one-off email.</p>
                        </div>
                    </div>
                <?php else : ?>
                    <div class="card bg-body-tertiary-subtle" style="overflow: visible;">
                        <div class="card-body p-0" style="overflow: visible;">
                            <div class="table-responsive" style="overflow: visible;">
                                <table class="table table-hover mb-0">
                                    <thead>
                                        <tr>
                                            <th scope="col">Name</th>
                                            <th scope="col">Type</th>
                                            <th scope="col">Recipients</th>
                                            <th scope="col">Campaigns</th>
                                            <th scope="col">Created</th>
                                            <th scope="col">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($filtered as $nl) :
                                            $isOneOff = ($nl['type'] ?? 'newsletter') === 'one-off';
                                            $dashUrl = $base . '/newsletters/newsletter_dashboard.php?newsletter_id=' . $nl['id'];
                                            ?>
                                        <tr>
                                            <td>
                                                <a href="<?= htmlspecialchars($dashUrl) ?>" class="text-decoration-none">
                                                    <strong><?= htmlspecialchars($nl['name']) ?></strong>
                                                </a>
                                                <?php if (!$nl['is_active']) : ?>
                                                    <span class="badge bg-danger ms-1">Inactive</span>
                                                <?php endif; ?>
                                                <?php if ($nl['description']) : ?>
                                                    <br><small class="text-body-secondary"><?= htmlspecialchars($nl['description']) ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($isOneOff) : ?>
                                                    <span class="badge bg-info-subtle text-info-emphasis">One-off</span>
                                                <?php else : ?>
                                                    <span class="badge bg-primary-subtle text-primary-emphasis">Newsletter</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <strong><?= $nl['active_count'] ?></strong>
                                                <?php if ($nl['unsubscribed_count'] > 0) : ?>
                                                    <small class="text-body-secondary">(<?= $nl['unsubscribed_count'] ?> unsub)</small>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($nl['campaign_count'] > 0) : ?>
                                                    <?= $nl['campaign_count'] ?>
                                                <?php else : ?>
                                                    <span class="text-body-secondary">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= date('M j, Y', strtotime($nl['created_at'])) ?></td>
                                            <td>
                                                <div class="dropdown">
                                                    <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button"
                                                            data-bs-toggle="dropdown" aria-expanded="false">Actions</button>
                                                    <ul class="dropdown-menu">
                                                        <li><a class="dropdown-item" href="<?= htmlspecialchars($dashUrl) ?>"><i class="bi bi-bar-chart"></i> Dashboard</a></li>
                                                        <li><a class="dropdown-item" href="<?= $base ?>/newsletters/send_newsletter.php?newsletter_id=<?= $nl['id'] ?>"><i class="bi bi-envelope"></i> <?= $isOneOff ? 'Compose & Send' : 'Send' ?></a></li>
                                                        <li><a class="dropdown-item" href="<?= $base ?>/newsletters/import_csv.php?newsletter_id=<?= $nl['id'] ?>"><i class="bi bi-upload"></i> Import CSV</a></li>
                                                        <?php if (!$isOneOff && !empty($nl['form_id'])) : ?>
                                                        <li><a class="dropdown-item" href="<?= $base ?>/newsletters/sync_subscriptions.php?newsletter_id=<?= $nl['id'] ?>"><i class="bi bi-arrow-repeat"></i> Sync</a></li>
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
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
