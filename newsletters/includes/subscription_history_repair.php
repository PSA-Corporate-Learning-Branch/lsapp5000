<?php

/**
 * Find provable no-op CHEFS history entries by replaying recorded membership changes.
 * Keep the first event when the earlier state is unknown, and keep all non-sync history.
 *
 * @return list<int>
 */
function findRedundantNewsletterHistory(PDO $db, ?int $newsletterId = null): array
{
    $sql = 'SELECT id, newsletter_id, email, action, raw_data FROM subscription_history';
    if ($newsletterId !== null) {
        $sql .= ' WHERE newsletter_id = ?';
    }
    $sql .= ' ORDER BY newsletter_id, lower(email), timestamp, id';
    $stmt = $db->prepare($sql);
    $stmt->execute($newsletterId === null ? [] : [$newsletterId]);
    $states = [];
    $redundant = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (!in_array($row['action'], ['subscribe', 'unsubscribe', 'deleted'], true)) {
            continue;
        }
        $key = $row['newsletter_id'] . ':' . strtolower($row['email']);
        $active = $row['action'] === 'subscribe';
        $data = json_decode($row['raw_data'] ?? '', true);
        if (
            ($data['source'] ?? '') === 'chefs-sync'
            && in_array($row['action'], ['subscribe', 'unsubscribe'], true)
            && array_key_exists($key, $states)
            && $states[$key] === $active
        ) {
            $redundant[] = (int)$row['id'];
        }
        $states[$key] = $active;
    }
    return $redundant;
}

/** Archive proven no-op entries and remove them from activity in one locked transaction. */
function repairNewsletterHistory(PDO $db, ?int $newsletterId = null): int
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $ids = findRedundantNewsletterHistory($db, $newsletterId);
        $db->exec('CREATE TABLE IF NOT EXISTS newsletter_history_archive (
            id INTEGER PRIMARY KEY,
            email TEXT NOT NULL,
            newsletter_id INTEGER NOT NULL,
            action TEXT NOT NULL,
            timestamp TEXT,
            submission_id TEXT,
            raw_data TEXT,
            archived_at TEXT NOT NULL,
            reason TEXT NOT NULL,
            FOREIGN KEY (newsletter_id) REFERENCES newsletters(id) ON DELETE CASCADE
        )');
        $archive = $db->prepare('INSERT INTO newsletter_history_archive
            (id, email, newsletter_id, action, timestamp, submission_id, raw_data, archived_at, reason)
            SELECT id, email, newsletter_id, action, timestamp, submission_id, raw_data, ?, ?
            FROM subscription_history WHERE id = ?');
        $delete = $db->prepare('DELETE FROM subscription_history WHERE id = ?');
        $now = date('Y-m-d H:i:s');
        foreach ($ids as $id) {
            $archive->execute([$now, 'Redundant CHEFS event: recorded membership state did not change (#435).', $id]);
            $delete->execute([$id]);
        }
        $db->exec('COMMIT');
        return count($ids);
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}
