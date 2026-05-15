<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * One-off backfill: pins whose page_path was stored with a trailing slash
 * (e.g. `/`, `/course-changes/`, `/partners/`) now normalize to the explicit
 * `index.php` form. Without this update, pin lookups split between the two
 * forms depending on whether the user arrived via "Dashboard"-style links
 * (.../index.php) or directory-style links (.../).
 *
 * Idempotent — re-running is a no-op once all directory-form paths have
 * already been rewritten. Multiple threads can share a page_path (no unique
 * constraint), so merging collisions onto the same path is intentional.
 *
 * Usage:
 *   php tools/backfill_page_feedback_directory_paths.php
 *   php tools/backfill_page_feedback_directory_paths.php --dry-run
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

function backfillPageFeedbackDirectoryPaths(PDO $db, bool $dryRun = false): array
{
    $rows = $db->query("
        SELECT id, page_path
        FROM page_feedback_threads
        WHERE page_path LIKE '%/'
        ORDER BY id
    ")->fetchAll(PDO::FETCH_ASSOC);

    $update = $db->prepare("UPDATE page_feedback_threads SET page_path = :new WHERE id = :id");
    $updated = 0;

    foreach ($rows as $row) {
        $newPath = $row['page_path'] . 'index.php';
        if (!$dryRun) {
            $update->execute([':new' => $newPath, ':id' => (int)$row['id']]);
        }
        $updated++;
    }

    return [
        'examined' => count($rows),
        'updated' => $updated,
    ];
}

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    $dryRun = in_array('--dry-run', $argv ?? [], true);

    $dbFile = DATABASE_PATH;
    if (!file_exists($dbFile)) {
        fwrite(STDERR, "Database not found at $dbFile\n");
        exit(1);
    }

    $db = new PDO('sqlite:' . $dbFile);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->sqliteCreateFunction('audit_actor', fn () => 'cli:backfill_page_feedback_directory_paths', 0);
    $db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
    $db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
        if ($oldJson === null && $newJson === null) {
            return null;
        }
        $old = $oldJson !== null ? json_decode($oldJson, true) : [];
        $new = $newJson !== null ? json_decode($newJson, true) : [];
        $diff = [];
        foreach ($new ?? [] as $k => $v) {
            if (!array_key_exists($k, $old ?? []) || ($old[$k] ?? null) !== $v) {
                $diff[$k] = ['old' => $old[$k] ?? null, 'new' => $v];
            }
        }
        return $diff ? json_encode($diff) : null;
    }, 2);

    $db->beginTransaction();
    try {
        $result = backfillPageFeedbackDirectoryPaths($db, $dryRun);
        if ($dryRun) {
            $db->rollBack();
        } else {
            $db->commit();
        }
    } catch (Throwable $e) {
        $db->rollBack();
        fwrite(STDERR, "Failed: " . $e->getMessage() . "\n");
        exit(1);
    }

    $tag = $dryRun ? '[dry-run] ' : '';
    echo $tag . "Examined: " . $result['examined'] . "\n";
    echo $tag . "Updated:  " . $result['updated'] . "\n";
}
