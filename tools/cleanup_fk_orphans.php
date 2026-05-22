<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * One-time cleanup: remove orphan rows that accumulated before FK enforcement
 * was switched on at the connection layer.
 *
 * PRAGMA foreign_keys = ON has been the default in includes/db_connection.php
 * for some time, so app writes can't create orphans. But rows created earlier
 * (when enforcement was off) remained behind: ~3,567 unreachable history rows
 * in course_management.db plus 2 dangling FK refs in newsletters.db.
 *
 * course_management.db orphans (all ON DELETE NO ACTION constraints):
 *   - classes_changes.ClassID -> classes (~2,305 rows; parent class deleted)
 *   - classes_notes.ClassID   -> classes (~1,153 rows; parent class deleted)
 *   - courses_people.CourseID -> courses (~84 rows; parent course deleted)
 *   - classes.CourseID        -> courses (~25 rows; parent course deleted)
 *
 * The 25 orphan classes have their own child rows (22 classes_changes,
 * 2 classes_notes, 18 classes_people). We delete those first so the class
 * delete itself succeeds under FK enforcement.
 *
 * newsletters.db orphans:
 *   - email_campaigns.newsletter_id -> newsletters (2 rows; parent newsletter
 *     deleted). Setting newsletter_id = NULL keeps the campaign history
 *     intact while clearing the dangling FK.
 *
 * Run once:  php tools/cleanup_fk_orphans.php
 */

require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

function reportOrphans(PDO $db): int
{
    $rows = $db->query("PRAGMA foreign_key_check")->fetchAll(PDO::FETCH_ASSOC);
    return count($rows);
}

echo "=== course_management.db ===\n";
$before = reportOrphans($db);
echo "Orphan FK violations before cleanup: $before\n";

if ($before === 0) {
    echo "Nothing to clean up.\n";
} else {
    $db->beginTransaction();
    try {
        // 1. Delete children whose parent class is already gone.
        $n = $db->exec("DELETE FROM classes_changes WHERE ClassID NOT IN (SELECT ClassID FROM classes)");
        echo "  classes_changes orphans deleted: $n\n";
        $n = $db->exec("DELETE FROM classes_notes WHERE ClassID NOT IN (SELECT ClassID FROM classes)");
        echo "  classes_notes orphans deleted: $n\n";

        // 2. Delete children that are about to be orphaned by the class delete below.
        $orphanClassSubquery = "SELECT cl.ClassID FROM classes cl "
            . "LEFT JOIN courses c ON c.course_id = cl.CourseID WHERE c.course_id IS NULL";
        $n = $db->exec("DELETE FROM classes_changes WHERE ClassID IN ($orphanClassSubquery)");
        echo "  classes_changes (children of doomed classes): $n\n";
        $n = $db->exec("DELETE FROM classes_notes WHERE ClassID IN ($orphanClassSubquery)");
        echo "  classes_notes (children of doomed classes): $n\n";
        $n = $db->exec("DELETE FROM classes_people WHERE ClassID IN ($orphanClassSubquery)");
        echo "  classes_people (children of doomed classes): $n\n";

        // 3. Delete the 25 orphan classes themselves.
        // exec()/rowCount return 0 for DELETEs through the `classes` view
        // (INSTEAD OF triggers do the work), so count before/after instead.
        $beforeOrphans = (int)$db->query(
            "SELECT COUNT(*) FROM classes WHERE CourseID NOT IN (SELECT course_id FROM courses)"
        )->fetchColumn();
        $db->exec("DELETE FROM classes WHERE CourseID NOT IN (SELECT course_id FROM courses)");
        $afterOrphans = (int)$db->query(
            "SELECT COUNT(*) FROM classes WHERE CourseID NOT IN (SELECT course_id FROM courses)"
        )->fetchColumn();
        echo "  classes orphans deleted: " . ($beforeOrphans - $afterOrphans) . "\n";

        // 4. Delete orphan courses_people (parent course already gone).
        $n = $db->exec("DELETE FROM courses_people WHERE CourseID NOT IN (SELECT course_id FROM courses)");
        echo "  courses_people orphans deleted: $n\n";

        $db->commit();
    } catch (\Throwable $e) {
        $db->rollBack();
        fwrite(STDERR, "course_management cleanup failed: " . $e->getMessage() . "\n");
        exit(1);
    }

    $after = reportOrphans($db);
    echo "Orphan FK violations after cleanup: $after\n";
    if ($after !== 0) {
        fwrite(STDERR, "Cleanup did not eliminate all orphans!\n");
        exit(1);
    }
}

echo "\n=== newsletters.db ===\n";
$ndb = getNewsletterDb();
$ndb->exec('PRAGMA foreign_keys = ON');
$nBefore = count($ndb->query("PRAGMA foreign_key_check")->fetchAll());
echo "Orphan FK violations before cleanup: $nBefore\n";

if ($nBefore === 0) {
    echo "Nothing to clean up.\n";
} else {
    $ndb->beginTransaction();
    try {
        $n = $ndb->exec(
            "UPDATE email_campaigns SET newsletter_id = NULL "
            . "WHERE newsletter_id IS NOT NULL AND newsletter_id NOT IN (SELECT id FROM newsletters)"
        );
        echo "  email_campaigns dangling newsletter_id NULLed: $n\n";
        $ndb->commit();
    } catch (\Throwable $e) {
        $ndb->rollBack();
        fwrite(STDERR, "newsletters cleanup failed: " . $e->getMessage() . "\n");
        exit(1);
    }

    $nAfter = count($ndb->query("PRAGMA foreign_key_check")->fetchAll());
    echo "Orphan FK violations after cleanup: $nAfter\n";
    if ($nAfter !== 0) {
        fwrite(STDERR, "Newsletters cleanup did not eliminate all orphans!\n");
        exit(1);
    }
}

echo "\nDone.\n";
