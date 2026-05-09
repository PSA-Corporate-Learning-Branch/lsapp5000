<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * One-shot cleanup for Phase 4 pre-flight orphans (issue #78).
 *
 *   1. functions_people: repair the 'anne davis' typo to 'abdavis'.
 *   2. courses_people: delete rows with no resolvable person_id
 *      (empty IDIR, 'Unassigned' sentinel, IDIRs of people who left
 *      and have been removed from the people table).
 *
 * Safe to re-run; both operations are idempotent (the UPDATE matches
 * a literal that won't exist after the fix, the DELETE matches NULL
 * person_id which won't exist after the fix).
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$db->sqliteCreateFunction('audit_actor', fn () => 'cli:phase4_cleanup', 0);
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

$db->beginTransaction();

$db->exec("UPDATE functions_people SET person_idir = 'abdavis' WHERE person_idir = 'anne davis'");
$db->exec("UPDATE functions_people SET person_id = (SELECT id FROM people WHERE IDIR = 'abdavis') WHERE person_idir = 'abdavis' AND person_id IS NULL");

$deleted = $db->exec("DELETE FROM courses_people WHERE person_id IS NULL");

$db->commit();

echo "Cleanup complete.\n";
echo "  functions_people orphans now: " . (int)$db->query("SELECT COUNT(*) FROM functions_people WHERE person_id IS NULL")->fetchColumn() . "\n";
echo "  courses_people orphans now:   " . (int)$db->query("SELECT COUNT(*) FROM courses_people WHERE person_id IS NULL")->fetchColumn() . "\n";
echo "  courses_people rows deleted:  $deleted\n";
