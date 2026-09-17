<?php

/** Fixed ten-minute summaries for course change requests (#481). */
function ensureChangeNotificationSchema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS change_notification_bundles (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        changeid TEXT NOT NULL,
        recipient_email TEXT NOT NULL COLLATE NOCASE,
        person_id INTEGER,
        window_start INTEGER NOT NULL,
        due_at INTEGER NOT NULL,
        payload_json TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending', 'queued', 'digest', 'skipped')),
        email_queue_id INTEGER,
        digest_item_id INTEGER,
        last_error TEXT,
        UNIQUE(changeid, recipient_email, window_start)
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_change_notification_due ON change_notification_bundles(status, due_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_change_notification_recipient
        ON change_notification_bundles(changeid, recipient_email, status, due_at)');
}

function isChangeNotificationEvent(string $event): bool
{
    return in_array($event, [
        'course.change.created', 'course.change.created.stakeholder', 'course.change.assigned',
        'course.change.comment', 'course.change.progress', 'course.change.closed', 'course.change.updated',
    ], true);
}

/**
 * Keep an already-notified person's pending summary current without adding new recipients.
 * This includes a submitter's own comment and later reassignment away from an earlier assignee.
 * @param array<string, mixed> $context
 */
function updatePendingChangeNotifications(PDO $db, string $event, array $context, int $now): void
{
    if (!$db->query("SELECT 1 FROM sqlite_master WHERE name = 'change_notification_bundles'")->fetchColumn()) {
        return;
    }
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->exec('BEGIN IMMEDIATE');
    }
    try {
        $select = $db->prepare("SELECT id, payload_json FROM change_notification_bundles
            WHERE changeid = ? AND status = 'pending' AND due_at > ?");
        $select->execute([$context['changeid'], $now]);
        $update = $db->prepare('UPDATE change_notification_bundles SET payload_json = ? WHERE id = ?');
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $payload = mergeChangeNotification(json_decode($row['payload_json'], true, 512, JSON_THROW_ON_ERROR), ['event_trigger' => $event], $context);
            $update->execute([json_encode($payload, JSON_THROW_ON_ERROR), $row['id']]);
        }
        if ($ownsTransaction) {
            $db->exec('COMMIT');
        }
    } catch (Throwable $e) {
        if ($ownsTransaction) {
            $db->exec('ROLLBACK');
        }
        throw $e;
    }
}

/**
 * Staging takes a SQLite write lock so concurrent roles/events cannot fork a window or lose updates.
 * Only fixed window_start/due_at values are persisted; later activity never extends the deadline.
 *
 * @param array<string, mixed> $template
 * @param array<string, mixed> $context
 */
function stageChangeNotification(PDO $db, array $template, array $context, string $email, int $now): int
{
    ensureChangeNotificationSchema($db);
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Invalid notification recipient.');
    }
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->exec('BEGIN IMMEDIATE');
    }
    try {
        $find = $db->prepare("SELECT * FROM change_notification_bundles
            WHERE changeid = ? AND recipient_email = ? AND status = 'pending' AND due_at > ?
            ORDER BY id DESC LIMIT 1");
        $find->execute([$context['changeid'], $email, $now]);
        $bundle = $find->fetch(PDO::FETCH_ASSOC);
        $payload = $bundle ? json_decode($bundle['payload_json'], true, 512, JSON_THROW_ON_ERROR) : [];
        $payload = mergeChangeNotification($payload, $template, $context);
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        if ($bundle) {
            $id = (int)$bundle['id'];
            $db->prepare('UPDATE change_notification_bundles SET payload_json = ? WHERE id = ?')->execute([$json, $id]);
        } else {
            $person = findActivePersonByEmail($db, $email);
            $db->prepare('INSERT INTO change_notification_bundles
                (changeid, recipient_email, person_id, window_start, due_at, payload_json) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$context['changeid'], $email, $person['id'] ?? null, $now, $now + 600, $json]);
            $id = (int)$db->lastInsertId();
        }
        if ($ownsTransaction) {
            $db->exec('COMMIT');
        }
        return $id;
    } catch (Throwable $e) {
        if ($ownsTransaction) {
            $db->exec('ROLLBACK');
        }
        throw $e;
    }
}

/**
 * Collapse role overlap and repeated field changes, retaining first and final values.
 * @param array<string, mixed> $payload
 * @param array<string, mixed> $template
 * @param array<string, mixed> $context
 * @return array<string, mixed>
 */
function mergeChangeNotification(array $payload, array $template, array $context): array
{
    $event = $template['event_trigger'];
    foreach (['course_name', 'category', 'scope', 'view_url', 'description_preview'] as $key) {
        if (isset($context[$key])) {
            $payload[$key] = $context[$key];
        }
    }
    if (str_starts_with($event, 'course.change.created')) {
        $payload['created'] = true;
        $payload['creator_name'] = $context['creator_name'] ?? '';
        $payload['description_preview'] = $context['description_preview'] ?? '';
        $payload['submitter_email'] = $context['submitter_email'] ?? '';
        $payload['assignee_name'] = $context['assignee_name'] ?? 'Unassigned';
        $payload['assignee_email'] = $context['assignee_email'] ?? '';
        $payload['progress'] = $context['progress'] ?? 'Not Started';
        $payload['urgent'] = !empty($context['urgent']);
    }
    // Assignment context describes the resulting assignment, not the recipient's old role.
    if ($event === 'course.change.assigned') {
        $context['changes']['assignee_name'] = [
            'from' => $context['previous_assignee_name'] ?? 'Unassigned',
            'to' => $context['assignee_name'] ?? 'Unassigned',
        ];
        $payload['assignee_email'] = $context['assignee_email'] ?? '';
    }
    if (in_array($event, ['course.change.progress', 'course.change.closed'], true)) {
        $context['changes']['progress'] = [
            'from' => $context['previous_progress'] ?? '',
            'to' => $context['progress'] ?? '',
        ];
    }
    foreach ($context['changes'] ?? [] as $field => $change) {
        $payload['changes'][$field] = [
            'from' => $payload['changes'][$field]['from'] ?? $change['from'],
            'to' => $change['to'],
        ];
        $payload[$field] = $change['to'];
    }
    if (isset($context['assignee_email']) && $event === 'course.change.updated') {
        $payload['assignee_email'] = $context['assignee_email'];
    }
    if (isset($context['comment_preview'])) {
        $key = (string)($context['comment_id'] ?? hash('sha256', json_encode($context, JSON_THROW_ON_ERROR)));
        $payload['comments'][$key] = [
            'author' => $context['commenter_name'] ?? '',
            'preview' => $context['comment_preview'],
        ];
    }
    return $payload;
}

/**
 * A semantic summary, not concatenated copies of the original template emails.
 * @param array<string, mixed> $payload
 * @return array{subject: string, text: string, html: string}
 */
function renderChangeNotification(array $payload, string $recipient): array
{
    $isCreator = strcasecmp(trim($payload['submitter_email'] ?? ''), trim($recipient)) === 0;
    $isAssignee = strcasecmp(trim($payload['assignee_email'] ?? ''), trim($recipient)) === 0;
    $title = !empty($payload['created'])
        ? ($isCreator ? 'Your change request was created' : 'New change request')
        : 'Change request updated';
    $subject = $title . ' — ' . ($payload['course_name'] ?? 'Course');
    $lines = [];
    $fieldChanged = static fn(string $field): bool => isset($payload['changes'][$field])
        && (string)$payload['changes'][$field]['from'] !== (string)$payload['changes'][$field]['to'];
    if (isset($payload['assignee_name'])) {
        $lines[] = $isAssignee ? 'Assigned to you.' : 'Assigned to: ' . $payload['assignee_name'];
    }
    if (isset($payload['urgent']) && !$fieldChanged('urgent')) {
        $lines[] = 'Priority: ' . ($payload['urgent'] ? 'Urgent' : 'Normal');
    }
    if (isset($payload['progress']) && !$fieldChanged('progress')) {
        $lines[] = 'Status: ' . $payload['progress'];
    }
    $labels = [
        'assignee_name' => 'Assignment', 'urgent' => 'Priority', 'progress' => 'Status',
        'scope' => 'Scope', 'category' => 'Category', 'approval_status' => 'Approval',
        'description' => 'Description', 'crm_ticket_reference' => 'CRM ticket',
    ];
    foreach ($payload['changes'] ?? [] as $field => $change) {
        if ((string)$change['from'] === (string)$change['to']) {
            continue;
        }
        $label = $labels[$field] ?? ucfirst(str_replace('_', ' ', $field));
        if ($field === 'description') {
            $lines[] = 'Description updated.';
        } else {
            $from = $field === 'urgent' ? ($change['from'] ? 'Urgent' : 'Normal') : (string)$change['from'];
            $to = $field === 'urgent' ? ($change['to'] ? 'Urgent' : 'Normal') : (string)$change['to'];
            $lines[] = $from === '' ? "$label: $to" : "$label: $from → $to";
        }
    }
    if (!empty($payload['created']) && !empty($payload['description_preview'])) {
        $lines[] = $payload['description_preview'];
    }
    $comments = $payload['comments'] ?? [];
    if ($comments) {
        $lines[] = count($comments) . (count($comments) === 1 ? ' comment added.' : ' comments added.');
        foreach ($comments as $comment) {
            $lines[] = $comment['author'] . ': ' . $comment['preview'];
        }
    }
    $url = $payload['view_url'] ?? '';
    $html = '<h2>' . htmlspecialchars($title) . '</h2><p>' . htmlspecialchars($payload['course_name'] ?? '') . '</p><ul>';
    foreach ($lines as $line) {
        $html .= '<li>' . htmlspecialchars($line) . '</li>';
    }
    $html .= '</ul>';
    if (preg_match('#^https?://#i', $url)) {
        $html .= '<p><a href="' . htmlspecialchars($url) . '">View request</a></p>';
    }
    return ['subject' => $subject, 'text' => $subject . "\n\n" . implode("\n", $lines) . "\n\nView request: " . $url, 'html' => $html];
}

/**
 * Transfer due summaries to the existing queue or daily digest, atomically and once only.
 * Failures stay pending for the next scheduled run. Dry runs do not create schema or write rows.
 * @return array{queued: int, digest: int, skipped: int, failed: int, errors: list<string>}
 */
function processChangeNotificationBundles(PDO $db, ?int $now = null, bool $dryRun = false): array
{
    $now ??= time();
    $stats = ['queued' => 0, 'digest' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => []];
    if (!$db->query("SELECT 1 FROM sqlite_master WHERE name = 'change_notification_bundles'")->fetchColumn()) {
        return $stats;
    }
    $select = $db->prepare("SELECT id FROM change_notification_bundles WHERE status = 'pending' AND due_at <= ? ORDER BY id LIMIT 500");
    $select->execute([$now]);
    foreach ($select->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $locked = false;
        try {
            if (!$dryRun) {
                $db->exec('BEGIN IMMEDIATE');
                $locked = true;
            }
            $find = $db->prepare("SELECT * FROM change_notification_bundles WHERE id = ? AND status = 'pending'");
            $find->execute([$id]);
            $bundle = $find->fetch(PDO::FETCH_ASSOC);
            if (!$bundle) {
                if ($locked) {
                    $db->exec('COMMIT');
                }
                continue;
            }
            $person = null;
            if ($bundle['person_id'] !== null) {
                $lookup = $db->prepare("SELECT * FROM people WHERE id = ? AND status = 'Active' AND is_external = 0 AND lower(email) = ?");
                $lookup->execute([$bundle['person_id'], $bundle['recipient_email']]);
                $person = $lookup->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            $request = $db->prepare('SELECT 1 FROM courses_changes WHERE changeid = ?');
            $request->execute([$bundle['changeid']]);
            $status = !$request->fetchColumn() || ($bundle['person_id'] !== null && !$person)
                ? 'skipped' : (($person['email_notification_mode'] ?? '') === 'daily_digest' ? 'digest' : 'queued');
            $queueId = null;
            $digestId = null;
            if (!$dryRun && $status !== 'skipped') {
                $payload = json_decode($bundle['payload_json'], true, 512, JSON_THROW_ON_ERROR);
                $bodies = renderChangeNotification($payload, $bundle['recipient_email']);
                $context = ['changeid' => $bundle['changeid'], 'view_url' => $payload['view_url'] ?? '', 'bundle_id' => (int)$id];
                if ($status === 'digest') {
                    $digestId = stageDigestItem($db, $person, [
                        'slug' => 'course-change-bundle', 'event_trigger' => 'course.change.summary',
                    ], $bodies['subject'], $bodies['text'], $bodies['html'], $context + ['change_summary' => $bodies['text']]);
                } else {
                    $queueId = queueEmail($db, $bundle['recipient_email'], '', $bodies['subject'], $bodies['text'], $bodies['html'], json_encode($context));
                }
            }
            if (!$dryRun) {
                $db->prepare('UPDATE change_notification_bundles SET status = ?, email_queue_id = ?, digest_item_id = ?, last_error = NULL WHERE id = ?')
                    ->execute([$status, $queueId, $digestId, $id]);
                $db->exec('COMMIT');
                $locked = false;
            }
            $stats[$status]++;
        } catch (Throwable $e) {
            if ($locked) {
                $db->exec('ROLLBACK');
            }
            if (!$dryRun) {
                $db->prepare('UPDATE change_notification_bundles SET last_error = ? WHERE id = ?')->execute([mb_substr($e->getMessage(), 0, 500), $id]);
            }
            $stats['failed']++;
            $stats['errors'][] = 'Bundle ' . $id . ': ' . $e->getMessage();
        }
    }
    return $stats;
}
