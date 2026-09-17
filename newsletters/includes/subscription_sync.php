<?php

/** CHEFS export processing, separate from HTTP so retries and ordering are testable. */
function normalizeNewsletterSubmission(array $row, string $formId): ?array
{
    $metadata = is_array($row['form'] ?? null) ? $row['form'] : $row;
    $email = $row['email'] ?? $row['emailAddress'] ?? '';
    $action = $row['action'] ?? $row['subscriptionAction'] ?? 'subscribe';
    if (!is_string($email) || !is_string($action)) {
        return null;
    }
    $email = strtolower(trim($email));
    $action = strtolower(trim($action));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($action, ['subscribe', 'unsubscribe'], true)) {
        return null;
    }
    $id = $metadata['confirmationId'] ?? $metadata['submissionId'] ?? '';
    if (!is_string($id)) {
        return null;
    }
    $id = trim($id);
    $date = $metadata['submittedAt'] ?? $metadata['createdAt'] ?? null;
    $submittedAt = null;
    if ($date !== null && $date !== '') {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}/', $date)) {
            return null;
        }
        try {
            $parsed = new DateTimeImmutable($date);
            if (DateTimeImmutable::getLastErrors() !== false) {
                return null;
            }
            $submittedAt = $parsed->getTimestamp();
        } catch (Exception $e) {
            return null;
        }
    }
    // No-ID legacy exports still get a deterministic key, never a shared "api-sync" ID.
    $key = hash('sha256', json_encode([$formId, $id ?: [$email, $action, $submittedAt]], JSON_THROW_ON_ERROR));
    return compact('email', 'action', 'id', 'submittedAt', 'key');
}

/** Record consumed inputs independently of activity: a no-op must also stay consumed. */
function ensureNewsletterSyncSchema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS newsletter_sync_submissions (
        newsletter_id INTEGER NOT NULL,
        submission_key TEXT NOT NULL,
        email TEXT NOT NULL,
        submitted_at INTEGER,
        processed_at TEXT NOT NULL,
        applied INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (newsletter_id, submission_key),
        FOREIGN KEY (newsletter_id) REFERENCES newsletters(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_newsletter_sync_email
        ON newsletter_sync_submissions(newsletter_id, email, submitted_at)');
}

/**
 * Consume an export atomically. Only actual active/inactive transitions enter activity history.
 * Undated inputs may add a new address, but cannot override an existing subscription or deletion.
 *
 * @return array{processed: int, subscribed: int, unsubscribed: int, skipped: int}
 */
function syncNewsletterSubmissions(PDO $db, int $newsletterId, string $formId, array $submissions): array
{
    if (!array_is_list($submissions)) {
        throw new InvalidArgumentException('Invalid API response: expected a list of submissions.');
    }
    $now = date('Y-m-d H:i:s');
    $nowEpoch = time();
    $result = ['processed' => 0, 'subscribed' => 0, 'unsubscribed' => 0, 'skipped' => 0];
    $events = [];
    foreach ($submissions as $row) {
        $event = is_array($row) ? normalizeNewsletterSubmission($row, $formId) : null;
        if ($event === null || ($event['submittedAt'] !== null && $event['submittedAt'] > $nowEpoch)) {
            $result['skipped']++;
            continue;
        }
        $events[] = $event;
    }
    // Export order is not a chronology guarantee. For tied dates, unsubscribe wins.
    usort($events, static fn(array $a, array $b): int =>
        [$a['submittedAt'] ?? 0, $a['action'], $a['key']] <=> [$b['submittedAt'] ?? 0, $b['action'], $b['key']]);

    $db->exec('BEGIN IMMEDIATE');
    try {
        ensureNewsletterSyncSchema($db);
        $consume = $db->prepare('INSERT OR IGNORE INTO newsletter_sync_submissions
            (newsletter_id, submission_key, email, submitted_at, processed_at) VALUES (?, ?, ?, ?, ?)');
        $lookup = $db->prepare('SELECT * FROM subscriptions WHERE newsletter_id = ? AND email = ?');
        $historySql = 'SELECT * FROM subscription_history WHERE newsletter_id = ? AND lower(email) = ?';
        $hasArchive = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'newsletter_history_archive'")->fetchColumn();
        if ($hasArchive) {
            // Repair must not erase evidence that an old input was already consumed.
            $historySql .= ' UNION ALL SELECT id, email, newsletter_id, action, timestamp, submission_id, raw_data
                FROM newsletter_history_archive WHERE newsletter_id = ? AND lower(email) = ?';
        }
        $historyLookup = $db->prepare($historySql . ' ORDER BY timestamp, id');
        $latestInput = $db->prepare('SELECT MAX(submitted_at) FROM newsletter_sync_submissions
            WHERE newsletter_id = ? AND email = ?');
        $lastApplied = $db->prepare('SELECT submitted_at, processed_at FROM newsletter_sync_submissions
            WHERE newsletter_id = ? AND email = ? AND applied = 1
            ORDER BY processed_at DESC, submitted_at DESC LIMIT 1');
        $markApplied = $db->prepare('UPDATE newsletter_sync_submissions SET applied = 1
            WHERE newsletter_id = ? AND submission_key = ?');
        $advanced = [];
        $barriers = [];
        $legacy = [];
        foreach ($events as $event) {
            ['email' => $email, 'action' => $action, 'submittedAt' => $submittedAt] = $event;
            $result['processed']++;
            $lookup->execute([$newsletterId, $email]);
            $existing = $lookup->fetch(PDO::FETCH_ASSOC);
            if (!array_key_exists($email, $barriers)) {
                $barrier = $existing ? strtotime($existing['updated_at'] ?? '') : false;
                $lastApplied->execute([$newsletterId, $email]);
                $previousInput = $lastApplied->fetch(PDO::FETCH_ASSOC);
                if ($existing && $previousInput && $previousInput['processed_at'] === $existing['updated_at']) {
                    $barrier = $previousInput['submitted_at'] ?? $barrier;
                }
                $historyLookup->execute($hasArchive ? [$newsletterId, $email, $newsletterId, $email] : [$newsletterId, $email]);
                $history = $historyLookup->fetchAll(PDO::FETCH_ASSOC);
                $legacy[$email] = [];
                foreach ($history as $entry) {
                    $data = json_decode($entry['raw_data'] ?? '', true);
                    if (($data['source'] ?? '') === 'chefs-sync') {
                        $legacy[$email][] = $entry;
                    } elseif (in_array($entry['action'], ['subscribe', 'unsubscribe', 'deleted', 'reconfirm'], true)) {
                        $barrier = max($barrier ?: 0, strtotime($entry['timestamp']) ?: 0);
                    }
                }
                $latestInput->execute([$newsletterId, $email]);
                $barriers[$email] = max($barrier ?: 0, (int)$latestInput->fetchColumn());
            }
            $consume->execute([$newsletterId, $event['key'], $email, $submittedAt, $now]);
            if ($consume->rowCount() === 0) {
                $result['skipped']++;
                continue;
            }
            $alreadyImported = false;
            foreach ($legacy[$email] as $entry) {
                if ($entry['action'] !== $action) {
                    continue;
                }
                if ($event['id'] !== '' && $entry['submission_id'] === $event['id']) {
                    $alreadyImported = true;
                } elseif ($entry['submission_id'] === 'api-sync' && ($submittedAt === null || $submittedAt <= strtotime($entry['timestamp']))) {
                    // The old importer discarded nested CHEFS IDs. Conservatively consume its old inputs.
                    $alreadyImported = true;
                }
            }
            $barrier = $barriers[$email];
            if ($alreadyImported || ($submittedAt === null && ($existing || $barrier)) || ($submittedAt !== null && $submittedAt < $barrier)) {
                $result['skipped']++;
                continue;
            }
            // At equal timestamps, never undo a local action or re-subscribe after an unsubscribe.
            if ($submittedAt !== null && $submittedAt === $barrier && (!isset($advanced[$email]) || $action === 'subscribe')) {
                $result['skipped']++;
                continue;
            }
            $barriers[$email] = $submittedAt ?? $nowEpoch;
            $advanced[$email] = true;
            $wasActive = $existing && $existing['status'] === 'active';
            $willBeActive = $action === 'subscribe';
            if (!$existing) {
                // An initial unsubscribe is a tombstone, not a removal from an active list.
                $db->prepare('INSERT INTO subscriptions
                    (email, newsletter_id, status, source, confirmed_at, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([
                        $email, $newsletterId, $willBeActive ? 'active' : 'unsubscribed', 'form',
                        $willBeActive ? $now : null, $now, $now,
                    ]);
            } elseif ($wasActive !== $willBeActive) {
                if ($willBeActive) {
                    $db->prepare("UPDATE subscriptions SET status = 'active', confirmed_at = ?,
                        reconfirm_stage = 0, reconfirm_token = NULL, reconfirm_token_created_at = NULL, updated_at = ?
                        WHERE newsletter_id = ? AND email = ?")->execute([$now, $now, $newsletterId, $email]);
                } else {
                    $db->prepare("UPDATE subscriptions SET status = 'unsubscribed', updated_at = ?
                        WHERE newsletter_id = ? AND email = ?")->execute([$now, $newsletterId, $email]);
                }
            }
            if (!$existing || $wasActive !== $willBeActive) {
                $markApplied->execute([$newsletterId, $event['key']]);
            }
            if ($wasActive !== $willBeActive) {
                $db->prepare('INSERT INTO subscription_history
                    (email, newsletter_id, action, timestamp, submission_id, raw_data) VALUES (?, ?, ?, ?, ?, ?)')->execute([
                        $email, $newsletterId, $action, $now, $event['id'] ?: $event['key'],
                        json_encode(['source' => 'chefs-sync', 'submitted_at' => $submittedAt], JSON_THROW_ON_ERROR),
                    ]);
                $result[$willBeActive ? 'subscribed' : 'unsubscribed']++;
            }
        }
        $db->prepare("INSERT INTO last_sync (newsletter_id, last_sync_timestamp, sync_type, records_processed, created_at)
            VALUES (?, ?, 'submissions', ?, ?)")->execute([$newsletterId, $now, $result['processed'], $now]);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
    return $result;
}
