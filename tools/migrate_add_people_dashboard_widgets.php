<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: add people.dashboard_widgets and refresh the people audit triggers (#264).
 *
 * Stores each person's dashboard layout as a `slug:width` CSV in display order
 * (see includes/dashboard_widgets.php). NULL = never customized, which renders
 * the default layout, so existing rows need no backfill — the column is
 * nullable and every pre-#264 person correctly reads as "not customized".
 *
 * The three people audit triggers carry explicit json_object() column lists, so
 * a new column is silently omitted from the audit trail until they are
 * recreated (CLAUDE.md).
 *
 * The trigger bodies are EXTRACTED FROM database/schema.sql rather than retyped
 * here. That is a deliberate departure from tools/migrate_update_audit_triggers.php,
 * which retypes them — retyping ~30-column lists by hand is precisely how audit
 * gaps get introduced, and it means the migration can drift from the canonical
 * schema without anything failing loudly. It is the same principle
 * migrate_add_people_role_level_check.php applies when it replays triggers
 * captured from sqlite_master verbatim; the only difference is the source, which
 * must be schema.sql here because these triggers are the thing being changed.
 *
 * Idempotent. Safe to re-run: the column add is guarded, the triggers are
 * dropped and recreated unconditionally.
 *
 * Run once:  php tools/migrate_add_people_dashboard_widgets.php
 */

require_once __DIR__ . '/../includes/config.php';

const DASHBOARD_WIDGETS_DDL = 'dashboard_widgets TEXT';

/**
 * Pull the three `CREATE TRIGGER audit_people_* ... END;` statements out of the
 * canonical schema. Throws rather than guessing — a silent miss here is an
 * audit gap, which is the failure mode this whole approach exists to prevent.
 *
 * @return array<string, string> trigger name => full CREATE statement
 */
function extractPeopleAuditTriggers(string $schemaPath): array
{
    $sql = @file_get_contents($schemaPath);
    if ($sql === false) {
        throw new RuntimeException("Cannot read canonical schema at $schemaPath");
    }

    $matched = preg_match_all(
        '/^CREATE TRIGGER (audit_people_(?:ins|upd|del))\b.*?^END;/ms',
        $sql,
        $matches,
        PREG_SET_ORDER
    );
    if ($matched === false) {
        throw new RuntimeException('Trigger extraction failed while scanning the schema');
    }

    $triggers = [];
    foreach ($matches as $m) {
        $triggers[$m[1]] = $m[0];
    }

    $expected = ['audit_people_ins', 'audit_people_upd', 'audit_people_del'];
    $missing = array_diff($expected, array_keys($triggers));
    if ($missing !== []) {
        throw new RuntimeException(
            'Could not extract these triggers from schema.sql: ' . implode(', ', $missing)
        );
    }

    // Every list must mention the new column, or we would recreate the triggers
    // with the same gap the migration is meant to close.
    foreach ($triggers as $name => $body) {
        if (!str_contains($body, 'dashboard_widgets')) {
            throw new RuntimeException(
                "$name in schema.sql does not reference dashboard_widgets — "
                . 'update the json_object() column lists before running this migration.'
            );
        }
    }

    return $triggers;
}

// Guard the require-for-tests path: including this file must not run the migration.
if (!defined('DASHBOARD_WIDGETS_MIGRATION_LIB')) {
    $dbFile = DATABASE_PATH;
    if (!file_exists($dbFile)) {
        echo "Database not found at $dbFile\n";
        exit(1);
    }

    $db = new PDO("sqlite:$dbFile");
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // The audit triggers call these; without them the DROP/CREATE is fine but any
    // subsequent write in this process would fail.
    $db->sqliteCreateFunction('audit_actor', fn () => 'cli', 0);
    $db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
    $db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
        if ($oldJson === null || $newJson === null) {
            return null;
        }
        $old = json_decode($oldJson, true) ?? [];
        $new = json_decode($newJson, true) ?? [];
        $diff = [];
        foreach ($old as $key => $val) {
            $newVal = $new[$key] ?? null;
            if ((string)($val ?? '') !== (string)($newVal ?? '')) {
                $diff[$key] = ['old' => $val, 'new' => $newVal];
            }
        }
        foreach ($new as $key => $val) {
            if (!array_key_exists($key, $old)) {
                $diff[$key] = ['old' => null, 'new' => $val];
            }
        }
        return $diff ? json_encode($diff) : null;
    }, 2);

    // Read the canonical triggers BEFORE touching the database, so a schema
    // problem aborts without leaving the triggers dropped.
    $triggers = extractPeopleAuditTriggers(__DIR__ . '/../database/schema.sql');

    $columns = array_column($db->query('PRAGMA table_info(people)')->fetchAll(PDO::FETCH_ASSOC), 'name');

    $db->beginTransaction();
    try {
        if (in_array('dashboard_widgets', $columns, true)) {
            echo "people.dashboard_widgets already exists — skipping column add.\n";
        } else {
            $db->exec('ALTER TABLE people ADD COLUMN ' . DASHBOARD_WIDGETS_DDL);
            echo "Added people.dashboard_widgets.\n";
        }

        foreach ($triggers as $name => $body) {
            $db->exec("DROP TRIGGER IF EXISTS $name");
            $db->exec($body);
            echo "Recreated $name from schema.sql.\n";
        }

        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        echo 'Migration failed, rolled back: ' . $e->getMessage() . "\n";
        exit(1);
    }

    echo "\nDone. people.dashboard_widgets is live and the audit triggers cover it.\n";
}
