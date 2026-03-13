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
