<?php

/**
 * Digest service — routes internal notification emails into a per-person
 * daily digest when the recipient has opted in and the template is eligible.
 *
 * See docs/assessments/features-and-workflows/daily-email-digest-build-spec-2026-04-23.md
 */

require_once __DIR__ . '/db_connection.php';
require_once __DIR__ . '/email_service.php';

/**
 * Group labels shown in digest emails. Fallback humanises the event trigger.
 */
function digestEventGroupLabel(string $eventTrigger): string
{
    $labels = [
        'course.change.comment'  => 'Course change comments',
        'course.change.progress' => 'Course change progress',
        'course.change.closed'  => 'Course changes closed',
        'course.change.summary' => 'Change request summaries',
        'course.updated'         => 'Course updates',
        'course.requested.team'  => 'Course requests',
        'page_feedback.closed'   => 'Page feedback closed',
    ];

    return $labels[$eventTrigger] ?? ucfirst(str_replace('.', ' ', $eventTrigger));
}

/**
 * Return the single active person row for an email, or null if no/ambiguous match.
 */
function findActivePersonByEmail(PDO $db, string $email): ?array
{
    $email = trim($email);
    if ($email === '') {
        return null;
    }

    $stmt = $db->prepare("
        SELECT *
        FROM people
        WHERE lower(email) = lower(?)
          AND status = 'Active'
          AND is_external = 0
        LIMIT 2
    ");
    $stmt->execute([$email]);
    $rows = $stmt->fetchAll();

    if (count($rows) !== 1) {
        return null;
    }

    return $rows[0];
}

/**
 * Decide whether a (template, recipient) pair should be queued immediately
 * or staged for the daily digest.
 *
 * Returns 'instant' or 'digest'.
 */
function resolveDeliveryMode(PDO $db, array $template, string $recipientEmail): string
{
    if (empty($template['allow_daily_digest'])) {
        return 'instant';
    }

    $person = findActivePersonByEmail($db, $recipientEmail);
    if (!$person) {
        return 'instant';
    }

    $mode = $person['email_notification_mode'] ?? 'instant';
    return $mode === 'daily_digest' ? 'digest' : 'instant';
}

/**
 * Insert one pending digest item for the given recipient. Returns row id.
 */
function stageDigestItem(
    PDO $db,
    array $person,
    array $template,
    string $subject,
    string $bodyText,
    string $bodyHtml,
    array $context
): int {
    $stmt = $db->prepare("
        INSERT INTO notification_digest_items
            (person_id, recipient_email, template_id, template_slug, event_trigger,
             source_subject, source_body_text, source_body_html, context_json, digest_date)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        (int)$person['id'],
        $person['email'],
        $template['id'] ?? null,
        $template['slug'],
        $template['event_trigger'],
        $subject,
        $bodyText,
        $bodyHtml,
        json_encode($context),
        date('Y-m-d'),
    ]);

    return (int)$db->lastInsertId();
}

/**
 * Render the HTML and plain-text bodies for a person's digest.
 *
 * @param array<int, array<string, mixed>> $items digest item rows, all for one person
 * @return array{html: string, text: string, item_count: int}
 */
function renderDigestBodies(array $items): array
{
    $groups = [];
    foreach ($items as $item) {
        $event = $item['event_trigger'];
        $groups[$event][] = $item;
    }

    $htmlParts = [];
    $textParts = [];

    foreach ($groups as $event => $groupItems) {
        $label = digestEventGroupLabel($event);
        $count = count($groupItems);

        $htmlParts[] = '<h3>' . htmlspecialchars($label) . ' (' . $count . ')</h3><ul>';
        $textParts[] = "$label ($count)";

        foreach ($groupItems as $item) {
            $ctx = json_decode($item['context_json'] ?? '', true) ?: [];
            $link = $ctx['view_url']
                ?? $ctx['course_url']
                ?? $ctx['admin_url']
                ?? $ctx['review_url']
                ?? $ctx['schedule_url']
                ?? $ctx['profile_url']
                ?? '';
            $subject = $item['source_subject'];

            if ($link !== '') {
                $htmlParts[] = '<li><a href="' . htmlspecialchars($link) . '">'
                    . htmlspecialchars($subject) . '</a></li>';
                $textParts[] = "  - $subject ($link)";
            } else {
                $htmlParts[] = '<li>' . htmlspecialchars($subject) . '</li>';
                $textParts[] = "  - $subject";
            }
            if ($event === 'course.change.summary' && !empty($ctx['change_summary'])) {
                $htmlParts[] = '<li class="change-summary">' . nl2br(htmlspecialchars($ctx['change_summary'])) . '</li>';
                $textParts[] = $ctx['change_summary'];
            }
        }

        $htmlParts[] = '</ul>';
        $textParts[] = '';
    }

    return [
        'html' => implode("\n", $htmlParts),
        'text' => trim(implode("\n", $textParts)),
        'item_count' => count($items),
    ];
}

/**
 * Process pending digest items due on or before a given date, one email per person.
 *
 * Sweeps earlier dates as well as $digestDate itself. Items are stamped with the
 * date they were staged, but the processor only runs at one configured minute
 * per day, so anything staged after that minute belongs to a date that has
 * already had its run. Matching on the exact date alone stranded those items
 * permanently — a staged item has already been withheld from instant delivery,
 * so nothing else will ever send it.
 *
 * Future-dated items are left alone; they are not due yet.
 *
 * @return array{sent:int, skipped:int, failed:int, errors:array<int,string>}
 */
function processDailyDigests(PDO $db, string $digestDate, bool $dryRun = false): array
{
    $stats = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => []];
    // Flush due request summaries first, regardless of scheduler ordering at the digest minute.
    $bundles = processChangeNotificationBundles($db, null, $dryRun);
    $stats['errors'] = $bundles['errors'];
    $stats['failed'] = $bundles['failed'];

    $tpl = $db->prepare("SELECT * FROM email_templates WHERE slug = 'daily-notification-digest' LIMIT 1");
    $tpl->execute();
    $digestTemplate = $tpl->fetch();
    if (!$digestTemplate) {
        $stats['errors'][] = 'daily-notification-digest template not found';
        return $stats;
    }

    $personsStmt = $db->prepare("
        SELECT DISTINCT ndi.person_id, p.idir
        FROM notification_digest_items ndi
        JOIN people p ON p.id = ndi.person_id
        WHERE ndi.digest_date <= ? AND ndi.status = 'pending'
        ORDER BY p.idir
    ");
    $personsStmt->execute([$digestDate]);
    $persons = $personsStmt->fetchAll();

    foreach ($persons as $person) {
        $personId = (int)$person['person_id'];
        $idir = $person['idir'];

        $itemsStmt = $db->prepare("
            SELECT * FROM notification_digest_items
            WHERE person_id = ? AND digest_date <= ? AND status = 'pending'
            ORDER BY digest_date, event_trigger, id
        ");
        $itemsStmt->execute([$personId, $digestDate]);
        $items = $itemsStmt->fetchAll();
        if (!$items) {
            continue;
        }

        $recipientEmail = $items[0]['recipient_email'];
        $bodies = renderDigestBodies($items);

        $context = [
            'item_count'          => $bodies['item_count'],
            'plural_s'            => $bodies['item_count'] === 1 ? '' : 's',
            'digest_date_display' => date('F j, Y', strtotime($digestDate)),
            'digest_body'         => $bodies['html'],
            'profile_url'         => '/person_edit.php?idir=' . urlencode($idir),
        ];

        $subject  = renderTemplate($digestTemplate['subject'], $context);
        $bodyHtml = renderTemplate($digestTemplate['body_html'], $context);
        // Plain text uses the text body built by renderDigestBodies directly
        $textContext = $context;
        $textContext['digest_body'] = $bodies['text'];
        $bodyText = renderTemplate($digestTemplate['body_text'], $textContext);

        if ($dryRun) {
            $stats['sent']++;
            continue;
        }

        try {
            $db->beginTransaction();

            $queueId = queueEmail(
                $db,
                $recipientEmail,
                '',
                $subject,
                $bodyText,
                $bodyHtml,
                json_encode([
                    'event_trigger' => 'notifications.daily_digest',
                    'template_slug' => 'daily-notification-digest',
                    'person_id'     => $personId,
                    'item_ids'      => array_column($items, 'id'),
                ])
            );

            $ids = array_column($items, 'id');
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $update = $db->prepare("
                UPDATE notification_digest_items
                SET status = 'batched', email_queue_id = ?, batched_at = datetime('now','localtime')
                WHERE id IN ($placeholders)
            ");
            $update->execute(array_merge([$queueId], $ids));

            $db->commit();
            $stats['sent']++;
        } catch (\Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $stats['failed']++;
            $stats['errors'][] = "Person $idir: " . $e->getMessage();

            try {
                $ids = array_column($items, 'id');
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $mark = $db->prepare("
                    UPDATE notification_digest_items
                    SET status = 'failed', last_error = ?
                    WHERE id IN ($placeholders)
                ");
                $mark->execute(array_merge([substr($e->getMessage(), 0, 500)], $ids));
            } catch (\Exception $ignored) {
                // swallow — failure is already counted
            }
        }
    }

    return $stats;
}
