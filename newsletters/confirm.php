<?php

/**
 * Newsletter Subscription Confirmation
 *
 * Public endpoint — no authentication required.
 * Validates a token from a confirmation email link and confirms the subscription.
 */

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/newsletter_db.php';

$token = trim($_GET['token'] ?? '');

if (empty($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
    http_response_code(400);
    renderConfirmPage('Invalid Link', 'This confirmation link is not valid.', 'danger');
    exit;
}

$nlDb = getNewsletterDb();
$now = date('Y-m-d H:i:s');

$stmt = $nlDb->prepare("
    SELECT s.id, s.email, s.newsletter_id, s.reconfirm_stage, s.reconfirm_token_created_at,
           n.name as newsletter_name
    FROM subscriptions s
    JOIN newsletters n ON s.newsletter_id = n.id
    WHERE s.reconfirm_token = ?
      AND s.status = 'active'
");
$stmt->execute([$token]);
$sub = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$sub) {
    http_response_code(404);
    renderConfirmPage(
        'Link Expired',
        'This confirmation link has expired or is no longer'
            . ' valid. You may have already confirmed.',
        'warning'
    );
    exit;
}

// Token expiry (90 days)
$tokenAge = $sub['reconfirm_token_created_at']
    ? strtotime($sub['reconfirm_token_created_at'])
    : null;
if ($tokenAge && $tokenAge < strtotime('-90 days')) {
    http_response_code(410);
    renderConfirmPage(
        'Link Expired',
        'This confirmation link has expired. You will'
            . ' receive a new confirmation prompt with'
            . ' the next newsletter.',
        'warning'
    );
    exit;
}

// Confirm the subscription
$nlDb->prepare("
    UPDATE subscriptions
    SET confirmed_at = ?, reconfirm_stage = 0,
        reconfirm_token = NULL,
        reconfirm_token_created_at = NULL, updated_at = ?
    WHERE id = ?
")->execute([$now, $now, $sub['id']]);

$nlDb->prepare("
    INSERT INTO subscription_history (email, newsletter_id, action, timestamp, submission_id, raw_data)
    VALUES (?, ?, 'reconfirm', ?, 'token-click', ?)
")->execute([
    $sub['email'], $sub['newsletter_id'], $now,
    json_encode(['stage_was' => $sub['reconfirm_stage']]),
]);

renderConfirmPage(
    'Subscription Confirmed',
    'Thank you! Your subscription to <strong>'
        . htmlspecialchars($sub['newsletter_name'])
        . '</strong> has been confirmed.'
        . ' You\'ll continue to receive emails as usual.',
    'success'
);

/**
 * Render a self-contained HTML confirmation page (no app auth/header/footer).
 */
function renderConfirmPage(string $title, string $message, string $type): void
{
    $typeColors = [
        'success' => [
            'bg' => '#d4edda', 'border' => '#c3e6cb',
            'text' => '#155724',
        ],
        'warning' => [
            'bg' => '#fff3cd', 'border' => '#ffc107',
            'text' => '#856404',
        ],
        'danger' => [
            'bg' => '#f8d7da', 'border' => '#f5c6cb',
            'text' => '#721c24',
        ],
    ];
    $c = $typeColors[$type] ?? $typeColors['warning'];
    $titleEsc = htmlspecialchars($title);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $titleEsc ?> — Corporate Learning</title>
    <style>
        body {
            margin: 0; padding: 0; font-size: 16px;
            font-family: 'Segoe UI', Helvetica, Arial, sans-serif;
            color: #333; background-color: #f4f5f7;
        }
        .container {
            max-width: 600px; margin: 60px auto;
            background: #fff; border-radius: 4px;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        }
        .header {
            background-color: #003366;
            color: #fff; padding: 20px 30px;
        }
        .header h1 {
            margin: 0; font-size: 20px; font-weight: 600;
        }
        .body { padding: 30px; }
        .alert {
            padding: 16px 20px; border-radius: 4px;
            margin-bottom: 20px;
            border: 1px solid <?= $c['border'] ?>;
            background-color: <?= $c['bg'] ?>;
            color: <?= $c['text'] ?>;
        }
        .footer {
            padding: 20px 30px; font-size: 12px;
            color: #666; border-top: 1px solid #eee;
        }
    </style>
</head>
<body>
    <div class="container">
        <header class="header">
            <h1>Corporate Learning</h1>
        </header>
        <main class="body">
            <h2><?= $titleEsc ?></h2>
            <div class="alert"><?= $message ?></div>
        </main>
        <footer class="footer">
            BC Public Service Agency &mdash; Corporate Learning Branch
        </footer>
    </div>
</body>
</html>
    <?php
}
