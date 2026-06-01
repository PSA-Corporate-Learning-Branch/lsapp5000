<?php

/**
 * Newsletter Sending Interface
 * Compose, preview, and queue newsletters for delivery via CHES.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/newsletter_db.php';
require_once __DIR__ . '/includes/template_renderer.php';
require_once __DIR__ . '/includes/reconfirmation.php';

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

if (!$newsletter) {
    header('Location: ' . $base . '/newsletters/');
    exit;
}

$message = '';
$messageType = '';
$isPreview = false;
$previewData = null;
$attachQueryId = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    try {
        $action = $_POST['action'] ?? '';
        $subject = sanitizeText($_POST['subject'] ?? '');
        $markdownBody = trim($_POST['markdown_body'] ?? '');
        $fromEmail = trim($_POST['from_email'] ?? 'Corporate.Learning.NoReply@gov.bc.ca');

        if (empty($subject)) {
            throw new Exception('Subject is required.');
        }
        if (empty($markdownBody)) {
            throw new Exception('Message content is required.');
        }

        // Load template — prefer send-time selection, fall back to newsletter config, then default
        $emailTemplate = null;
        $sendTemplateId = (int)($_POST['template_id'] ?? 0);
        $templateId = $sendTemplateId ?: (int)($newsletter['template_id'] ?? 0);
        if ($templateId > 0) {
            $tplStmt = $nlDb->prepare("SELECT * FROM newsletter_templates WHERE id = ?");
            $tplStmt->execute([$templateId]);
            $emailTemplate = $tplStmt->fetch();
        }
        if (!$emailTemplate) {
            $emailTemplate = $nlDb->query("SELECT * FROM newsletter_templates WHERE is_default = 1 LIMIT 1")->fetch() ?: null;
        }

        // Render markdown to HTML via template
        $templateVars = [
            'newsletter_name' => $newsletter['name'] ?? '',
            'subject' => $subject,
            'feature_image' => $newsletter['feature_image_url'] ?? '',
        ];
        $htmlBody = renderNewsletterEmail($markdownBody, $emailTemplate, $templateVars);
        $textBody = markdownToPlainText($markdownBody);

        // Handle query attachment
        $attachQueryId = (int)($_POST['attach_query_id'] ?? 0);
        $attachFormat = $_POST['attach_format'] ?? 'csv';
        $attachmentFilename = null;
        $attachmentBase64 = null;
        $attachmentCsv = null;

        if ($attachQueryId > 0) {
            require_once __DIR__ . '/../queries/includes/query_helpers.php';
            $aq = $db->prepare("SELECT * FROM saved_queries WHERE id = ?");
            $aq->execute([$attachQueryId]);
            $aq = $aq->fetch();

            if ($aq) {
                $aqParamDefs = json_decode($aq['parameters_json'] ?? '[]', true) ?: [];
                $aqParamValues = [];
                foreach ($aqParamDefs as $apd) {
                    $aqParamValues[$apd['name']] = $_POST['aq_' . $apd['name']] ?? $apd['default'] ?? '';
                }

                $roDb = getReadOnlyDb();
                $baseName = preg_replace('/[^a-zA-Z0-9_-]/', '_', $aq['name']) . '_' . date('Y-m-d');

                if ($attachFormat === 'xlsx') {
                    require_once __DIR__ . '/../includes/XlsxWriter.php';
                    $aqStmt = executeQuery($roDb, $aq['sql_text'], $aqParamValues);
                    $rows = $aqStmt->fetchAll(PDO::FETCH_ASSOC);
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
                    $attachmentBase64 = base64_encode(file_get_contents($tmp));
                    @unlink($tmp);
                    $attachmentFilename = $baseName . '.xlsx';
                } else {
                    $aqStmt = executeQuery($roDb, $aq['sql_text'], $aqParamValues);
                    $attachmentCsv = generateCSVString($aqStmt);
                    $attachmentBase64 = base64_encode($attachmentCsv);
                    $attachmentFilename = $baseName . '.csv';
                }
            }
        }

        // Get active subscribers
        $subStmt = $nlDb->prepare("SELECT email FROM subscriptions WHERE status = 'active' AND newsletter_id = ? ORDER BY email");
        $subStmt->execute([$newsletterId]);
        $activeSubscribers = $subStmt->fetchAll(PDO::FETCH_COLUMN);

        if ($action === 'preview') {
            $isPreview = true;
            $previewData = [
                'subject' => $subject,
                'markdown_body' => $markdownBody,
                'html_body' => $htmlBody,
                'text_body' => $textBody,
                'from_email' => $fromEmail,
                'template_id' => $templateId,
                'recipient_count' => count($activeSubscribers),
                'recipients' => $activeSubscribers,
                'attachment_filename' => $attachmentFilename,
                'attachment_size' => $attachmentCsv ? strlen($attachmentCsv) : 0,
            ];
            $message = count($activeSubscribers) . ' active subscribers will receive this email.';
            if ($attachmentFilename) {
                $message .= ' Attachment: ' . $attachmentFilename;
            }
            $messageType = 'success';
        } elseif ($action === 'schedule') {
            if (empty($activeSubscribers)) {
                throw new Exception('No active subscribers found.');
            }

            $scheduledFor = trim($_POST['scheduled_for'] ?? '');
            $scheduleFrequency = trim($_POST['schedule_frequency'] ?? '') ?: null;
            $scheduleDay = isset($_POST['schedule_day']) && $_POST['schedule_day'] !== '' ? (int)$_POST['schedule_day'] : null;
            $scheduleTime = trim($_POST['schedule_time'] ?? '08:00');

            if (empty($scheduledFor)) {
                throw new Exception('Scheduled date/time is required.');
            }

            // Normalize datetime-local "T" separator to space for SQLite comparison
            $scheduledFor = date('Y-m-d H:i:s', strtotime($scheduledFor));

            $now = date('Y-m-d H:i:s');

            $campStmt = $nlDb->prepare("
                INSERT INTO email_campaigns (newsletter_id, subject, html_body, text_body, from_email, sent_to_count, processing_status, status, created_at, query_id, query_params_json, attachment_filename, attachment_csv, attachment_format, scheduled_for, schedule_frequency, schedule_day, schedule_time)
                VALUES (?, ?, ?, ?, ?, ?, 'scheduled', 'queued', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $campStmt->execute([
                $newsletterId, $subject, $htmlBody, $textBody, $fromEmail,
                count($activeSubscribers), $now,
                $attachQueryId ?: null,
                $attachQueryId ? json_encode($aqParamValues ?? []) : null,
                $attachmentFilename,
                $attachmentCsv,
                $attachQueryId ? $attachFormat : null,
                $scheduledFor,
                $scheduleFrequency,
                $scheduleDay,
                $scheduleTime,
            ]);

            $scheduleLabel = date('M j, Y g:ia', strtotime($scheduledFor));
            if ($scheduleFrequency) {
                $scheduleLabel .= ' (recurring ' . $scheduleFrequency . ')';
            }
            $message = 'Campaign scheduled for ' . $scheduleLabel . ' to ' . count($activeSubscribers) . ' subscribers.';
            $messageType = 'success';
        } elseif ($action === 'send') {
            if (empty($activeSubscribers)) {
                throw new Exception('No active subscribers found.');
            }

            $now = date('Y-m-d H:i:s');

            // Create campaign
            $campStmt = $nlDb->prepare("
                INSERT INTO email_campaigns (newsletter_id, subject, html_body, text_body, from_email, sent_to_count, sent_at, processing_status, status, created_at, query_id, query_params_json, attachment_filename, attachment_csv)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', 'queued', ?, ?, ?, ?, ?)
            ");
            $campStmt->execute([
                $newsletterId, $subject, $htmlBody, $textBody, $fromEmail,
                count($activeSubscribers), $now, $now,
                $attachQueryId ?: null,
                $attachQueryId ? json_encode($aqParamValues ?? []) : null,
                $attachmentFilename,
                $attachmentCsv,
            ]);
            $campaignId = $nlDb->lastInsertId();

            // Queue individual emails
            $nlDb->beginTransaction();
            try {
                $qStmt = $nlDb->prepare("
                    INSERT INTO email_queue (campaign_id, recipient_email, subject, html_body, text_body, from_email, status, created_at, attachment_filename, attachment_base64)
                    VALUES (?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?)
                ");

                $trackingUrl = $newsletter['tracking_url'] ?? '';
                $nlType = $newsletter['type'] ?? 'newsletter';
                $nlFormId = $newsletter['form_id'] ?? null;
                $nlName = $newsletter['name'] ?? '';

                // Separate statement for final unsubscribe notice emails
                $noticeSubject = '[Notice] You have been unsubscribed from ' . $nlName;

                foreach ($activeSubscribers as $email) {
                    // Reconfirmation check
                    $reconfirm = processReconfirmationStage($nlDb, $email, $newsletterId, $nlType);

                    if ($reconfirm['action'] === 'unsubscribe') {
                        // Subscriber has been unsubscribed — queue a final notice instead
                        $finalHtml = renderUnsubscribeNoticeHtml($nlName, $nlFormId);
                        $finalText = renderUnsubscribeNoticeText($nlName, $nlFormId);
                        $qStmt->execute([$campaignId, $email, $noticeSubject, $finalHtml, $finalText, $fromEmail, $now, null, null]);
                        continue;
                    }

                    $bodyForRecipient = $htmlBody;
                    $textBodyForRecipient = $textBody;

                    // Inject reconfirmation banner if needed
                    if ($reconfirm['action'] === 'banner_soft' || $reconfirm['action'] === 'banner_warning') {
                        $bannerHtml = renderReconfirmationBanner($reconfirm['stage'], $reconfirm['token']);
                        $bannerText = renderReconfirmationBannerText($reconfirm['stage'], $reconfirm['token']);
                        $bodyForRecipient = injectReconfirmationBanner($bodyForRecipient, $bannerHtml);
                        $textBodyForRecipient = $bannerText . "\n\n" . $textBodyForRecipient;
                    }

                    if ($trackingUrl) {
                        $hash = md5($email . $newsletterId . $campaignId);
                        $pixel = '<img src="' . htmlspecialchars($trackingUrl) . '?id=' . $hash . '&amp;e=' . urlencode($email) . '&amp;n=' . $newsletterId . '&amp;c=' . $campaignId . '" width="1" height="1" alt="">';
                        $bodyForRecipient = str_replace('</body>', $pixel . '</body>', $bodyForRecipient);
                        if (!str_contains($bodyForRecipient, $pixel)) {
                            $bodyForRecipient .= $pixel;
                        }
                    }

                    $qStmt->execute([$campaignId, $email, $subject, $bodyForRecipient, $textBodyForRecipient, $fromEmail, $now, $attachmentFilename, $attachmentBase64]);
                }

                $nlDb->commit();

                // Redirect to campaign monitor with auto-start
                header('Location: ' . $base . '/newsletters/campaign_monitor.php?campaign_id=' . $campaignId . '&start=1');
                exit;
            } catch (Exception $e) {
                $nlDb->rollBack();
                $nlDb->prepare("UPDATE email_campaigns SET status = 'failed', error_message = ? WHERE id = ?")->execute([$e->getMessage(), $campaignId]);
                throw $e;
            }
        }
    } catch (Exception $e) {
        $message = $e->getMessage();
        $messageType = 'danger';
    }
}

// Get subscriber count
$subCountStmt = $nlDb->prepare("SELECT COUNT(*) FROM subscriptions WHERE status = 'active' AND newsletter_id = ?");
$subCountStmt->execute([$newsletterId]);
$subscriberCount = (int)$subCountStmt->fetchColumn();

// Get incomplete campaigns
$incompleteStmt = $nlDb->prepare("
    SELECT c.*,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id) as total_count,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'sent') as sent_count,
        (SELECT COUNT(*) FROM email_queue WHERE campaign_id = c.id AND status = 'pending') as pending_count
    FROM email_campaigns c
    WHERE c.newsletter_id = ? AND c.processing_status IN ('pending', 'processing', 'paused', 'scheduled')
    ORDER BY c.created_at DESC
");
$incompleteStmt->execute([$newsletterId]);
$incompleteCampaigns = $incompleteStmt->fetchAll();

// Load saved queries for attachment selector
$savedQueries = $db->query("SELECT id, name, description, parameters_json FROM saved_queries ORDER BY name")->fetchAll();

// If a query was selected, load its param defs for the form
$selectedQueryId = (int)($_POST['attach_query_id'] ?? 0);
$selectedQueryDefs = [];
if ($selectedQueryId > 0) {
    foreach ($savedQueries as $sq) {
        if ((int)$sq['id'] === $selectedQueryId) {
            $selectedQueryDefs = json_decode($sq['parameters_json'] ?? '[]', true) ?: [];
            break;
        }
    }
}

// Load newsletter templates for sidebar
$nlTemplates = $nlDb->query("SELECT id, name, is_default FROM newsletter_templates ORDER BY is_default DESC, name")->fetchAll();
$currentTemplateId = (int)($_POST['template_id'] ?? $newsletter['template_id'] ?? 0);

$page_title = 'Send ' . htmlspecialchars($newsletter['name']);
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
            <?php
            $batches = ceil($subscriberCount / 30);
            $mins = $batches > 1 ? (int)floor(($batches - 1) * 60 / 60) : 0;
            ?>
            <div class="row g-2 mb-4">
                <div class="col-6">
                    <div class="text-center p-2 bg-body-secondary rounded">
                        <i class="bi bi-people-fill fs-4 text-primary d-block" aria-hidden="true"></i>
                        <div class="fs-4 fw-bold"><?= $subscriberCount ?></div>
                        <div class="small text-body-secondary">Subscribers</div>
                    </div>
                </div>
                <div class="col-6">
                    <div class="text-center p-2 bg-body-secondary rounded">
                        <i class="bi bi-hourglass-split fs-4 text-primary d-block" aria-hidden="true"></i>
                        <div class="fs-4 fw-bold"><?= $mins > 0 ? '~' . $mins : '<1' ?></div>
                        <div class="small text-body-secondary">min<?= $mins !== 1 ? 's' : '' ?> to send</div>
                    </div>
                </div>
            </div>

            <?php if (!$isPreview) : ?>
            <h2 class="h6 mb-2">Template</h2>
            <div class="mb-4">
                <select class="form-select form-select-sm" id="template_id" name="template_id" form="compose-form" aria-label="Email template">
                    <option value="0">No template</option>
                    <?php foreach ($nlTemplates as $tpl) :
                        $tplSelected = $currentTemplateId === (int)$tpl['id'];
                        if ($currentTemplateId === 0 && $tpl['is_default']) {
                            $tplSelected = true;
                        }
                        ?>
                    <option value="<?= $tpl['id'] ?>" <?= $tplSelected ? 'selected' : '' ?>>
                        <?= htmlspecialchars($tpl['name']) ?><?= $tpl['is_default'] ? ' (default)' : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

                <?php if (!empty($savedQueries)) : ?>
            <h2 class="h6 mb-2">Attachment</h2>
            <div class="mb-3">
                <div class="d-flex gap-2">
                    <select class="form-select form-select-sm flex-grow-1" id="attach_query_id" name="attach_query_id" form="compose-form" aria-label="Attachment saved query">
                        <option value="0">No attachment</option>
                        <?php foreach ($savedQueries as $sq) : ?>
                        <option value="<?= $sq['id'] ?>" <?= $selectedQueryId === (int)$sq['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($sq['name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <select class="form-select form-select-sm" name="attach_format" form="compose-form" style="width: auto;" aria-label="Attachment format">
                        <option value="csv" <?= ($_POST['attach_format'] ?? 'csv') === 'csv' ? 'selected' : '' ?>>CSV</option>
                        <option value="xlsx" <?= ($_POST['attach_format'] ?? '') === 'xlsx' ? 'selected' : '' ?>>Excel</option>
                    </select>
                </div>
                <div class="form-text small">Query runs at send time.</div>
            </div>
                    <?php if (!empty($selectedQueryDefs)) : ?>
            <div class="mb-4">
                <div class="small fw-semibold text-body-secondary mb-1">Query Parameters</div>
                        <?php foreach ($selectedQueryDefs as $apd) :
                            $aqVal = $_POST['aq_' . $apd['name']] ?? $apd['default'] ?? '';
                            ?>
                <div class="mb-2">
                    <label for="aq_<?= htmlspecialchars($apd['name']) ?>" class="form-label small"><?= htmlspecialchars($apd['label']) ?></label>
                            <?php if ($apd['type'] === 'select' && ($apd['options'] ?? '')) :
                                $opts = array_filter(array_map('trim', explode("\n", $apd['options'])));
                                ?>
                    <select class="form-select form-select-sm" id="aq_<?= htmlspecialchars($apd['name']) ?>" name="aq_<?= htmlspecialchars($apd['name']) ?>" form="compose-form">
                        <option value="">-- Select --</option>
                                <?php foreach ($opts as $opt) : ?>
                        <option value="<?= htmlspecialchars($opt) ?>" <?= $aqVal === $opt ? 'selected' : '' ?>><?= htmlspecialchars($opt) ?></option>
                                <?php endforeach; ?>
                    </select>
                            <?php elseif ($apd['type'] === 'date') : ?>
                    <input type="date" class="form-control form-control-sm" id="aq_<?= htmlspecialchars($apd['name']) ?>" name="aq_<?= htmlspecialchars($apd['name']) ?>" value="<?= htmlspecialchars($aqVal) ?>" form="compose-form">
                            <?php else : ?>
                    <input type="text" class="form-control form-control-sm" id="aq_<?= htmlspecialchars($apd['name']) ?>" name="aq_<?= htmlspecialchars($apd['name']) ?>" value="<?= htmlspecialchars($aqVal) ?>" form="compose-form">
                            <?php endif; ?>
                </div>
                        <?php endforeach; ?>
            </div>
                    <?php endif; ?>
                <?php endif; ?>

            <hr>
            <h2 class="h6 mb-2">Schedule</h2>
            <div class="mb-2">
                <label for="scheduled_for" class="form-label small">Send Date &amp; Time</label>
                <input type="datetime-local" class="form-control form-control-sm" id="scheduled_for" name="scheduled_for" form="compose-form">
            </div>
            <div class="mb-2">
                <label for="schedule_frequency" class="form-label small">Repeat</label>
                <select class="form-select form-select-sm" id="schedule_frequency" name="schedule_frequency" form="compose-form">
                    <option value="">One-time</option>
                    <option value="weekly">Weekly</option>
                    <option value="biweekly">Every 2 Weeks</option>
                    <option value="monthly">Monthly</option>
                </select>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-6">
                    <label for="schedule_day" class="form-label small">Day</label>
                    <select class="form-select form-select-sm" id="schedule_day" name="schedule_day" form="compose-form">
                        <option value="">N/A</option>
                        <option value="0">Sun</option>
                        <option value="1">Mon</option>
                        <option value="2">Tue</option>
                        <option value="3">Wed</option>
                        <option value="4">Thu</option>
                        <option value="5">Fri</option>
                        <option value="6">Sat</option>
                    </select>
                </div>
                <div class="col-6">
                    <label for="schedule_time" class="form-label small">Time</label>
                    <input type="time" class="form-control form-control-sm" id="schedule_time" name="schedule_time" value="08:00" form="compose-form">
                </div>
            </div>
                <?php if ($subscriberCount > 0) : ?>
            <button type="submit" name="action" value="schedule" form="compose-form" class="btn btn-warning btn-sm w-100 mb-3">
                <i class="bi bi-clock me-1" aria-hidden="true"></i>Schedule Send
            </button>
                <?php endif; ?>
            <?php endif; ?>

            <?php if (!empty($incompleteCampaigns)) : ?>
            <hr>
            <h2 class="h6 mb-2">Pending Campaigns</h2>
            <ul class="list-unstyled small">
                <?php foreach ($incompleteCampaigns as $c) : ?>
                <li class="mb-2">
                    <strong><?= htmlspecialchars(mb_strimwidth($c['subject'], 0, 30, '...')) ?></strong>
                    <?php if ($c['processing_status'] === 'scheduled') : ?>
                        <br><i class="bi bi-clock me-1" aria-hidden="true"></i><?= date('M j, g:ia', strtotime($c['scheduled_for'])) ?>
                        <?php if ($c['schedule_frequency']) : ?>
                            <span class="badge bg-info-subtle text-info-emphasis"><?= htmlspecialchars($c['schedule_frequency']) ?></span>
                        <?php endif; ?>
                    <?php else : ?>
                        <br><?= $c['sent_count'] ?>/<?= $c['total_count'] ?> sent
                    <?php endif; ?>
                    <span class="badge bg-<?= $c['processing_status'] === 'scheduled' ? 'info' : 'warning' ?>-subtle text-<?= $c['processing_status'] === 'scheduled' ? 'info' : 'warning' ?>-emphasis"><?= ucfirst($c['processing_status']) ?></span>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>

        <!-- Main Content -->
        <div class="col p-4">
            <nav aria-label="breadcrumb" class="mb-3">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="<?= $base ?>/newsletters/">Emailer</a></li>
                    <li class="breadcrumb-item"><a href="<?= $base ?>/newsletters/newsletter_dashboard.php?newsletter_id=<?= htmlspecialchars((string)(int)$newsletterId) ?>"><?= htmlspecialchars($newsletter['name']) ?></a></li>
                    <li class="breadcrumb-item active">Send</li>
                </ol>
            </nav>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>" role="alert">
                    <?= htmlspecialchars($message) ?>
                </div>
            <?php endif; ?>

            <?php if ($isPreview && $previewData) : ?>
            <div class="card border-warning-subtle mb-4">
                <div class="card-header bg-warning-subtle">
                    <h2 class="h5 mb-0">Email Preview</h2>
                </div>
                <div class="card-body">
                    <div class="alert alert-info-subtle">
                        Will be sent to <strong><?= htmlspecialchars((string)(int)$previewData['recipient_count']) ?></strong> subscribers individually.
                        <?php
                        $pBatches = ceil($previewData['recipient_count'] / 30);
                        if ($pBatches > 1) :
                            $pMins = floor(($pBatches - 1) * 60 / 60);
                            ?>
                            Estimated: ~<?= htmlspecialchars((string)(int)$pMins) ?> minute<?= $pMins !== 1 ? 's' : '' ?>.
                        <?php endif; ?>
                    </div>

                    <dl class="row mb-3">
                        <dt class="col-sm-2">Subject</dt>
                        <dd class="col-sm-10"><?= htmlspecialchars($previewData['subject']) ?></dd>
                        <dt class="col-sm-2">From</dt>
                        <dd class="col-sm-10"><?= htmlspecialchars($previewData['from_email']) ?></dd>
                        <?php if ($previewData['attachment_filename'] ?? '') : ?>
                        <dt class="col-sm-2">Attachment</dt>
                        <dd class="col-sm-10"><?= htmlspecialchars($previewData['attachment_filename']) ?> (<?= htmlspecialchars(number_format($previewData['attachment_size'] / 1024, 1)) ?> KB)</dd>
                        <?php endif; ?>
                    </dl>

                    <div class="border rounded bg-white p-0 mb-3" style="max-height: 500px; overflow-y: auto;">
                        <iframe srcdoc="<?= htmlspecialchars($previewData['html_body']) ?>" style="width: 100%; height: 400px; border: none;" title="Email preview"></iframe>
                    </div>

                    <details>
                        <summary class="text-body-secondary small">View recipients (<?= htmlspecialchars((string)(int)count($previewData['recipients'])) ?>)</summary>
                        <div class="bg-body-tertiary-subtle p-3 mt-2 rounded font-monospace small" style="max-height: 200px; overflow-y: auto;">
                            <?php foreach ($previewData['recipients'] as $email) : ?>
                                <?= htmlspecialchars($email) ?><br>
                            <?php endforeach; ?>
                        </div>
                    </details>

                    <form method="post" class="mt-4">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="send">
                        <input type="hidden" name="subject" value="<?= htmlspecialchars($previewData['subject']) ?>">
                        <input type="hidden" name="markdown_body" value="<?= htmlspecialchars($previewData['markdown_body']) ?>">
                        <input type="hidden" name="from_email" value="<?= htmlspecialchars($previewData['from_email']) ?>">
                        <input type="hidden" name="template_id" value="<?= htmlspecialchars((string)(int)$previewData['template_id']) ?>">
                        <?php if ($attachQueryId > 0) : ?>
                        <input type="hidden" name="attach_query_id" value="<?= htmlspecialchars((string)(int)$attachQueryId) ?>">
                        <input type="hidden" name="attach_format" value="<?= htmlspecialchars($attachFormat ?? 'csv') ?>">
                            <?php
                            $aqParamDefs = [];
                            foreach ($savedQueries as $sq) {
                                if ((int)$sq['id'] === $attachQueryId) {
                                    $aqParamDefs = json_decode($sq['parameters_json'] ?? '[]', true) ?: [];
                                    break;
                                }
                            }
                            foreach ($aqParamDefs as $apd) :
                                ?>
                        <input type="hidden" name="aq_<?= htmlspecialchars($apd['name']) ?>" value="<?= htmlspecialchars($_POST['aq_' . $apd['name']] ?? $apd['default'] ?? '') ?>">
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-success me-2"><i class="bi bi-send" aria-hidden="true"></i> Send Newsletter Now</button>
                        <a href="<?= $base ?>/newsletters/send_newsletter.php?newsletter_id=<?= htmlspecialchars((string)(int)$newsletterId) ?>" class="btn btn-outline-secondary">Cancel</a>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!$isPreview) : ?>
            <h1 class="h4 mb-4">Send <?= htmlspecialchars($newsletter['name']) ?></h1>

            <form method="post" id="compose-form">
                <?= csrfField() ?>

                <div class="mb-3">
                    <label for="from_email" class="form-label">From</label>
                    <input type="email" class="form-control" id="from_email" name="from_email"
                           value="<?= htmlspecialchars($fromEmail ?? 'donotreply_psa@gov.bc.ca') ?>">
                </div>

                <div class="mb-3">
                    <label for="subject" class="form-label">Subject <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="subject" name="subject"
                           value="<?= htmlspecialchars($subject ?? '') ?>">
                </div>

                <div class="mb-3">
                    <label for="markdown_body" class="form-label">Content (Markdown) <span class="text-danger">*</span></label>
                    <textarea class="form-control" id="markdown_body" name="markdown_body"
                              rows="15" data-easymde data-easymde-min-height="300px"><?= htmlspecialchars($markdownBody ?? '') ?></textarea>
                    <div class="form-text">Write in Markdown. Content is rendered to HTML and wrapped in the selected template.</div>
                </div>

                <div class="d-flex gap-2">
                    <button type="submit" name="action" value="preview" class="btn btn-primary">
                        <i class="bi bi-eye me-1" aria-hidden="true"></i>Preview
                    </button>
                    <?php if ($subscriberCount > 0) : ?>
                        <button type="submit" name="action" value="send" class="btn btn-success">
                            <i class="bi bi-send me-1" aria-hidden="true"></i>Send Immediately
                        </button>
                    <?php else : ?>
                        <button type="button" class="btn btn-secondary" disabled>No Active Subscribers</button>
                    <?php endif; ?>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if (!$isPreview) : ?>
    <?php include __DIR__ . '/../includes/easymde.php'; ?>
<?php endif; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
