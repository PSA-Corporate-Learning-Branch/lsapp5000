<?php

/**
 * Email Service — template rendering, recipient resolution, sending, and logging.
 *
 * All public functions are designed to never throw; failures are logged and returned
 * in result arrays so that email is always a side-effect, never a blocker.
 */

require_once __DIR__ . '/ches_client.php';
require_once __DIR__ . '/db_connection.php';
require_once __DIR__ . '/change_notification_service.php';

/**
 * Default email template definitions used to backfill missing seeded data.
 *
 * @return array<string, array<string, mixed>>
 */
function getDefaultEmailTemplates(): array
{
    return [
        'course-change-updated' => [
            'event_trigger' => 'course.change.updated',
            'name' => 'Course Change Updated',
            'description' => 'Includes edits to a change request in its next notification summary.',
            'subject' => 'Change request updated: {{course_name}}',
            'body_html' => '<p>The change request for {{course_name}} was updated.</p><p><a href="{{view_url}}">View request</a></p>',
            'body_text' => 'The change request for {{course_name}} was updated. View: {{view_url}}',
            'recipient_type' => 'dynamic',
        ],
        'partner-request-team-notify' => [
            'event_trigger' => 'partner.requested',
            'name' => 'Partner Request — Team Notification',
            'description' => 'Notifies superusers when a new partner request is submitted.',
            'subject' => 'New Learning Partner Request: {{partner_name}}',
            'body_html' => '<h2>New Learning Partner Request</h2><p>A new learning partner request has been submitted.</p><p><strong>Partner:</strong> {{partner_name}}</p><p><strong>Contact:</strong> {{contact_name}} ({{contact_email}})</p><p><a href="{{admin_url}}">Review this request</a></p>',
            'body_text' => "New Learning Partner Request\n\nPartner: {{partner_name}}\nContact: {{contact_name}} ({{contact_email}})\n\nReview: {{admin_url}}",
            'recipient_type' => 'superusers',
        ],
        'partner-request-confirmation' => [
            'event_trigger' => 'partner.requested',
            'name' => 'Partner Request — Submitter Confirmation',
            'description' => 'Confirms receipt of a partner request to the person who submitted it.',
            'subject' => 'Your Learning Partner Request Has Been Received',
            'body_html' => '<h2>Thank You for Your Request</h2><p>We have received your request to become a Learning Partner for <strong>{{partner_name}}</strong>.</p><p>Our team will review your request and follow up with next steps.</p>',
            'body_text' => "Thank you for your request to become a Learning Partner for {{partner_name}}.\n\nOur team will review your request and follow up with next steps.",
            'recipient_type' => 'submitter',
        ],
        'partner-approved-team-notify' => [
            'event_trigger' => 'partner.approved',
            'name' => 'Partner Approved — Team Notification',
            'description' => 'Notifies superusers when a partner is approved.',
            'subject' => 'Learning Partner Approved: {{partner_name}}',
            'body_html' => '<h2>Partner Approved</h2><p><strong>{{partner_name}}</strong> has been approved as a Learning Partner by {{approved_by}}.</p><p><a href="{{dashboard_url}}">View partner details</a></p>',
            'body_text' => "Partner Approved: {{partner_name}}\nApproved by: {{approved_by}}\n\nView: {{dashboard_url}}",
            'recipient_type' => 'superusers',
        ],
        'partner-approved-welcome' => [
            'event_trigger' => 'partner.approved',
            'name' => 'Partner Approved — Welcome Email',
            'description' => 'Sends a welcome email to the partner contacts after approval.',
            'subject' => 'Welcome to BC Public Service Learning Partners — {{partner_name}}',
            'body_html' => '<h2>Welcome to Learning Partners</h2><p>Congratulations! <strong>{{partner_name}}</strong> has been approved as a BC Public Service Learning Partner.</p><p>You can manage your courses and partnership details through the <a href="{{dashboard_url}}">Partner Dashboard</a>.</p>',
            'body_text' => "Welcome to Learning Partners!\n\n{{partner_name}} has been approved as a BC Public Service Learning Partner.\n\nPartner Dashboard: {{dashboard_url}}",
            'recipient_type' => 'dynamic',
        ],
        'partner-course-submitted-confirmation' => [
            'event_trigger' => 'partner.course_submitted',
            'name' => 'Partner Course Submitted — Confirmation',
            'description' => 'Confirms receipt of a course submission to the partner contact who submitted it.',
            'subject' => 'Course Submitted for Review: {{course_name}}',
            'body_html' => '<h2>Course Submitted for Review</h2><p>Your course <strong>{{course_name}}</strong> has been submitted for review on behalf of <strong>{{partner_name}}</strong>.</p><p>Our team will review your submission and follow up as soon as possible. You can continue to edit the course details on your <a href="{{dashboard_url}}">Partner Dashboard</a> while it is under review.</p>',
            'body_text' => "Course Submitted for Review\n\nYour course \"{{course_name}}\" has been submitted for review on behalf of {{partner_name}}.\n\nOur team will review your submission and follow up as soon as possible.\n\nPartner Dashboard: {{dashboard_url}}",
            'recipient_type' => 'submitter',
        ],
        'partner-course-submitted-team-notify' => [
            'event_trigger' => 'partner.course_submitted',
            'name' => 'Partner Course Submitted — Team Notification',
            'description' => 'Notifies the Partnership Management function group when a partner submits a course for review.',
            'subject' => 'New Partner Course Submission: {{course_name}} ({{partner_name}})',
            'body_html' => '<h2>New Partner Course Submission</h2><p><strong>{{partner_name}}</strong> has submitted a new course for review.</p><p><strong>Course:</strong> {{course_name}}</p><p><strong>Submitted by:</strong> {{submitter_name}}</p><p><a href="{{admin_url}}">Review this course</a></p>',
            'body_text' => "New Partner Course Submission\n\nPartner: {{partner_name}}\nCourse: {{course_name}}\nSubmitted by: {{submitter_name}}\n\nReview: {{admin_url}}",
            'recipient_type' => 'function',
            'recipient_function_id' => 35,
        ],
        'partner-course-approved' => [
            'event_trigger' => 'partner.course_approved',
            'name' => 'Partner Course Approved — Partner Notification',
            'description' => 'Notifies partner contacts that their course has been approved and will be published.',
            'subject' => 'Course Approved: {{course_name}}',
            'body_html' => '<h2>Your Course Has Been Approved</h2><p>Great news! Your course <strong>{{course_name}}</strong> has been approved for the LearningHUB.</p><p>It will be published and available to BC Public Service employees within 24 hours.</p><p>You can manage your courses at any time from your <a href="{{dashboard_url}}">Partner Dashboard</a>.</p><p>Thank you for your contribution to learning in the BC Public Service!</p>',
            'body_text' => "Your Course Has Been Approved\n\nGreat news! Your course \"{{course_name}}\" has been approved for the LearningHUB.\n\nIt will be published and available to BC Public Service employees within 24 hours.\n\nPartner Dashboard: {{dashboard_url}}\n\nThank you for your contribution to learning in the BC Public Service!",
            'recipient_type' => 'dynamic',
        ],
        'partner-course-published-team-notify' => [
            'event_trigger' => 'partner.course_approved',
            'name' => 'Partner Course Published — Team Notification',
            'description' => 'Notifies the Partnership Management function group when a partner course is approved/published.',
            'subject' => 'Partner Course Published: {{course_name}} ({{partner_name}})',
            'body_html' => '<h2>Partner Course Published</h2><p><strong>{{course_name}}</strong> from <strong>{{partner_name}}</strong> has been approved by {{approved_by}} and will be published to the LearningHUB.</p>',
            'body_text' => "Partner Course Published\n\nCourse: {{course_name}}\nPartner: {{partner_name}}\nApproved by: {{approved_by}}",
            'recipient_type' => 'function',
            'recipient_function_id' => 35,
        ],
        'partner-contact-request-confirmation' => [
            'event_trigger' => 'partner.contact_requested',
            'name' => 'Partner Contact Request — Requester Confirmation',
            'description' => 'Confirms receipt of a contact access request to the person who submitted it.',
            'subject' => 'Your Access Request Has Been Received — {{partner_name}}',
            'body_html' => '<h2>Access Request Received</h2><p>We have received your request to manage courses for <strong>{{partner_name}}</strong> on the LearningHUB.</p><p>Our team will review your request and follow up with next steps.</p>',
            'body_text' => "Access Request Received\n\nWe have received your request to manage courses for {{partner_name}} on the LearningHUB.\n\nOur team will review your request and follow up with next steps.",
            'recipient_type' => 'submitter',
        ],
        'partner-contact-request-team-notify' => [
            'event_trigger' => 'partner.contact_requested',
            'name' => 'Partner Contact Request — Team Notification',
            'description' => 'Notifies the partnership management team when someone requests to be added as a contact for an existing partner.',
            'subject' => 'Partner Contact Request: {{partner_name}}',
            'body_html' => '<h2>Partner Contact Request</h2><p>Someone has requested access to manage courses for <strong>{{partner_name}}</strong>.</p><table border="1" cellpadding="8" cellspacing="0" style="border-collapse:collapse;font-family:Arial,sans-serif;"><tr><td><strong>Name</strong></td><td>{{requester_name}}</td></tr><tr><td><strong>Email</strong></td><td>{{requester_email}}</td></tr><tr><td><strong>IDIR</strong></td><td>{{requester_idir}}</td></tr><tr><td><strong>Title</strong></td><td>{{requester_title}}</td></tr></table><p><a href="{{admin_url}}">Review in Partners Admin</a></p>',
            'body_text' => "Partner Contact Request\n\nPartner: {{partner_name}}\nName: {{requester_name}}\nEmail: {{requester_email}}\nIDIR: {{requester_idir}}\nTitle: {{requester_title}}\n\nReview: {{admin_url}}",
            'recipient_type' => 'function',
            'recipient_function_id' => 35,
        ],
        'partner-contact-approved-welcome' => [
            'event_trigger' => 'partner.contact_approved',
            'name' => 'Partner Contact Approved — Welcome',
            'description' => 'Welcomes a newly approved contact to their partner dashboard.',
            'subject' => 'You Now Have Access to {{partner_name}} on the LearningHUB',
            'body_html' => '<h2>Access Approved</h2><p>You have been added as a contact for <strong>{{partner_name}}</strong> on the LearningHUB.</p><p>You can now manage courses for this partner from your <a href="{{dashboard_url}}">Partner Dashboard</a>.</p>',
            'body_text' => "Access Approved\n\nYou have been added as a contact for {{partner_name}} on the LearningHUB.\n\nPartner Dashboard: {{dashboard_url}}",
            'recipient_type' => 'dynamic',
        ],
        'partner-contact-approved-team-notify' => [
            'event_trigger' => 'partner.contact_approved',
            'name' => 'Partner Contact Approved — Team Notification',
            'description' => 'Notifies the partnership management team when a contact request is approved.',
            'subject' => 'Partner Contact Approved: {{requester_name}} → {{partner_name}}',
            'body_html' => '<h2>Partner Contact Approved</h2><p><strong>{{requester_name}}</strong> has been approved as a contact for <strong>{{partner_name}}</strong> by {{approved_by}}.</p>',
            'body_text' => "Partner Contact Approved\n\nName: {{requester_name}}\nPartner: {{partner_name}}\nApproved by: {{approved_by}}",
            'recipient_type' => 'function',
            'recipient_function_id' => 35,
        ],
        'course-change-created-stakeholder' => [
            'event_trigger' => 'course.change.created.stakeholder',
            'name' => 'Course Change Created — Stakeholder Notification',
            'description' => 'Notifies course team stakeholders of a new unassigned or newly created change request.',
            'subject' => 'New Course Change Request: {{course_name}} ({{category}})',
            'body_html' => '<h2>New Course Change Request</h2><p>A new <strong>{{category}}</strong> course change request has been created for <strong>{{course_name}}</strong>.</p><p>You are receiving this because you are connected to the course team or were selected as a stakeholder to notify. This request is <strong>{{assignment_status}}</strong>.</p><p><strong>Created by:</strong> {{creator_name}}</p><p><strong>Scope:</strong> {{scope}}</p><p><strong>Preview:</strong> {{description_preview}}</p><p><a href="{{view_url}}">View change request</a></p>',
            'body_text' => "New Course Change Request\n\nA new {{category}} course change request has been created for {{course_name}}.\n\nYou are receiving this because you are connected to the course team or were selected as a stakeholder to notify. This request is {{assignment_status}}.\n\nCreated by: {{creator_name}}\nScope: {{scope}}\nPreview: {{description_preview}}\n\nView change request: {{view_url}}",
            'recipient_type' => 'dynamic',
        ],
        'course-sync-duplicate-detected' => [
            'event_trigger' => 'course.sync.duplicate_detected',
            'name' => 'ELM Course Sync — Duplicate Detected',
            'description' => 'Alerts superusers when the ELM course sync finds a feed course that matches an existing LSApp course by name but not by Item Code, so no duplicate is created.',
            'subject' => 'ELM Course Sync — {{count}} potential duplicate(s) detected',
            'body_html' => '<h2>ELM Course Sync — Potential Duplicates</h2><p>{{count}} course(s) in the ELM feed matched an existing LSApp course by name but not by Item Code, so they were <strong>not</strong> created as duplicates.</p>{{collision_table}}<p><strong>To resolve:</strong> confirm each pair is the same course, then paste the ELM Item Code into the matching LSApp course. The next sync will update it in place.</p><p>Sync completed: {{sync_time}}</p>',
            'body_text' => "ELM Course Sync — Potential Duplicates\n\n{{count}} course(s) in the ELM feed matched an existing LSApp course by name but not by Item Code, so they were NOT created as duplicates.\n\n{{collision_list}}\nTo resolve: paste the ELM Item Code into the matching LSApp course; the next sync will update it in place.\n\nSync completed: {{sync_time}}",
            'recipient_type' => 'superusers',
        ],
        // The requestor confirmation self-heals into existing databases; the dormant
        // Learning Support Team notification (class-bulk-requested-lst) is intentionally
        // NOT a default — it is seeded inactive via schema.sql / migration so it is not
        // auto-created active everywhere. Enable it by choosing a function group.
        'class-bulk-requested-confirmation' => [
            'event_trigger' => 'class.bulk_requested',
            'name' => 'Class Dates Requested — Requestor Confirmation',
            'description' => 'Confirms to the requestor that their new class date request(s) were received and will be processed by the Learning Support Team.',
            'subject' => 'Class date request received: {{course_name}}',
            'body_html' => '<h2>Class date request received</h2><p>Hi {{requestor_name}},</p><p>Thank you — your request for <strong>{{request_count}} class date(s)</strong> for <strong>{{course_name}}</strong> has been received.</p>{{request_summary}}<p>The Learning Support Team (LST) will review and process your request. No further action is needed from you right now. You can view the course at any time:</p><p><a href="{{course_url}}">View the course</a></p><p>Submitted: {{submitted_at}}</p>',
            'body_text' => "Class date request received\n\nHi {{requestor_name}},\n\nThank you — your request for {{request_count}} class date(s) for \"{{course_name}}\" has been received.\n\n{{request_list}}\nThe Learning Support Team (LST) will review and process your request. No further action is needed from you right now.\n\nView the course: {{course_url}}\n\nSubmitted: {{submitted_at}}",
            'recipient_type' => 'submitter',
        ],
    ];
}

/**
 * Legacy partner team templates were originally seeded as function-based
 * notifications without a function id. Treat those rows as superuser-targeted
 * until the database rows are repaired.
 */
function isLegacyPartnerTeamTemplate(array $template): bool
{
    return in_array($template['slug'] ?? '', [
        'partner-request-team-notify',
        'partner-approved-team-notify',
    ], true);
}

/**
 * @return array<int, string>
 */
function getActiveSuperuserEmails(?PDO $db = null): array
{
    $db ??= $GLOBALS['db'] ?? null;
    if (!$db instanceof PDO) {
        return [];
    }

    $stmt = $db->query("
        SELECT email
        FROM people
        WHERE role_level >= 2
          AND status = 'Active'
          AND email IS NOT NULL
          AND email != ''
    ");

    return array_column($stmt->fetchAll(), 'email');
}

/**
 * Repair seeded partner email templates so legacy databases do not keep broken
 * blank/defaultless rows forever.
 */
function repairDefaultEmailTemplates(?PDO $db = null): void
{
    $db ??= $GLOBALS['db'] ?? null;
    if (!$db instanceof PDO) {
        return;
    }

    static $ran = false;
    if ($ran) {
        return;
    }
    $ran = true;

    $defaults = getDefaultEmailTemplates();

    try {
        $stmt = $db->query("
            SELECT id, slug, name, description, subject, body_html, body_text, recipient_type, recipient_function_id
            FROM email_templates
        ");
        $templates = $stmt->fetchAll();
    } catch (\Exception $e) {
        app_log('error', 'Email service: failed to inspect default templates', ['error' => $e->getMessage()]);
        return;
    }

    $existingBySlug = [];
    foreach ($templates as $template) {
        $existingBySlug[$template['slug']] = $template;
    }

    foreach ($defaults as $slug => $default) {
        if (isset($existingBySlug[$slug])) {
            continue;
        }

        try {
            $insert = $db->prepare("
                INSERT INTO email_templates
                    (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, recipient_function_id, from_email)
                VALUES
                    (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $insert->execute([
                $slug,
                $default['event_trigger'],
                $default['name'],
                $default['description'] ?? '',
                $default['subject'],
                $default['body_html'] ?? '',
                $default['body_text'] ?? '',
                $default['recipient_type'],
                $default['recipient_function_id'] ?? null,
                $default['from_email'] ?? 'Corporate.Learning.NoReply@gov.bc.ca',
            ]);
        } catch (\Exception $e) {
            app_log('error', 'Email service: failed to insert missing default template', ['slug' => $slug, 'error' => $e->getMessage()]);
        }
    }

    foreach ($templates as $template) {
        $slug = $template['slug'];
        if (!isset($defaults[$slug])) {
            continue;
        }

        $default = $defaults[$slug];
        $updates = [];
        $params = [];

        foreach (['name', 'description', 'subject', 'body_html', 'body_text'] as $field) {
            if (trim((string)($template[$field] ?? '')) === '') {
                $updates[] = "$field = ?";
                $params[] = $default[$field];
            }
        }

        if (in_array($slug, ['partner-request-team-notify', 'partner-approved-team-notify'], true)
            && ($template['recipient_type'] ?? '') === 'function'
            && empty($template['recipient_function_id'])) {
            $updates[] = "recipient_type = ?";
            $params[] = 'superusers';
        }

        if (!$updates) {
            continue;
        }

        $updates[] = "updated_at = datetime('now', 'localtime')";
        $params[] = $template['id'];

        try {
            $updateStmt = $db->prepare("UPDATE email_templates SET " . implode(', ', $updates) . " WHERE id = ?");
            $updateStmt->execute($params);
        } catch (\Exception $e) {
            app_log('error', 'Email service: failed to repair template', ['slug' => $slug, 'error' => $e->getMessage()]);
        }
    }
}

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
function resolveRecipients(array $template, array $context, array $dynamicRecipients = [], ?PDO $db = null): array
{
    $db ??= $GLOBALS['db'] ?? null;

    switch ($template['recipient_type']) {
        case 'superusers':
            return getActiveSuperuserEmails($db);

        case 'function':
            if (empty($template['recipient_function_id'])) {
                return isLegacyPartnerTeamTemplate($template) ? getActiveSuperuserEmails($db) : [];
            }
            if (!$db instanceof PDO) {
                return [];
            }
            $stmt = $db->prepare("
                SELECT p.email
                FROM functions_people fp
                JOIN people p ON p.id = fp.person_id
                WHERE fp.function_id = ?
                  AND p.email IS NOT NULL
                  AND p.email != ''
            ");
            $stmt->execute([$template['recipient_function_id']]);
            return array_column($stmt->fetchAll(), 'email');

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
function triggerEmailEvent(string $eventTrigger, array $context, array $dynamicRecipients = [], ?PDO $db = null): array
{
    $db ??= $GLOBALS['db'] ?? null;
    if (!$db instanceof PDO) {
        return [];
    }
    $results = [];

    repairDefaultEmailTemplates($db);

    try {
        $stmt = $db->prepare("SELECT * FROM email_templates WHERE event_trigger = ? AND is_active = 1");
        $stmt->execute([$eventTrigger]);
        $templates = $stmt->fetchAll();
    } catch (\Exception $e) {
        app_log('error', 'Email service: failed to query templates', ['trigger' => $eventTrigger, 'error' => $e->getMessage()]);
        return [];
    }

    if (!function_exists('resolveDeliveryMode')) {
        require_once __DIR__ . '/digest_service.php';
    }

    $bundleTime = time();
    if ($templates && isChangeNotificationEvent($eventTrigger) && !empty($context['changeid'])) {
        try {
            updatePendingChangeNotifications($db, $eventTrigger, $context, $bundleTime);
        } catch (Throwable $e) {
            app_log('error', 'Email service: pending summary update failed', ['error' => $e->getMessage()]);
        }
    }
    foreach ($templates as $tpl) {
        $slug = $tpl['slug'];
        $recipients = resolveRecipients($tpl, $context, $dynamicRecipients, $db);
        if (isChangeNotificationEvent($eventTrigger) && isset($context['recipient_allowlist'])) {
            $allowed = array_map(static fn($email) => strtolower(trim($email)), $context['recipient_allowlist']);
            $recipients = array_values(array_filter($recipients, static fn($email) => in_array(strtolower(trim($email)), $allowed, true)));
        }

        if (empty($recipients)) {
            logEmailSend($tpl, $recipients, $context, 'skipped', '', 'No recipients resolved', $db);
            $results[] = ['slug' => $slug, 'status' => 'skipped', 'error' => 'No recipients'];
            continue;
        }

        $subject  = renderTemplate($tpl['subject'], $context);
        $bodyHtml = $tpl['body_html'] ? renderTemplate($tpl['body_html'], $context) : '';
        $bodyText = $tpl['body_text'] ? renderTemplate($tpl['body_text'], $context) : strip_tags($bodyHtml);

        $contextJson = json_encode(array_merge($context, [
            'event_trigger' => $eventTrigger,
            'template_slug' => $slug,
        ]));

        $queuedRecipients = [];
        $deferredRecipients = [];

        foreach ($recipients as $recipientEmail) {
            $mode = resolveDeliveryMode($db, $tpl, $recipientEmail);
            try {
                if (isChangeNotificationEvent($eventTrigger) && !empty($context['changeid'])) {
                    stageChangeNotification($db, $tpl, $context, $recipientEmail, $bundleTime);
                    $deferredRecipients[] = $recipientEmail;
                    continue;
                }
                if ($mode === 'digest') {
                    $person = findActivePersonByEmail($db, $recipientEmail);
                    if ($person) {
                        stageDigestItem($db, $person, $tpl, $subject, $bodyText, $bodyHtml, $context);
                        $deferredRecipients[] = $recipientEmail;
                        continue;
                    }
                }
                queueEmail($db, $recipientEmail, '', $subject, $bodyText, $bodyHtml, $contextJson);
                $queuedRecipients[] = $recipientEmail;
            } catch (\Exception $e) {
                app_log('error', 'Email service: delivery route failed', [
                    'slug' => $slug, 'recipient' => $recipientEmail, 'mode' => $mode, 'error' => $e->getMessage(),
                ]);
            }
        }

        if ($queuedRecipients) {
            logEmailSend($tpl, $queuedRecipients, $context, 'queued', '', '', $db);
        }
        if ($deferredRecipients) {
            logEmailSend($tpl, $deferredRecipients, $context, 'deferred', '', '', $db);
        }

        $results[] = [
            'slug' => $slug,
            'status' => $queuedRecipients ? 'queued' : ($deferredRecipients ? 'deferred' : 'skipped'),
            'queued' => count($queuedRecipients),
            'deferred' => count($deferredRecipients),
        ];
    }

    return $results;
}

/**
 * Build a compact summary of email trigger results for UI feedback.
 */
function summarizeEmailTriggerResults(array $results): string
{
    if (empty($results)) {
        return 'No active email templates matched this event.';
    }

    $counts = ['queued' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
    $issues = [];

    foreach ($results as $result) {
        $status = $result['status'] ?? 'skipped';
        if (isset($counts[$status])) {
            $counts[$status]++;
        }

        if ($status !== 'sent' && !empty($result['error'])) {
            $issues[] = ($result['slug'] ?? 'template') . ': ' . $result['error'];
        }
    }

    $parts = [];
    foreach ($counts as $status => $count) {
        if ($count > 0) {
            $parts[] = $count . ' ' . $status;
        }
    }

    $summary = 'Email results: ' . implode(', ', $parts) . '.';
    if ($issues) {
        $summary .= ' ' . implode(' ', array_slice(array_unique($issues), 0, 2));
    }

    return $summary;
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
    string $errorMessage = '',
    ?PDO $db = null
): void {
    $db ??= $GLOBALS['db'] ?? null;
    if (!$db instanceof PDO) {
        return;
    }

    try {
        $subject  = renderTemplate($template['subject'], $context);
        $bodyHtml = $template['body_html'] ? renderTemplate($template['body_html'], $context) : '';
        $bodyText = $template['body_text'] ? renderTemplate($template['body_text'], $context) : strip_tags($bodyHtml);
        $preview  = mb_substr(strip_tags($bodyHtml ?: $bodyText), 0, 500);

        $sentBy = '';
        if (function_exists('getCurrentUser')) {
            $user = getCurrentUser();
            $sentBy = $user['idir'] ?? '';
        }

        $stmt = $db->prepare("
            INSERT INTO email_log
                (template_id, template_slug, event_trigger, recipients, subject, body_preview,
                 status, ches_tx_id, error_message, context_json, sent_by, sent_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, datetime('now', 'localtime'))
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
        app_log('error', 'Email service: logging failed', ['error' => $e->getMessage()]);
    }
}

// =====================================================
// EMAIL QUEUE — additive helpers for async sending
// =====================================================

/**
 * Insert an email into the queue for asynchronous delivery.
 *
 * @param PDO    $db             Database connection
 * @param string $recipientEmail Recipient email address
 * @param string $recipientName  Recipient display name (optional)
 * @param string $subject        Email subject
 * @param string $bodyText       Plain text body (required)
 * @param string $bodyHtml       HTML body (optional)
 * @param string|null $contextJson  Optional JSON metadata for logging/debugging
 * @return int   The queue row ID
 */
function queueEmail(PDO $db, string $recipientEmail, string $recipientName, string $subject, string $bodyText, string $bodyHtml = '', ?string $contextJson = null): int
{
    $stmt = $db->prepare("
        INSERT INTO email_queue
            (recipient_email, recipient_name, subject, body_text, body_html, context_json)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $params = [
        trim($recipientEmail),
        trim($recipientName),
        $subject,
        $bodyText,
        $bodyHtml,
        $contextJson,
    ];

    // Retry on SQLITE_BUSY ("database is locked"): on a busy box the once-a-minute
    // scheduler tasks burst-write to the single WAL writer, and queuing an email
    // should never be silently dropped on transient contention.
    for ($attempt = 0;; $attempt++) {
        try {
            $stmt->execute($params);
            return (int) $db->lastInsertId();
        } catch (\PDOException $e) {
            if (stripos($e->getMessage(), 'locked') === false || $attempt >= 9) {
                throw $e;
            }
            usleep(min(2000, 100 * (2 ** min($attempt, 10))) * 1000);
        }
    }
}

/**
 * Process pending emails from the queue, sending each via CHES.
 *
 * Respects CHES rate limits (default 30 emails/minute). Emails that fail
 * are retried up to max_attempts times before being marked as permanently failed.
 *
 * @param PDO  $db        Database connection
 * @param int  $batchSize Maximum emails to process in this run (default 30)
 * @param bool $dryRun    If true, skip actual sending but still log what would happen
 * @return array{sent: int, failed: int, skipped: int, errors: string[]}
 */
function processEmailQueue(PDO $db, int $batchSize = 30, bool $dryRun = false): array
{
    $stats = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'errors' => []];

    // Fetch pending emails that have not exhausted their retry attempts
    $stmt = $db->prepare("
        SELECT *
        FROM email_queue
        WHERE status = 'pending'
          AND attempts < max_attempts
        ORDER BY created_at ASC
        LIMIT ?
    ");
    $stmt->execute([$batchSize]);
    $emails = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($emails)) {
        return $stats;
    }

    $ches = getCHESClient();
    if (!$ches && !$dryRun) {
        $stats['errors'][] = 'CHES not configured';
        return $stats;
    }

    $fromEmail = 'Corporate.Learning.NoReply@gov.bc.ca';

    // Redirect support: swap recipients with test addresses in dev/test
    $redirectList = getEmailRedirectList();

    $updateSent = $db->prepare("
        UPDATE email_queue
        SET status = 'sent',
            attempts = attempts + 1,
            ches_tx_id = ?,
            sent_at = datetime('now', 'localtime')
        WHERE id = ?
    ");

    $updateFailed = $db->prepare("
        UPDATE email_queue
        SET attempts = attempts + 1,
            last_error = ?,
            status = CASE WHEN attempts + 1 >= max_attempts THEN 'failed' ELSE 'pending' END
        WHERE id = ?
    ");

    foreach ($emails as $email) {
        $recipientEmail = $email['recipient_email'];
        $subject = $email['subject'];

        if ($dryRun) {
            $stats['sent']++;
            continue;
        }

        // Apply email redirect for testing
        $sendTo = [$recipientEmail];
        $sendSubject = $subject;
        if ($redirectList) {
            $sendSubject = '[TEST -> ' . $recipientEmail . '] ' . $subject;
            $sendTo = $redirectList;
        }

        try {
            $response = $ches->sendEmail(
                $sendTo,
                $sendSubject,
                $email['body_text'],
                $email['body_html'] ?: '',
                $fromEmail
            );

            $txId = $response['txId'] ?? '';
            $updateSent->execute([$txId, $email['id']]);
            $stats['sent']++;
        } catch (\Exception $e) {
            $error = $e->getMessage();
            $updateFailed->execute([$error, $email['id']]);

            $attemptAfter = $email['attempts'] + 1;
            if ($attemptAfter >= $email['max_attempts']) {
                $stats['failed']++;
                $stats['errors'][] = "#{$email['id']} to {$recipientEmail}: {$error}";
            } else {
                $stats['skipped']++;
            }

            // Stop processing on rate-limit errors to avoid hammering the API
            if (stripos($error, 'rate') !== false || stripos($error, '429') !== false) {
                $stats['errors'][] = 'Rate limit hit, stopping batch';
                break;
            }
        }
    }

    return $stats;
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
