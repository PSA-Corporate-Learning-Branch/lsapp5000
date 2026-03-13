<?php

/**
 * Email Service — template rendering, recipient resolution, sending, and logging.
 *
 * All public functions are designed to never throw; failures are logged and returned
 * in result arrays so that email is always a side-effect, never a blocker.
 */

require_once __DIR__ . '/ches_client.php';
require_once __DIR__ . '/db_connection.php';

/**
 * Replace {{placeholder}} tokens in a string with context values.
 */
function renderTemplate(string $template, array $context): string
{
    return preg_replace_callback('/\{\{(\w+)\}\}/', function ($m) use ($context) {
        return $context[$m[1]] ?? '';
    }, $template);
}

/**
 * Resolve recipient email addresses for a template row.
 *
 * @param array $template           The email_templates row
 * @param array $context            Placeholder context (must include submitter_email for type=submitter)
 * @param array $dynamicRecipients  Externally-provided email list (for type=dynamic)
 * @return array List of email addresses
 */
function resolveRecipients(array $template, array $context, array $dynamicRecipients = []): array
{
    global $db;

    switch ($template['recipient_type']) {
        case 'function':
            if (empty($template['recipient_function_id'])) {
                return [];
            }
            $stmt = $db->prepare("
                SELECT p.Email
                FROM functions_people fp
                JOIN people p ON p.IDIR = fp.person_id
                WHERE fp.function_id = ?
                  AND p.Email IS NOT NULL
                  AND p.Email != ''
            ");
            $stmt->execute([$template['recipient_function_id']]);
            return array_column($stmt->fetchAll(), 'Email');

        case 'submitter':
            $email = $context['submitter_email'] ?? '';
            return $email ? [$email] : [];

        case 'dynamic':
            return $dynamicRecipients;

        default:
            return [];
    }
}

/**
 * Trigger all active email templates for a given event.
 *
 * @param string $eventTrigger      e.g. 'partner.requested'
 * @param array  $context           Placeholder values
 * @param array  $dynamicRecipients Emails for templates with recipient_type=dynamic
 * @return array Results per template: slug, status, error
 */
function triggerEmailEvent(string $eventTrigger, array $context, array $dynamicRecipients = []): array
{
    global $db;
    $results = [];

    try {
        $stmt = $db->prepare("SELECT * FROM email_templates WHERE event_trigger = ? AND is_active = 1");
        $stmt->execute([$eventTrigger]);
        $templates = $stmt->fetchAll();
    } catch (\Exception $e) {
        error_log("Email service: failed to query templates for '$eventTrigger': " . $e->getMessage());
        return [];
    }

    $ches = getCHESClient();

    foreach ($templates as $tpl) {
        $slug = $tpl['slug'];
        $recipients = resolveRecipients($tpl, $context, $dynamicRecipients);

        if (empty($recipients)) {
            logEmailSend($tpl, $recipients, $context, 'skipped', '', 'No recipients resolved');
            $results[] = ['slug' => $slug, 'status' => 'skipped', 'error' => 'No recipients'];
            continue;
        }

        $subject  = renderTemplate($tpl['subject'], $context);
        $bodyHtml = $tpl['body_html'] ? renderTemplate($tpl['body_html'], $context) : '';
        $bodyText = $tpl['body_text'] ? renderTemplate($tpl['body_text'], $context) : strip_tags($bodyHtml);
        $from     = $tpl['from_email'] ?: 'LearningHUB.Notification@gov.bc.ca';

        if (!$ches) {
            logEmailSend($tpl, $recipients, $context, 'skipped', '', 'CHES not configured');
            $results[] = ['slug' => $slug, 'status' => 'skipped', 'error' => 'CHES not configured'];
            continue;
        }

        // Redirect: swap recipients with test addresses, note originals in subject
        $sendTo = $recipients;
        $redirectList = getEmailRedirectList();
        if ($redirectList) {
            $subject = '[TEST → ' . implode(', ', $recipients) . '] ' . $subject;
            $sendTo = $redirectList;
        }

        try {
            $response = $ches->sendEmail($sendTo, $subject, $bodyText, $bodyHtml, $from);
            $txId = $response['txId'] ?? '';
            logEmailSend($tpl, $recipients, $context, 'sent', $txId);
            $results[] = ['slug' => $slug, 'status' => 'sent', 'txId' => $txId];
        } catch (\Exception $e) {
            error_log("Email service: send failed for '$slug': " . $e->getMessage());
            logEmailSend($tpl, $recipients, $context, 'failed', '', $e->getMessage());
            $results[] = ['slug' => $slug, 'status' => 'failed', 'error' => $e->getMessage()];
        }
    }

    return $results;
}

/**
 * Insert a row into the email_log table.
 */
function logEmailSend(
    array $template,
    array $recipients,
    array $context,
    string $status,
    string $chesTxId = '',
    string $errorMessage = ''
): void {
    global $db;

    try {
        $subject  = renderTemplate($template['subject'], $context);
        $bodyHtml = $template['body_html'] ? renderTemplate($template['body_html'], $context) : '';
        $bodyText = $template['body_text'] ? renderTemplate($template['body_text'], $context) : strip_tags($bodyHtml);
        $preview  = mb_substr(strip_tags($bodyHtml ?: $bodyText), 0, 500);

        $sentBy = '';
        if (function_exists('getCurrentUser')) {
            $user = getCurrentUser();
            $sentBy = $user['IDIR'] ?? '';
        }

        $stmt = $db->prepare("
            INSERT INTO email_log
                (template_id, template_slug, event_trigger, recipients, subject, body_preview,
                 status, ches_tx_id, error_message, context_json, sent_by, sent_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, datetime('now'))
        ");
        $stmt->execute([
            $template['id'],
            $template['slug'],
            $template['event_trigger'],
            implode(', ', $recipients),
            $subject,
            $preview,
            $status,
            $chesTxId,
            $errorMessage,
            json_encode($context),
            $sentBy,
        ]);
    } catch (\Exception $e) {
        error_log("Email service: logging failed: " . $e->getMessage());
    }
}

/**
 * Get the email redirect list for testing.
 *
 * When set, all outbound emails are sent to these addresses instead of the
 * real recipients. The original recipients are noted in the subject line
 * and preserved in the email_log.
 *
 * Checked in order:
 *   1. Database app_settings table (set via Admin > Email Templates UI)
 *   2. config.local.php constant CHES_REDIRECT_EMAILS
 *   3. Environment variable CHES_REDIRECT_EMAILS
 *
 * @return array Empty array if not configured (send normally)
 */
function getEmailRedirectList(): array
{
    global $db;

    // Check database setting first (set via admin UI)
    $raw = '';
    try {
        $stmt = $db->prepare("SELECT value FROM app_settings WHERE key = ?");
        $stmt->execute(['email_redirect']);
        $raw = $stmt->fetchColumn() ?: '';
    } catch (\Exception $e) {
        // Table may not exist yet — fall through
    }

    // Fall back to config constant or env var
    if (!$raw) {
        $raw = defined('CHES_REDIRECT_EMAILS')
            ? CHES_REDIRECT_EMAILS
            : ($_ENV['CHES_REDIRECT_EMAILS'] ?? getenv('CHES_REDIRECT_EMAILS') ?: '');
    }

    if (!$raw) {
        return [];
    }

    $emails = array_map('trim', explode(',', $raw));
    return array_filter($emails, fn($e) => $e !== '');
}
