<?php

/**
 * Database-backed Session Handler
 *
 * Stores PHP sessions in the SQLite database instead of the filesystem.
 * This enables horizontal scaling (multiple pods/instances) since sessions
 * are shared via the database rather than local disk.
 *
 * Usage: require this file BEFORE session_start(). It registers the handler
 * automatically via session_set_save_handler().
 */

class DbSessionHandler implements SessionHandlerInterface
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    /**
     * Timestamps are stamped AND compared with PHP's clock (the app timezone
     * set in config.php). SQLite's datetime('now','localtime') follows the OS
     * timezone instead, and on a host where the two differ (UTC CI runners,
     * containers) mixing the clocks makes every session expire at birth.
     */
    public function read(string $id): string|false
    {
        $stmt = $this->db->prepare("SELECT data FROM sessions WHERE id = ? AND expires_at > ?");
        $stmt->execute([$id, date('Y-m-d H:i:s')]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $row['data'] : '';
    }

    public function write(string $id, string $data): bool
    {
        $lifetime = (int)ini_get('session.gc_maxlifetime');
        $now = date('Y-m-d H:i:s');
        $expires = date('Y-m-d H:i:s', time() + $lifetime);

        $stmt = $this->db->prepare("
            INSERT INTO sessions (id, data, expires_at, updated_at)
            VALUES (?, ?, ?, ?)
            ON CONFLICT(id) DO UPDATE SET
                data = excluded.data,
                expires_at = excluded.expires_at,
                updated_at = excluded.updated_at
        ");
        $stmt->execute([$id, $data, $expires, $now]);
        return true;
    }

    public function destroy(string $id): bool
    {
        $this->db->prepare("DELETE FROM sessions WHERE id = ?")->execute([$id]);
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        $stmt = $this->db->prepare("DELETE FROM sessions WHERE expires_at < ?");
        $stmt->execute([date('Y-m-d H:i:s')]);
        return $stmt->rowCount();
    }
}
