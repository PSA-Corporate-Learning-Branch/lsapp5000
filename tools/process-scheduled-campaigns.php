<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Scheduled Campaign Processor
 *
 * Checks for newsletter campaigns with a scheduled_for datetime that has passed,
 * queues the emails, and kicks off processing. For recurring campaigns, creates
 * the next occurrence automatically.
 *
 * Run via cron every 5-15 minutes:
 *   php tools/process-scheduled-campaigns.php >> storage/sync/logs/scheduled-campaigns.log 2>&1
 *
 * Options:
 *   --dry-run    Preview what would be processed without sending
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/newsletter_db.php';
require_once __DIR__ . '/../newsletters/includes/reconfirmation.php';

$dryRun = in_array('--dry-run', $argv ?? []);

echo "Scheduled Campaign Processor — " . date('Y-m-d H:i:s') . "\n";
if ($dryRun) {
    echo "DRY RUN — no emails will be queued\n";
}
echo str_repeat('-', 60) . "\n\n";

$nlDb = getNewsletterDb();
$now = date('Y-m-d H:i:s');

// Find due scheduled campaigns
$stmt = $nlDb->prepare("
    SELECT c.*, n.name as newsletter_name, n.tracking_url, n.type as newsletter_type, n.form_id as newsletter_form_id
    FROM email_campaigns c
    JOIN newsletters n ON c.newsletter_id = n.id
    WHERE c.processing_status = 'scheduled' AND c.scheduled_for IS NOT NULL AND c.scheduled_for <= ?
    ORDER BY c.scheduled_for ASC
");
$stmt->execute([$now]);
$dueCampaigns = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($dueCampaigns)) {
    echo "No scheduled campaigns are due.\n";
    exit(0);
}

echo "Found " . count($dueCampaigns) . " campaign(s) due.\n\n";

foreach ($dueCampaigns as $campaign) {
    echo "Processing: \"{$campaign['subject']}\" (id={$campaign['id']}, newsletter={$campaign['newsletter_name']})\n";
    echo "  Scheduled for: {$campaign['scheduled_for']}\n";

    // Get active subscribers for this newsletter
    $subStmt = $nlDb->prepare("SELECT email FROM subscriptions WHERE status = 'active' AND newsletter_id = ? ORDER BY email");
    $subStmt->execute([$campaign['newsletter_id']]);
    $subscribers = $subStmt->fetchAll(PDO::FETCH_COLUMN);

    if (empty($subscribers)) {
        echo "  SKIP: No active subscribers.\n";
        $nlDb->prepare("UPDATE email_campaigns SET processing_status = 'completed', error_message = 'No active subscribers', completed_at = ? WHERE id = ?")->execute([$now, $campaign['id']]);
        continue;
    }

    echo "  Subscribers: " . count($subscribers) . "\n";

    // Re-run saved query if attached (fresh data at send time)
    $attachmentFilename = $campaign['attachment_filename'];
    $attachmentBase64 = null;

    if ($campaign['query_id']) {
        echo "  Running attached query (id={$campaign['query_id']})...\n";
        try {
            require_once __DIR__ . '/../queries/includes/query_helpers.php';
            $aq = $db->prepare("SELECT * FROM saved_queries WHERE id = ?");
            $aq->execute([$campaign['query_id']]);
            $aq = $aq->fetch(PDO::FETCH_ASSOC);

            if ($aq) {
                $paramValues = json_decode($campaign['query_params_json'] ?? '{}', true) ?: [];
                $roDb = getReadOnlyDb();
                $baseName = preg_replace('/[^a-zA-Z0-9_-]/', '_', $aq['name']) . '_' . date('Y-m-d');
                $format = $campaign['attachment_format'] ?? 'csv';

                if ($format === 'xlsx') {
                    require_once __DIR__ . '/../includes/XlsxWriter.php';
                    $qStmt = executeQuery($roDb, $aq['sql_text'], $paramValues);
                    $rows = $qStmt->fetchAll(PDO::FETCH_ASSOC);
                    $xlsx = new XlsxWriter();
                    $sheet = $xlsx->addSheet('Results');
                    $sheet->enableAutoFilter();
                    if (!empty($rows)) {
                        $headers = array_keys($rows[0]);
                        $sheet->forceIdentifierColumns($headers);
                        $sheet->setHeaders($headers);
                        foreach ($rows as $row) {
                            $sheet->addRow(array_values($row));
                        }
                    }
                    $tmp = tempnam(sys_get_temp_dir(), 'xlsx_');
                    $xlsx->saveTo($tmp);
                    $data = file_get_contents($tmp);
                    @unlink($tmp);
                    $attachmentBase64 = base64_encode($data);
                    $attachmentFilename = $baseName . '.xlsx';
                } else {
                    $qStmt = executeQuery($roDb, $aq['sql_text'], $paramValues);
                    $csv = generateCSVString($qStmt);
                    $attachmentBase64 = base64_encode($csv);
                    $attachmentFilename = $baseName . '.csv';
                }
                echo "  Attachment: $attachmentFilename (" . strlen(base64_decode($attachmentBase64)) . " bytes)\n";
            }
        } catch (Exception $e) {
            echo "  WARNING: Query failed: " . $e->getMessage() . "\n";
            // Continue without attachment
            $attachmentFilename = null;
            $attachmentBase64 = null;
        }
    }

    if ($dryRun) {
        echo "  DRY RUN: Would queue " . count($subscribers) . " emails\n\n";
        continue;
    }

    // Queue individual emails
    $nlDb->beginTransaction();
    try {
        $nlDb->prepare("UPDATE email_campaigns SET processing_status = 'pending', sent_at = ?, sent_to_count = ? WHERE id = ?")->execute([$now, count($subscribers), $campaign['id']]);

        $qStmt = $nlDb->prepare("
            INSERT INTO email_queue (campaign_id, recipient_email, subject, html_body, text_body, from_email, status, created_at, attachment_filename, attachment_base64)
            VALUES (?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?)
        ");

        $trackingUrl = $campaign['tracking_url'] ?? '';
        $nlType = $campaign['newsletter_type'] ?? 'newsletter';
        $nlFormId = $campaign['newsletter_form_id'] ?? null;
        $nlName = $campaign['newsletter_name'] ?? '';
        $noticeSubject = '[Notice] You have been unsubscribed from ' . $nlName;

        foreach ($subscribers as $email) {
            // Reconfirmation check
            $reconfirm = processReconfirmationStage($nlDb, $email, $campaign['newsletter_id'], $nlType);

            if ($reconfirm['action'] === 'unsubscribe') {
                $finalHtml = renderUnsubscribeNoticeHtml($nlName, $nlFormId);
                $finalText = renderUnsubscribeNoticeText($nlName, $nlFormId);
                $qStmt->execute([
                    $campaign['id'], $email, $noticeSubject, $finalHtml,
                    $finalText, $campaign['from_email'], $now,
                    null, null,
                ]);
                echo "  RECONFIRM: Unsubscribed $email (no confirmation after warnings)\n";
                continue;
            }

            $bodyForRecipient = $campaign['html_body'];
            $textBodyForRecipient = $campaign['text_body'];

            // Inject reconfirmation banner if needed
            if ($reconfirm['action'] === 'banner_soft' || $reconfirm['action'] === 'banner_warning') {
                $bannerHtml = renderReconfirmationBanner($reconfirm['stage'], $reconfirm['token']);
                $bannerText = renderReconfirmationBannerText($reconfirm['stage'], $reconfirm['token']);
                $bodyForRecipient = injectReconfirmationBanner($bodyForRecipient, $bannerHtml);
                $textBodyForRecipient = $bannerText . "\n\n" . $textBodyForRecipient;
            }

            if ($trackingUrl) {
                $hash = md5($email . $campaign['newsletter_id'] . $campaign['id']);
                $pixel = '<img src="' . htmlspecialchars($trackingUrl) . '?id=' . $hash . '&amp;e=' . urlencode($email) . '&amp;n=' . $campaign['newsletter_id'] . '&amp;c=' . $campaign['id'] . '" width="1" height="1" alt="">';
                $bodyForRecipient = str_replace('</body>', $pixel . '</body>', $bodyForRecipient);
                if (!str_contains($bodyForRecipient, $pixel)) {
                    $bodyForRecipient .= $pixel;
                }
            }

            $qStmt->execute([
                $campaign['id'], $email, $campaign['subject'], $bodyForRecipient,
                $textBodyForRecipient, $campaign['from_email'], $now,
                $attachmentFilename, $attachmentBase64,
            ]);
        }

        $nlDb->commit();
        echo "  QUEUED: " . count($subscribers) . " emails\n";

        // If recurring, create the next campaign
        if ($campaign['schedule_frequency']) {
            $nextDate = computeNextScheduledDate(
                $campaign['schedule_frequency'],
                $campaign['schedule_day'],
                $campaign['schedule_time'] ?: '08:00'
            );

            $nextStmt = $nlDb->prepare("
                INSERT INTO email_campaigns (newsletter_id, subject, html_body, text_body, from_email, processing_status, status, created_at, query_id, query_params_json, attachment_filename, attachment_format, scheduled_for, schedule_frequency, schedule_day, schedule_time)
                VALUES (?, ?, ?, ?, ?, 'scheduled', 'queued', ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $nextStmt->execute([
                $campaign['newsletter_id'], $campaign['subject'],
                $campaign['html_body'], $campaign['text_body'], $campaign['from_email'],
                $now,
                $campaign['query_id'], $campaign['query_params_json'],
                $campaign['attachment_filename'],
                $campaign['attachment_format'],
                $nextDate,
                $campaign['schedule_frequency'], $campaign['schedule_day'], $campaign['schedule_time'],
            ]);

            echo "  RECURRING: Next send scheduled for $nextDate\n";
        }
    } catch (Exception $e) {
        $nlDb->rollBack();
        echo "  FAILED: " . $e->getMessage() . "\n";
        $nlDb->prepare("UPDATE email_campaigns SET processing_status = 'failed', error_message = ? WHERE id = ?")->execute([$e->getMessage(), $campaign['id']]);
    }

    echo "\n";
}

echo "Done. Run newsletters/process_email_queue.php to send queued emails.\n";

/**
 * Compute the next scheduled date based on frequency.
 */
function computeNextScheduledDate(string $frequency, ?int $day, string $time): string
{
    $days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    $now = new DateTimeImmutable();

    switch ($frequency) {
        case 'weekly':
            $dayName = $days[$day ?? 1] ?? 'Monday';
            $next = new DateTimeImmutable("next $dayName $time");
            return $next->format('Y-m-d H:i:s');

        case 'biweekly':
            $dayName = $days[$day ?? 1] ?? 'Monday';
            $next = new DateTimeImmutable("next $dayName $time");
            $next = $next->modify('+1 week');
            return $next->format('Y-m-d H:i:s');

        case 'monthly':
            $dom = max(1, min(28, $day ?? 1));
            $next = new DateTimeImmutable($now->format('Y-m-') . str_pad((string)$dom, 2, '0', STR_PAD_LEFT) . ' ' . $time);
            if ($next <= $now) {
                $next = $next->modify('+1 month');
            }
            return $next->format('Y-m-d H:i:s');

        default:
            return (new DateTimeImmutable('+1 week ' . $time))->format('Y-m-d H:i:s');
    }
}
