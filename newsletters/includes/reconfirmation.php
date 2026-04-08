<?php

/**
 * Newsletter Subscriber Re-Confirmation
 *
 * Implements a rolling 6-month re-confirmation cycle for newsletter subscribers.
 * After 6 months without confirming, subscribers get progressively stronger
 * prompts across their next emails, then are automatically unsubscribed.
 *
 * State machine (reconfirm_stage on subscriptions):
 *   0 = confirmed / not yet due
 *   1 = soft ask sent ("Please confirm")
 *   2 = warning sent ("Last chance")
 *   → unsubscribed (status = 'unsubscribed')
 */

require_once __DIR__ . '/../../includes/config.php';

/**
 * Check a subscriber's reconfirmation state and advance if needed.
 *
 * Called at queue time for each recipient. Returns the action to take:
 * - 'none': send normally (subscriber confirmed or not yet due)
 * - 'banner_soft': inject stage 1 confirmation banner
 * - 'banner_warning': inject stage 2 warning banner
 * - 'unsubscribe': subscriber has been unsubscribed; queue final notice instead
 *
 * @return array{action: string, stage: int, token: ?string}
 */
function processReconfirmationStage(PDO $nlDb, string $email, int $newsletterId, string $newsletterType): array
{
    if ($newsletterType !== 'newsletter') {
        return ['stage' => 0, 'token' => null, 'action' => 'none'];
    }

    $stmt = $nlDb->prepare("
        SELECT id, confirmed_at, created_at, reconfirm_stage, reconfirm_token, reconfirm_token_created_at
        FROM subscriptions
        WHERE email = ? AND newsletter_id = ? AND status = 'active'
    ");
    $stmt->execute([$email, $newsletterId]);
    $sub = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$sub) {
        return ['stage' => 0, 'token' => null, 'action' => 'none'];
    }

    $confirmedAt = $sub['confirmed_at'] ?? $sub['created_at'] ?? null;
    $currentStage = (int) $sub['reconfirm_stage'];
    $now = date('Y-m-d H:i:s');

    // Stage 0: check if 6 months have passed since last confirmation
    if ($currentStage === 0) {
        $sixMonthsAgo = date('Y-m-d H:i:s', strtotime('-6 months'));
        if ($confirmedAt && $confirmedAt > $sixMonthsAgo) {
            return ['stage' => 0, 'token' => null, 'action' => 'none'];
        }

        $token = bin2hex(random_bytes(32));
        $nlDb->prepare(
            "UPDATE subscriptions
             SET reconfirm_stage = 1, reconfirm_token = ?,
                 reconfirm_token_created_at = ?
             WHERE id = ?"
        )->execute([$token, $now, $sub['id']]);

        $nlDb->prepare(
            "INSERT INTO subscription_history
             (email, newsletter_id, action, timestamp, submission_id, raw_data)
             VALUES (?, ?, 'reconfirm_stage_1', ?, 'system', ?)"
        )->execute([$email, $newsletterId, $now, json_encode(['stage' => 1])]);

        return ['stage' => 1, 'token' => $token, 'action' => 'banner_soft'];
    }

    // Stage 1 or 2: check 24-hour rapid-send guard before advancing
    if ($currentStage === 1 || $currentStage === 2) {
        $guardStmt = $nlDb->prepare("
            SELECT timestamp FROM subscription_history
            WHERE email = ? AND newsletter_id = ? AND action LIKE 'reconfirm_stage_%'
            ORDER BY timestamp DESC LIMIT 1
        ");
        $guardStmt->execute([$email, $newsletterId]);
        $lastChange = $guardStmt->fetchColumn();

        if ($lastChange && strtotime($lastChange) > strtotime('-24 hours')) {
            // Too soon — keep current stage banner without advancing
            return [
                'stage' => $currentStage,
                'token' => $sub['reconfirm_token'],
                'action' => $currentStage === 1 ? 'banner_soft' : 'banner_warning',
            ];
        }
    }

    // Stage 1 → 2: advance to warning
    if ($currentStage === 1) {
        $token = $sub['reconfirm_token']; // reuse existing token
        $nlDb->prepare("UPDATE subscriptions SET reconfirm_stage = 2 WHERE id = ?")
            ->execute([$sub['id']]);

        $nlDb->prepare(
            "INSERT INTO subscription_history
             (email, newsletter_id, action, timestamp, submission_id, raw_data)
             VALUES (?, ?, 'reconfirm_stage_2', ?, 'system', ?)"
        )->execute([$email, $newsletterId, $now, json_encode(['stage' => 2])]);

        return ['stage' => 2, 'token' => $token, 'action' => 'banner_warning'];
    }

    // Stage 2 → unsubscribe
    if ($currentStage === 2) {
        $nlDb->prepare(
            "UPDATE subscriptions
             SET status = 'unsubscribed', reconfirm_stage = 0,
                 reconfirm_token = NULL,
                 reconfirm_token_created_at = NULL, updated_at = ?
             WHERE id = ?"
        )->execute([$now, $sub['id']]);

        $reason = json_encode([
            'reason' => 'reconfirmation_expired',
            'stage' => 3,
        ]);
        $nlDb->prepare(
            "INSERT INTO subscription_history
             (email, newsletter_id, action, timestamp, submission_id, raw_data)
             VALUES (?, ?, 'unsubscribe', ?, 'reconfirm-expired', ?)"
        )->execute([$email, $newsletterId, $now, $reason]);

        return ['stage' => 3, 'token' => null, 'action' => 'unsubscribe'];
    }

    return ['stage' => 0, 'token' => null, 'action' => 'none'];
}

/**
 * Generate the reconfirmation banner HTML for injection into the email body.
 *
 * @param int $stage 1 = soft ask, 2 = warning
 * @param string $token The confirmation token
 */
function renderReconfirmationBanner(int $stage, string $token): string
{
    $baseUrl = appAbsoluteBaseUrl();
    $confirmUrl = $baseUrl . 'newsletters/confirm.php?token='
        . urlencode($token);
    $urlEsc = htmlspecialchars($confirmUrl);

    $tableOpen = '<table role="presentation" width="100%"'
        . ' cellspacing="0" cellpadding="0" border="0"'
        . ' style="margin-bottom:20px;"><tr><td style="';
    $tableClose = '</td></tr></table>';

    $font = "font-family:'Segoe UI',Helvetica,Arial,sans-serif;"
        . ' font-size:14px;';

    if ($stage === 2) {
        $style = 'background-color:#fff3cd; border:1px solid #ffc107;'
            . " border-radius:4px; padding:16px 20px; $font"
            . ' color:#856404;';
        $link = '<a href="' . $urlEsc . '"'
            . ' style="color:#856404; font-weight:bold;">'
            . 'confirm your subscription</a>';
        return $tableOpen . $style . '">'
            . '<strong>Action required:</strong>'
            . " We haven't heard from you. Please "
            . $link . ' to keep receiving this newsletter. '
            . '<strong>If you don\'t confirm, you will be'
            . ' removed from the mailing list.</strong>'
            . $tableClose;
    }

    $style = 'background-color:#d4edda; border:1px solid #c3e6cb;'
        . " border-radius:4px; padding:16px 20px; $font"
        . ' color:#155724;';
    $link = '<a href="' . $urlEsc . '"'
        . ' style="color:#155724; font-weight:bold;">'
        . 'click here to confirm your subscription</a>';
    return $tableOpen . $style . '">'
        . '<strong>Still reading?</strong> Please '
        . $link
        . " so we know you'd like to keep receiving"
        . ' this newsletter.'
        . $tableClose;
}

/**
 * Generate the plain-text reconfirmation notice for prepending to text_body.
 *
 * @param int $stage 1 = soft ask, 2 = warning
 * @param string $token The confirmation token
 */
function renderReconfirmationBannerText(
    int $stage,
    string $token
): string {
    $confirmUrl = appAbsoluteBaseUrl()
        . 'newsletters/confirm.php?token=' . urlencode($token);

    if ($stage === 2) {
        return "=== ACTION REQUIRED ===\n"
            . "We haven't heard from you. "
            . "Click the link below to confirm"
            . " your subscription.\n"
            . "If you don't confirm, you will be"
            . " removed from the mailing list.\n"
            . "$confirmUrl\n"
            . "========================";
    }

    return "=== PLEASE CONFIRM YOUR SUBSCRIPTION ===\n"
        . "Click the link below to confirm you'd like"
        . " to keep receiving this newsletter:\n"
        . "$confirmUrl\n"
        . "==========================================";
}

/**
 * Inject a reconfirmation banner into the email HTML body.
 *
 * Inserts after the <td class="email-body"> opening tag if found,
 * otherwise prepends before <body> content.
 */
function injectReconfirmationBanner(string $html, string $bannerHtml): string
{
    $pattern = '/(<td[^>]*class="email-body"[^>]*>)/i';
    if (preg_match($pattern, $html)) {
        return preg_replace($pattern, '$1' . $bannerHtml, $html, 1);
    }

    // Fallback: inject after <body> tag
    if (stripos($html, '<body') !== false) {
        return preg_replace('/(<body[^>]*>)/i', '$1' . $bannerHtml, $html, 1);
    }

    // Last resort: prepend
    return $bannerHtml . $html;
}

/**
 * Generate the final unsubscribe notice HTML (sent as a separate email).
 */
function renderUnsubscribeNoticeHtml(
    string $newsletterName,
    ?string $formId
): string {
    $nameEsc = htmlspecialchars($newsletterName);

    $resubscribeBlock = '';
    if ($formId) {
        $formUrl = 'https://submit.digital.gov.bc.ca'
            . '/app/form/submit?f=' . urlencode($formId);
        $resubscribeBlock = '<p>Changed your mind? You can '
            . '<a href="' . htmlspecialchars($formUrl) . '"'
            . ' style="color:#1a5a96; font-weight:bold;">'
            . 're-subscribe here</a>.</p>';
    }

    $css = '<style>'
        . 'body{margin:0;padding:0;'
        . "font-family:'Segoe UI',Helvetica,Arial,sans-serif;"
        . 'font-size:14px;color:#333;background-color:#f4f5f7;}'
        . '.container{max-width:600px;margin:40px auto;'
        . 'background:#fff;border-radius:4px;overflow:hidden;}'
        . '.header{background-color:#003366;color:#fff;'
        . 'padding:20px 30px;}'
        . '.body{padding:30px;}'
        . '.footer{padding:20px 30px;font-size:12px;'
        . 'color:#666;border-top:1px solid #eee;}'
        . '</style>';

    return '<!DOCTYPE html>'
        . '<html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport"'
        . ' content="width=device-width, initial-scale=1.0">'
        . '<title>Subscription Notice</title>'
        . $css . '</head>'
        . '<body><center>'
        . '<table role="presentation" class="container"'
        . ' width="100%" cellspacing="0" cellpadding="0"'
        . ' border="0">'
        . '<tr><td class="header">'
        . '<h2 style="margin:0;font-size:18px;">'
        . $nameEsc . '</h2></td></tr>'
        . '<tr><td class="body">'
        . '<p>You have been <strong>unsubscribed</strong>'
        . ' from <strong>' . $nameEsc . '</strong>'
        . ' because we did not receive a subscription'
        . ' confirmation after multiple requests.</p>'
        . '<p>This is just a housekeeping measure to keep'
        . ' our mailing list current. No action is needed'
        . ' on your part if you no longer wish to receive'
        . ' these emails.</p>'
        . $resubscribeBlock
        . '</td></tr>'
        . '<tr><td class="footer">'
        . 'BC Public Service Agency'
        . ' &mdash; Corporate Learning Branch'
        . '</td></tr>'
        . '</table></center></body></html>';
}

/**
 * Generate the final unsubscribe notice plain text.
 */
function renderUnsubscribeNoticeText(
    string $newsletterName,
    ?string $formId
): string {
    $text = "You have been unsubscribed from $newsletterName"
        . " because we did not receive a subscription"
        . " confirmation after multiple requests.\n\n"
        . "This is just a housekeeping measure to keep"
        . " our mailing list current. No action is needed"
        . " on your part if you no longer wish to receive"
        . " these emails.\n";

    if ($formId) {
        $formUrl = 'https://submit.digital.gov.bc.ca'
            . '/app/form/submit?f=' . urlencode($formId);
        $text .= "\nChanged your mind?"
            . " Re-subscribe here: $formUrl\n";
    }

    return $text;
}
