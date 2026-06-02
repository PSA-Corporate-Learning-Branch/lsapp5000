#!/usr/bin/env php
<?php

/**
 * Course Repo Conversion Diagnostic
 *
 * "Convert legacy content folder to GitHub repo" fails for some courses with a
 * generic "content folder could not be found" message, and the failure can't be
 * reproduced locally (the scan roots are production Windows shares). This tool
 * prints exactly why resolution fails for a given course or source/folder pair,
 * on the box where the worker actually runs.
 *
 * It is READ-ONLY: it inspects config + the filesystem and reports. It never
 * creates a job, touches GitHub, or writes to the database.
 *
 * Usage:
 *   php tools/diagnose_course_repo_conversion.php                 # list configured sources
 *   php tools/diagnose_course_repo_conversion.php --course=ABC123 # diagnose one course
 *   php tools/diagnose_course_repo_conversion.php --source=public --folder=SomeFolder
 *   php tools/diagnose_course_repo_conversion.php --course=ABC123 --jobs  # + recent job rows
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/course_repo_convert_service.php';

$options = getopt('', ['course:', 'source:', 'folder:', 'jobs']);
$showJobs = array_key_exists('jobs', $options);

/** Print the registry so a missing 'public' entry is obvious at a glance. */
function diagPrintSources(): void
{
    echo "Configured content sources (CONTENT_INVENTORY_SOURCES):\n";
    $keys = getContentInventorySourceKeys();
    if ($keys === []) {
        echo "  (none — CONTENT_INVENTORY_SOURCES is empty!)\n";
        return;
    }
    foreach ($keys as $key) {
        $cfg = getContentInventorySource($key);
        $scanRoot = (string)($cfg['scan_root'] ?? '');
        if ($scanRoot === '') {
            $state = 'NOT CONFIGURED (empty scan_root)';
        } elseif (realpath($scanRoot) === false) {
            $state = "UNREADABLE — realpath() failed for: {$scanRoot}";
        } else {
            $state = "ok — {$scanRoot}";
        }
        printf("  - %-12s %s\n", $key, $state);
    }
    echo "\n";
}

/** Print recent conversion job rows for a course (status + message). */
function diagPrintJobs(PDO $db, string $courseId): void
{
    $stmt = $db->prepare(
        "SELECT id, status, message, repo_url, requested_by, created_at, started_at, finished_at
         FROM course_repo_conversion_jobs WHERE course_id = ? ORDER BY id DESC LIMIT 10"
    );
    $stmt->execute([$courseId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo "Recent conversion jobs for {$courseId}:\n";
    if ($rows === []) {
        echo "  (none)\n\n";
        return;
    }
    foreach ($rows as $r) {
        printf("  #%-5s %-8s created=%s finished=%s\n", $r['id'], $r['status'], $r['created_at'] ?? '-', $r['finished_at'] ?? '-');
        if (($r['repo_url'] ?? '') !== '') {
            printf("         repo: %s\n", $r['repo_url']);
        }
        if (($r['message'] ?? '') !== '') {
            printf("         msg : %s\n", $r['message']);
        }
    }
    echo "\n";
}

/** Print a full diagnosis for one source/folder pair. */
function diagPrintFolder(string $source, string $folder): int
{
    $d = courseConvertDiagnoseFolder($source, $folder);
    echo "Diagnosis for source=\"{$source}\" folder=\"{$folder}\":\n";
    printf("  status     : %s\n", $d['status']);
    printf("  scan_root  : %s\n", $d['scan_root'] !== '' ? $d['scan_root'] : '(none)');
    printf("  candidate  : %s\n", $d['candidate'] !== '' ? $d['candidate'] : '(not built)');
    printf("  resolved   : %s\n", $d['path'] ?? '(unresolved)');
    printf("  message    : %s\n", $d['message']);
    echo "\n";
    return $d['status'] === 'ok' ? 0 : 1;
}

diagPrintSources();

$courseId = isset($options['course']) ? trim((string)$options['course']) : '';
$source = isset($options['source']) ? trim((string)$options['source']) : '';
$folder = isset($options['folder']) ? trim((string)$options['folder']) : '';

if ($courseId !== '') {
    $stmt = $db->prepare("SELECT course_name, legacy_content_folder, legacy_content_source, repository_url FROM courses WHERE course_id = ?");
    $stmt->execute([$courseId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        fwrite(STDERR, "Course \"{$courseId}\" not found.\n");
        exit(2);
    }
    echo "Course {$courseId}: " . (string)($row['course_name'] ?? '') . "\n";
    echo "  legacy_content_source : " . (string)($row['legacy_content_source'] ?? 'learning') . "\n";
    echo "  legacy_content_folder : " . (string)($row['legacy_content_folder'] ?? '(none)') . "\n";
    echo "  repository_url        : " . ((string)($row['repository_url'] ?? '') ?: '(none)') . "\n\n";

    if ($showJobs) {
        diagPrintJobs($db, $courseId);
    }

    $cFolder = trim((string)($row['legacy_content_folder'] ?? ''));
    if ($cFolder === '') {
        echo "This course has no legacy content folder — nothing to resolve.\n";
        exit(1);
    }
    exit(diagPrintFolder((string)($row['legacy_content_source'] ?? 'learning'), $cFolder));
}

if ($source !== '' && $folder !== '') {
    exit(diagPrintFolder($source, $folder));
}

echo "Pass --course=<id>, or --source=<key> --folder=<name>, to diagnose a specific folder.\n";
exit(0);
