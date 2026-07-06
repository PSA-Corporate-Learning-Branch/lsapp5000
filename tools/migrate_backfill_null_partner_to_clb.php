<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

/**
 * One-time backfill: attribute existing internal courses (no Learning Partner)
 * to the Corporate Learning Branch.
 *
 * New course requests now require a Learning Partner and default it to PSA
 * Corporate Learning Branch. Historical rows created before that carry a NULL
 * learninghub_partner_id. This sets those to the CLB partner so existing
 * internal courses match new ones and become visible to the scheduling sub-app,
 * which filters schedulable courses to partner = 'PSA Corporate Learning Branch'
 * and otherwise silently excludes NULL-partner courses.
 *
 * Only touches rows where learninghub_partner_id IS NULL, so it is idempotent.
 * The app already treats a NULL partner and the CLB partner identically as
 * "internal" (course.php $isExternalPartner), so this changes attribution, not
 * behaviour, and cannot flip a course into external-partner display.
 *
 * Pass --apply to write changes; without it, runs in dry-run / report mode.
 * Audit triggers fire on UPDATE — expect one audit_log row per modified course.
 */

$apply = in_array('--apply', $argv ?? [], true);

$dbPath = DATABASE_PATH;
if (!file_exists($dbPath)) {
    fwrite(STDERR, "Database not found at: $dbPath\n");
    exit(1);
}

$db = new PDO("sqlite:$dbPath");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA foreign_keys = ON');

// Audit triggers on courses use these custom functions; register so the UPDATE
// records who/what changed instead of failing on a missing function.
$db->sqliteCreateFunction('audit_actor', fn () => 'migrate_backfill_null_partner_to_clb', 0);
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
    return empty($diff) ? null : json_encode($diff);
}, 2);

// Resolve the CLB partner id by slug so this is not tied to a hardcoded id.
$clbId = $db->query("SELECT id FROM partners WHERE slug = 'psa-corporate-learning-branch'")->fetchColumn();
if ($clbId === false) {
    fwrite(STDERR, "PSA Corporate Learning Branch partner (slug 'psa-corporate-learning-branch') not found. Aborting.\n");
    exit(1);
}
$clbId = (int)$clbId;

$count = (int)$db->query("SELECT COUNT(*) FROM courses WHERE learninghub_partner_id IS NULL")->fetchColumn();

echo ($apply ? "APPLY" : "DRY-RUN") . " — {$count} course(s) with no Learning Partner"
    . " -> PSA Corporate Learning Branch (id {$clbId}).\n";

if ($count === 0) {
    echo "Nothing to do.\n";
    exit(0);
}

if (!$apply) {
    echo "\nDry run only — pass --apply to commit.\n";
    exit(0);
}

$db->beginTransaction();
try {
    $stmt = $db->prepare("UPDATE courses SET learninghub_partner_id = :clb WHERE learninghub_partner_id IS NULL");
    $stmt->execute([':clb' => $clbId]);
    $updated = $stmt->rowCount();
    $db->commit();
} catch (\Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "Backfill failed: " . $e->getMessage() . "\n");
    exit(1);
}

echo "  Updated: {$updated} course(s).\n";

$remaining = (int)$db->query("SELECT COUNT(*) FROM courses WHERE learninghub_partner_id IS NULL")->fetchColumn();
echo "  Remaining with NULL partner: {$remaining}.\n";
