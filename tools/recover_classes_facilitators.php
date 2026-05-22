<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Recover classes_people facilitator rows from a pre-migration backup.
 *
 * The original migrate_classes_facilitating_to_junction.php read from
 * classes.Facilitating and then dropped the column. If a database was rebuilt
 * after the column drop (e.g. via CSV import that no longer carries the
 * Facilitating column), the junction ends up empty and the leaderboards on
 * index.php go blank. This tool repopulates classes_people by ATTACHing a
 * backup database that still has classes.Facilitating and replaying the same
 * backfill into the live DB.
 *
 * Usage:
 *   php tools/recover_classes_facilitators.php
 *   php tools/recover_classes_facilitators.php --source=/path/to/backup.db
 *   php tools/recover_classes_facilitators.php --dry-run
 *   php tools/recover_classes_facilitators.php --if-source-exists
 *
 * Defaults to storage/course_management.db.pre-facilitating-migration.
 * The --if-source-exists flag silently exits 0 when the source DB is absent,
 * for safe auto-invocation from setup.sh and import_csv_data.php.
 *
 * Idempotent: existing (ClassID, person_id, 'Facilitator', '') rows are kept
 * via INSERT OR IGNORE — re-running adds only missing assignments.
 *
 * The classes_people audit triggers are dropped for the duration of the
 * backfill and recreated from their saved sqlite_master DDL afterwards so the
 * audit_log is not flooded with thousands of cli-actor inserts.
 */

require_once __DIR__ . '/../includes/config.php';

$opts = getopt('', ['source::', 'dry-run', 'if-source-exists']);
$sourceDb = $opts['source'] ?? (STORAGE_DIR . 'course_management.db.pre-facilitating-migration');
$dryRun = array_key_exists('dry-run', $opts);
$ifSourceExists = array_key_exists('if-source-exists', $opts);

if (!file_exists($sourceDb)) {
    if ($ifSourceExists) {
        echo "Skipping classes_people recovery: source DB not found at $sourceDb\n";
        exit(0);
    }
    fwrite(STDERR, "Source DB not found: $sourceDb\n");
    exit(1);
}

$liveDb = DATABASE_PATH;
if (!file_exists($liveDb)) {
    fwrite(STDERR, "Live DB not found: $liveDb\n");
    exit(1);
}

if (realpath($sourceDb) === realpath($liveDb)) {
    fwrite(STDERR, "Source and live DB are the same file; refusing to run.\n");
    exit(1);
}

echo "Live:   $liveDb\n";
echo "Source: $sourceDb\n";
echo $dryRun ? "Mode:   dry-run\n\n" : "Mode:   write\n\n";

$db = new PDO("sqlite:$liveDb");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Register the audit_* functions the live triggers reference, so prepare()
// can compile statements that touch audited tables even when the triggers
// fire as no-ops (we drop them below for the actual backfill).
$db->sqliteCreateFunction('audit_actor', fn(): string => 'cli', 0);
$db->sqliteCreateFunction('audit_ip', fn(): string => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
    return null;
}, 2);

$db->exec("ATTACH DATABASE " . $db->quote($sourceDb) . " AS backup");

$backupCols = $db->query("PRAGMA backup.table_info(classes)")->fetchAll(PDO::FETCH_ASSOC);
$backupColNames = array_column($backupCols, 'name');
if (!in_array('Facilitating', $backupColNames, true)) {
    fwrite(STDERR, "Source DB has no classes.Facilitating column; nothing to recover from.\n");
    exit(1);
}

$liveTables = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='classes_people'")->fetchAll();
if (empty($liveTables)) {
    fwrite(STDERR, "Live DB has no classes_people table — run migrate_classes_facilitating_to_junction.php first.\n");
    exit(1);
}

$triggerNames = ['audit_classes_people_ins', 'audit_classes_people_upd', 'audit_classes_people_del'];
$savedTriggers = [];
foreach ($triggerNames as $tn) {
    $sql = $db->query("SELECT sql FROM sqlite_master WHERE type='trigger' AND name = " . $db->quote($tn))->fetchColumn();
    if ($sql !== false) {
        $savedTriggers[$tn] = $sql;
    }
}

if (!$dryRun) {
    foreach (array_keys($savedTriggers) as $tn) {
        $db->exec("DROP TRIGGER IF EXISTS $tn");
    }
    $db->beginTransaction();
}

$rows = $db->query(
    "SELECT ClassID, Facilitating FROM backup.classes WHERE Facilitating IS NOT NULL AND TRIM(Facilitating) != ''"
)->fetchAll(PDO::FETCH_ASSOC);

// Live DB: read snake_case `_classes`. (backup.classes is the pre-E.2
// source DB attached above — it stays PascalCase because the backup is
// a frozen snapshot of the old shape.)
$classExists = $db->prepare("SELECT 1 FROM _classes WHERE class_id = ?");
$lookup = $db->prepare("SELECT id FROM people WHERE IDIR = ? COLLATE NOCASE");
$insert = $db->prepare(
    "INSERT OR IGNORE INTO classes_people (ClassID, person_id, Role, Date) VALUES (?, ?, 'Facilitator', '')"
);

$classesSeen = 0;
$classesMissing = 0;
$inserted = 0;
$alreadyPresent = 0;
$unresolved = 0;
$unresolvedSamples = [];

foreach ($rows as $row) {
    $classId = $row['ClassID'];
    $classExists->execute([$classId]);
    if (!$classExists->fetchColumn()) {
        $classesMissing++;
        continue;
    }
    $classesSeen++;

    $idirs = preg_split('/[\s,]+/', trim($row['Facilitating'])) ?: [];
    foreach ($idirs as $idir) {
        $idir = trim($idir);
        if ($idir === '') {
            continue;
        }
        $lookup->execute([$idir]);
        $personId = $lookup->fetchColumn();
        if ($personId === false) {
            $unresolved++;
            if (count($unresolvedSamples) < 10) {
                $unresolvedSamples[$idir] = true;
            }
            continue;
        }
        if ($dryRun) {
            $inserted++;
            continue;
        }
        $insert->execute([$classId, (int)$personId]);
        if ($insert->rowCount() > 0) {
            $inserted++;
        } else {
            $alreadyPresent++;
        }
    }
}

if (!$dryRun) {
    $db->commit();
    foreach ($savedTriggers as $tn => $sql) {
        $db->exec($sql);
    }
}

echo "Source classes with Facilitating data: " . count($rows) . "\n";
echo "  Found in live classes:               $classesSeen\n";
echo "  Missing from live (skipped):         $classesMissing\n";
echo "Facilitator rows " . ($dryRun ? "would-insert" : "inserted") . ":         $inserted\n";
if (!$dryRun) {
    echo "  Already present (skipped):           $alreadyPresent\n";
}
echo "Unresolved IDIRs (no people row):      $unresolved\n";
if (!empty($unresolvedSamples)) {
    echo "  Sample: " . implode(', ', array_slice(array_keys($unresolvedSamples), 0, 10)) . "\n";
}

echo "\nDone.\n";
