<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: make courses.registration_link the first-class home for a course's
 * registration URL and retire the redundant "Registration Link" course-link type.
 *
 * A historical migration (course_link_migration.php) copied the registration_link
 * column INTO courses_links as a 'registration-link' type, so those links are
 * derived duplicates. This reverses that for registration:
 *
 *   1. Backfill courses.registration_link from any 'registration-link' course-link
 *      where the column is still empty (lossless — column stays source of truth).
 *   2. Delete all 'registration-link' course-links (FK has no cascade, so this
 *      must happen before step 3).
 *   3. Delete the 'registration-link' link type itself.
 *   4. Seed the built-in 'no-registration' platform option.
 *
 * Idempotent / safe to re-run.
 *
 * Run once:  php tools/migrate_registration_link_firstclass.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Audit triggers on the touched tables call these; register CLI stand-ins.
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
    return $diff ? json_encode($diff) : null;
}, 2);

$db->beginTransaction();
try {
    // --- 4. Seed the 'no-registration' platform (UNIQUE on name guards dupes). ---
    $db->exec(
        "INSERT OR IGNORE INTO platforms (id, name, slug, display_order)"
        . " VALUES ('no-registration', 'No registration', 'no-registration', 0)"
    );
    $platformSeeded = (int)$db->query(
        "SELECT COUNT(*) FROM platforms WHERE id = 'no-registration'"
    )->fetchColumn();
    echo $platformSeeded
        ? "✓ 'No registration' platform present\n"
        : "✗ 'No registration' platform missing (unexpected)\n";

    $typeId = $db->query("SELECT id FROM link_types WHERE slug = 'registration-link'")->fetchColumn();
    if ($typeId === false) {
        echo "✓ 'Registration Link' type already removed — nothing to migrate.\n";
        $db->commit();
        exit(0);
    }
    $typeId = (int)$typeId;

    // --- 1. Backfill the column from derived links where it is still empty. ---
    $rows = $db->prepare(
        "SELECT cl.course_id, cl.url"
        . " FROM courses_links cl"
        . " JOIN courses c ON c.course_id = cl.course_id"
        . " WHERE cl.link_type_id = :tid"
        . "   AND cl.url IS NOT NULL AND TRIM(cl.url) <> ''"
        . "   AND (c.registration_link IS NULL OR TRIM(c.registration_link) = '')"
        . " ORDER BY cl.course_id, cl.sort_order, cl.id"
    );
    $rows->execute([':tid' => $typeId]);

    // Only the first (lowest sort_order/id) link per course sets the column;
    // the WHERE guard makes later rows for the same course no-ops.
    $backfill = $db->prepare(
        "UPDATE courses SET registration_link = :url"
        . " WHERE course_id = :cid AND (registration_link IS NULL OR TRIM(registration_link) = '')"
    );
    $backfilled = 0;
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $backfill->execute([':url' => trim((string)$r['url']), ':cid' => $r['course_id']]);
        $backfilled += $backfill->rowCount();
    }
    echo "✓ Backfilled registration_link on {$backfilled} course(s) from derived links\n";

    // --- 2. Delete the derived course-links (before the type, for the FK). ---
    $delLinks = $db->prepare("DELETE FROM courses_links WHERE link_type_id = :tid");
    $delLinks->execute([':tid' => $typeId]);
    echo "✓ Deleted {$delLinks->rowCount()} 'Registration Link' course-link(s)\n";

    // --- 3. Delete the link type itself. ---
    $delType = $db->prepare("DELETE FROM link_types WHERE id = :tid");
    $delType->execute([':tid' => $typeId]);
    echo "✓ Removed the 'Registration Link' link type\n";

    $db->commit();
    echo "\nDone.\n";
} catch (Throwable $e) {
    $db->rollBack();
    echo "✗ Migration failed, rolled back: " . $e->getMessage() . "\n";
    exit(1);
}
