<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * One-off backfill: re-scope existing pins on /documentation/github-doc.php
 * onto their actual doc page.
 *
 * Before this fix, all documentation pins normalized to the same page_path
 * (`/documentation/github-doc.php`) because `?path=docs/foo.md` was stripped.
 * This script reads each affected thread's `page_url` (which still has the
 * original ?path=...), extracts and validates the doc path, and updates
 * `page_path` to the new scoped form.
 *
 * Idempotent — already-scoped rows are skipped, invalid/missing paths are
 * left alone and reported.
 *
 * Usage:
 *   php tools/backfill_page_feedback_doc_paths.php
 *   php tools/backfill_page_feedback_doc_paths.php --dry-run
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/page_feedback_service.php';

function backfillPageFeedbackDocPaths(PDO $db, bool $dryRun = false): array
{
    $stmt = $db->query("
        SELECT id, page_url, page_path
        FROM page_feedback_threads
        WHERE page_path = '/documentation/github-doc.php'
        ORDER BY id
    ");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $updated = 0;
    $skipped = 0;
    $unrecoverable = [];

    $update = $db->prepare("
        UPDATE page_feedback_threads
        SET page_path = :page_path
        WHERE id = :id AND page_path = '/documentation/github-doc.php'
    ");

    foreach ($rows as $row) {
        $docPath = pageFeedbackDocPathValue((string)$row['page_url']);
        if ($docPath === null) {
            $unrecoverable[] = ['id' => (int)$row['id'], 'page_url' => $row['page_url']];
            $skipped++;
            continue;
        }

        $newPath = '/documentation/github-doc.php?path=' . $docPath;
        if (!$dryRun) {
            $update->execute([':page_path' => $newPath, ':id' => (int)$row['id']]);
        }
        $updated++;
    }

    return [
        'examined' => count($rows),
        'updated' => $updated,
        'skipped' => $skipped,
        'unrecoverable' => $unrecoverable,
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
    $db->sqliteCreateFunction('audit_actor', fn () => 'cli:backfill_page_feedback_doc_paths', 0);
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
        $result = backfillPageFeedbackDocPaths($db, $dryRun);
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
    echo $tag . "Examined:      " . $result['examined'] . "\n";
    echo $tag . "Updated:       " . $result['updated'] . "\n";
    echo $tag . "Skipped:       " . $result['skipped'] . "\n";

    if (!empty($result['unrecoverable'])) {
        echo "\nThreads with unrecoverable page_url (left as-is):\n";
        foreach ($result['unrecoverable'] as $row) {
            echo sprintf("  id=%d  page_url=%s\n", $row['id'], $row['page_url']);
        }
    }
}
