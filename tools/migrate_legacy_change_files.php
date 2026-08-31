<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Copy legacy change-request attachments onto this server (#439).
 *
 * tools/import_change_requests.php imports attachment *references* — it inserts
 * courses_changes_files rows from the legacy JSON and never copies the bytes.
 * That was a known gap ("Future Enhancements: 1. File Migration: Copy actual
 * files to uploads directory if available", docs/archive/CHANGE_REQUEST_IMPORT_SUMMARY.md),
 * but nothing ever closed it, so every pre-cutover attachment renders as a link
 * that 404s. At the time of writing that is 73 rows across 63 change requests.
 *
 * The legacy filenames are already the on-disk names in the old app's file
 * store, so the copy is a straight name match — no fuzzy matching, no renaming.
 * Files that are already present are left alone, so the tool is idempotent and
 * safe to re-run after the legacy folder is refreshed.
 *
 * Dry run by default — it only writes with --apply.
 *
 *   php tools/migrate_legacy_change_files.php --source=/path/to/legacy/files
 *   php tools/migrate_legacy_change_files.php --source=/path/to/legacy/files --apply
 *
 * On the production server the source is the legacy app's
 * course-change/requests/files/ directory.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/course_change_file_service.php';

$apply = in_array('--apply', $argv, true);

$source = '';
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--source=')) {
        $source = substr($arg, strlen('--source='));
    }
}

if ($source === '') {
    fwrite(STDERR, "Usage: php tools/migrate_legacy_change_files.php --source=<legacy files dir> [--apply]\n");
    exit(1);
}

$sourceDir = realpath($source);
if ($sourceDir === false || !is_dir($sourceDir)) {
    fwrite(STDERR, "Source directory not found: $source\n");
    exit(1);
}
$sourceDir = rtrim($sourceDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

$targetDir = changeFileUploadsDir();

if (!$apply) {
    echo "DRY RUN — nothing will be written. Re-run with --apply to copy.\n\n";
}

echo "Source: $sourceDir\n";
echo "Target: $targetDir\n\n";

if ($apply && !is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
    fwrite(STDERR, "Could not create target directory: $targetDir\n");
    exit(1);
}

$rows = $db->query(
    'SELECT id, changeid, filename, original_filename
     FROM courses_changes_files
     ORDER BY changeid, id'
)->fetchAll(PDO::FETCH_ASSOC);

$stats = [
    'already_present' => 0, 'copied' => 0, 'would_copy' => 0,
    'missing' => 0, 'unsafe' => 0, 'failed' => 0, 'native_missing' => 0,
];
$missing = [];
$nativeMissing = [];
$referenced = [];

/**
 * True for a filename this app generated itself (changeFileStorageName's
 * "<changeid>_<16 hex>.<ext>"). Those live in the app's own uploads directory
 * and are never expected in the legacy store, so they must not be reported as
 * an actionable miss — but a native upload absent from BOTH places is a real
 * problem worth surfacing on its own.
 */
$isNativeUpload = static fn (string $name): bool
    => (bool) preg_match('/^.+_[0-9a-f]{16}\.[A-Za-z0-9]+$/', $name);

foreach ($rows as $row) {
    $filename = (string) $row['filename'];
    $referenced[$filename] = true;

    // The download endpoint only serves names matching this pattern, so a row
    // that fails it could not be downloaded even once the bytes were in place.
    if (!preg_match('/^[a-zA-Z0-9._-]+$/', $filename)) {
        $stats['unsafe']++;
        echo "  UNSAFE NAME  {$row['changeid']}  $filename\n";
        continue;
    }

    if (is_file($targetDir . $filename)) {
        $stats['already_present']++;
        continue;
    }

    $candidate = $sourceDir . $filename;
    if (!is_file($candidate)) {
        if ($isNativeUpload($filename)) {
            $stats['native_missing']++;
            $nativeMissing[] = ['changeid' => $row['changeid'], 'filename' => $filename];
        } else {
            $stats['missing']++;
            $missing[] = ['changeid' => $row['changeid'], 'filename' => $filename];
        }
        continue;
    }

    if (!$apply) {
        $stats['would_copy']++;
        echo "  WOULD COPY   {$row['changeid']}  $filename (" . number_format(filesize($candidate)) . " bytes)\n";
        continue;
    }

    if (copy($candidate, $targetDir . $filename)) {
        $stats['copied']++;
        echo "  COPIED       {$row['changeid']}  $filename\n";
    } else {
        $stats['failed']++;
        echo "  FAILED       {$row['changeid']}  $filename\n";
    }
}

// Files sitting in the legacy store that no row points at. Not copied — without
// a courses_changes_files row nothing in the app could ever link to them — but
// worth naming, because they usually mean a change request that failed to
// import rather than a genuinely orphaned file.
$orphans = [];
foreach (scandir($sourceDir) ?: [] as $entry) {
    if ($entry === '.' || $entry === '..' || !is_file($sourceDir . $entry)) {
        continue;
    }
    if (!isset($referenced[$entry])) {
        $orphans[] = $entry;
    }
}

echo "\n─── Summary ───\n";
echo "  Attachment rows:      " . count($rows) . "\n";
echo "  Already on this box:  {$stats['already_present']}\n";
echo $apply
    ? "  Copied:               {$stats['copied']}\n"
    : "  Would copy:           {$stats['would_copy']}\n";
if ($stats['failed']) {
    echo "  Copy failed:          {$stats['failed']}\n";
}
if ($stats['unsafe']) {
    echo "  Unsafe filenames:     {$stats['unsafe']}\n";
}
echo "  Legacy rows not in source: {$stats['missing']}\n";
if ($stats['native_missing']) {
    echo "  App uploads not found anywhere: {$stats['native_missing']}\n";
}
echo "  Orphan files in source (no DB row): " . count($orphans) . "\n";

if ($missing) {
    echo "\nLegacy rows with no file in the source directory:\n";
    foreach ($missing as $m) {
        echo "  {$m['changeid']}  {$m['filename']}\n";
    }
    echo "\nThese usually mean the source directory is older than the database.\n";
    echo "Refresh it from the legacy server and re-run.\n";
}

if ($nativeMissing) {
    echo "\nUploads this app made itself that are missing from its own uploads\n";
    echo "directory. The legacy store will never hold these — if you are running\n";
    echo "against a copy of production storage this list should be empty:\n";
    foreach ($nativeMissing as $m) {
        echo "  {$m['changeid']}  {$m['filename']}\n";
    }
}

if ($orphans) {
    echo "\nFiles in the source with no attachment row:\n";
    foreach ($orphans as $o) {
        echo "  $o\n";
    }
}

if (!$apply) {
    echo "\nDRY RUN — re-run with --apply to copy.\n";
}

exit($stats['failed'] > 0 ? 1 : 0);
