<?php

/**
 * Subscription Sync Trigger
 * Fetches form submissions from CHEFs API and updates subscriber list.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/newsletter_db.php';
require_once __DIR__ . '/../includes/app_settings.php';

requireAuth(1);

$base = APP_BASE_PATH;
$nlDb = getNewsletterDb();

$newsletterId = (int)($_GET['newsletter_id'] ?? 0);
if (!$newsletterId) {
    header('Location: ' . $base . '/newsletters/');
    exit;
}

$stmt = $nlDb->prepare("SELECT * FROM newsletters WHERE id = ?");
$stmt->execute([$newsletterId]);
$newsletter = $stmt->fetch();

if (!$newsletter || !$newsletter['form_id'] || !$newsletter['api_username']) {
    header('Location: ' . $base . '/newsletters/newsletter_dashboard.php?newsletter_id=' . $newsletterId);
    exit;
}

$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    try {
        // Rate limit: 1 sync per minute
        $lastSyncStmt = $nlDb->prepare("SELECT created_at FROM last_sync WHERE newsletter_id = ? ORDER BY created_at DESC LIMIT 1");
        $lastSyncStmt->execute([$newsletterId]);
        $lastSync = $lastSyncStmt->fetch();

        if ($lastSync && (time() - strtotime($lastSync['created_at'])) < 60) {
            throw new Exception('Please wait at least 1 minute between syncs.');
        }

        // Decrypt password
        $apiPassword = $newsletter['api_password'];
        if (isEncryptionConfigured() && $apiPassword) {
            $decrypted = decryptValue($apiPassword);
            if ($decrypted) {
                $apiPassword = $decrypted;
            }
        }

        // Fetch submissions from CHEFs
        $apiUrl = $newsletter['api_url'] . '/' . $newsletter['form_id'] . '/export?format=json&type=submissions';

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => [
                'Authorization: Basic ' . base64_encode($newsletter['api_username'] . ':' . $apiPassword),
                'Accept: application/json',
            ],
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (curl_errno($ch)) {
            throw new Exception('API request failed: ' . curl_error($ch));
        }
        curl_close($ch);

        if ($httpCode !== 200) {
            throw new Exception("API returned HTTP $httpCode");
        }

        $submissions = json_decode($response, true);
        if (!is_array($submissions)) {
            throw new Exception('Invalid API response');
        }

        $now = date('Y-m-d H:i:s');
        $processed = 0;
        $subscribed = 0;
        $unsubscribed = 0;

        foreach ($submissions as $sub) {
            $email = strtolower(trim($sub['email'] ?? $sub['emailAddress'] ?? ''));
            $action = strtolower(trim($sub['action'] ?? $sub['subscriptionAction'] ?? 'subscribe'));

            if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            $processed++;

            if ($action === 'unsubscribe') {
                $check = $nlDb->prepare("SELECT status FROM subscriptions WHERE email = ? AND newsletter_id = ?");
                $check->execute([$email, $newsletterId]);
                $existing = $check->fetch();

                if ($existing && $existing['status'] === 'active') {
                    $nlDb->prepare("UPDATE subscriptions SET status = 'unsubscribed', updated_at = ? WHERE email = ? AND newsletter_id = ?")
                        ->execute([$now, $email, $newsletterId]);
                    $unsubscribed++;
                }
            } else {
                $check = $nlDb->prepare("SELECT status FROM subscriptions WHERE email = ? AND newsletter_id = ?");
                $check->execute([$email, $newsletterId]);
                $existing = $check->fetch();

                if (!$existing) {
                    $nlDb->prepare("INSERT INTO subscriptions (email, status, source, newsletter_id, confirmed_at, created_at, updated_at) VALUES (?, 'active', 'form', ?, ?, ?, ?)")
                        ->execute([$email, $newsletterId, $now, $now, $now]);
                    $subscribed++;
                } elseif ($existing['status'] === 'unsubscribed') {
                    $nlDb->prepare("UPDATE subscriptions SET status = 'active', confirmed_at = ?, reconfirm_stage = 0, reconfirm_token = NULL, reconfirm_token_created_at = NULL, updated_at = ? WHERE email = ? AND newsletter_id = ?")
                        ->execute([$now, $now, $email, $newsletterId]);
                    $subscribed++;
                }
            }

            // Log to history
            $nlDb->prepare("INSERT INTO subscription_history (email, newsletter_id, action, timestamp, submission_id, raw_data) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$email, $newsletterId, $action === 'unsubscribe' ? 'unsubscribe' : 'subscribe', $now, $sub['confirmationId'] ?? 'api-sync', json_encode(['source' => 'chefs-sync'])]);
        }

        // Record sync
        $nlDb->prepare("INSERT INTO last_sync (newsletter_id, last_sync_timestamp, sync_type, records_processed, created_at) VALUES (?, ?, 'submissions', ?, ?)")
            ->execute([$newsletterId, $now, $processed, $now]);

        $message = "Sync complete. Processed $processed submissions: $subscribed new/reactivated, $unsubscribed unsubscribed.";
        $messageType = 'success';
    } catch (Exception $e) {
        $message = $e->getMessage();
        $messageType = 'danger';
    }
}

$page_title = 'Sync Subscriptions';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/newsletters/">Newsletters</a></li>
            <li class="breadcrumb-item"><a href="<?= $base ?>/newsletters/newsletter_dashboard.php?newsletter_id=<?= htmlspecialchars((string)(int)$newsletterId) ?>"><?= htmlspecialchars($newsletter['name']) ?></a></li>
            <li class="breadcrumb-item active">Sync Subscriptions</li>
        </ol>
    </nav>

    <h1 class="h4 mb-4">Sync Subscriptions — <?= htmlspecialchars($newsletter['name']) ?></h1>

    <?php if ($message) : ?>
        <div class="alert alert-<?= htmlspecialchars($messageType) ?>" role="alert">
            <?= htmlspecialchars($message) ?>
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-body">
            <p>Fetch the latest form submissions from CHEFs and update the subscriber list.</p>
            <p class="text-body-secondary small">Form ID: <code><?= htmlspecialchars($newsletter['form_id']) ?></code></p>

            <form method="post">
                <?= csrfField() ?>
                <button type="submit" class="btn btn-primary"><i class="bi bi-arrow-repeat"></i> Sync Now</button>
                <a href="<?= $base ?>/newsletters/newsletter_dashboard.php?newsletter_id=<?= htmlspecialchars((string)(int)$newsletterId) ?>" class="btn btn-outline-secondary">Back to Dashboard</a>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
