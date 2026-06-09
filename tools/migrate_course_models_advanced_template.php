<?php

require_once __DIR__ . '/../includes/runtime_guard.php';

/**
 * Migration: point the `advanced` course model at its own repo template.
 *
 * Phase B shipped the Advanced / Requirements model reusing the `simple`
 * template set (`repo_template = 'simple'`). Phase C gives Advanced its own
 * starter template under includes/course_templates/advanced/, so existing
 * databases need the lookup row repointed.
 *
 * Idempotent and conservative: it only flips the row that still carries the old
 * `simple` default, so a fresh DB (already `advanced`) or an admin-customised
 * value is left untouched.
 *
 * Run once:  php tools/migrate_course_models_advanced_template.php
 *
 * The core is exposed as runAdvancedTemplateMigration() for unit testing.
 */

/**
 * Repoint the advanced model's template on an open connection.
 *
 * @return string[] Human-readable progress notes
 */
function runAdvancedTemplateMigration(PDO $db): array
{
    $current = $db->query("SELECT repo_template FROM course_models WHERE slug = 'advanced'")->fetchColumn();

    if ($current === false) {
        return ["No 'advanced' course model present; nothing to do."];
    }
    if ($current === 'advanced') {
        return ["'advanced' model already points at its own template; left as-is."];
    }
    if ($current !== 'simple') {
        return ["'advanced' model has a customised template ('{$current}'); left as-is."];
    }

    $db->exec("UPDATE course_models SET repo_template = 'advanced' WHERE slug = 'advanced' AND repo_template = 'simple'");
    return ["Repointed the 'advanced' model from the 'simple' template to its own 'advanced' template."];
}

// ── CLI entrypoint ──────────────────────────────────────────────────────────
if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0]) && realpath($_SERVER['argv'][0]) === realpath(__FILE__)) {
    enforceCliOnly();
    require_once __DIR__ . '/../includes/config.php';

    $dbFile = DATABASE_PATH;
    if (!file_exists($dbFile)) {
        fwrite(STDERR, "Database not found at {$dbFile}\n");
        exit(1);
    }

    $db = new PDO("sqlite:{$dbFile}");
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    // course_models carries audit triggers; register the UDFs they use so the
    // UPDATE does not fail with "no such function".
    $db->sqliteCreateFunction('audit_actor', static fn() => 'migration', 0);
    $db->sqliteCreateFunction('audit_ip', static fn() => 'cli', 0);
    $db->sqliteCreateFunction('audit_diff', static function (?string $o, ?string $n): ?string {
        return ($o === null || $n === null) ? null : ($o === $n ? null : json_encode(['old' => $o, 'new' => $n]));
    }, 2);

    try {
        foreach (runAdvancedTemplateMigration($db) as $line) {
            echo "  {$line}\n";
        }
        echo "\nMigration complete.\n";
    } catch (Throwable $e) {
        fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
