<?php

/**
 * Audit Service — database triggers handle all audit logging automatically.
 *
 * Triggers on every business table fire AFTER INSERT/UPDATE/DELETE and write
 * to the audit_log table. Actor and IP are resolved at trigger-fire time via
 * custom SQLite functions registered in db_connection.php:
 *
 *   audit_actor()  — returns the authenticated IDIR, 'cli', or 'anonymous'
 *   audit_ip()     — returns REMOTE_ADDR or 'cli'
 *   audit_diff()   — computes a field-level diff between OLD and NEW row JSON
 *
 * No application code is required to log audit events. Adding a new table
 * only requires adding three triggers (INSERT/UPDATE/DELETE) in the schema.
 *
 * PostgreSQL migration path:
 *   - audit_actor()  → current_setting('app.current_user', true)
 *   - audit_ip()     → current_setting('app.client_ip', true)
 *   - audit_diff()   → hstore(NEW) - hstore(OLD) or jsonb diff
 *   - Per-table triggers → single generic trigger function + EXECUTE FUNCTION
 *   - json_object()  → jsonb_build_object() or row_to_json()
 */

if (!function_exists('appAuditEvent')) {
    /**
     * Record an explicit application audit event for sensitive read/export actions.
     */
    function appAuditEvent(string $entityType, ?string $entityId, string $action, array $context = []): void
    {
        global $db;

        if (!isset($db) || !($db instanceof PDO)) {
            return;
        }

        $actor = function_exists('getAuthenticatedUser') ? (getAuthenticatedUser() ?: 'anonymous') : 'system';
        $ipAddress = $_SERVER['REMOTE_ADDR'] ?? ((php_sapi_name() === 'cli') ? 'cli' : 'unknown');

        try {
            $stmt = $db->prepare("
                INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
                VALUES (:event_type, :entity_type, :entity_id, :action, :actor, :ip_address, :context_json)
            ");
            $stmt->execute([
                ':event_type' => 'access',
                ':entity_type' => $entityType,
                ':entity_id' => $entityId,
                ':action' => $action,
                ':actor' => $actor,
                ':ip_address' => $ipAddress,
                ':context_json' => $context ? json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            ]);
        } catch (Throwable $e) {
            app_log('error', 'Failed to write app audit event', ['error' => $e->getMessage()]);
        }
    }
}
