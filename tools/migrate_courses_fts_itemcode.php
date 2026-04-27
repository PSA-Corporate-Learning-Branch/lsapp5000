<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/db_connection.php';

echo "Rebuilding courses_fts with ItemCode column...\n";

try {
    $db->exec("DROP TABLE IF EXISTS courses_fts");
    $db->exec("DROP TRIGGER IF EXISTS courses_fts_insert");
    $db->exec("DROP TRIGGER IF EXISTS courses_fts_update");
    $db->exec("DROP TRIGGER IF EXISTS courses_fts_delete");
    echo "✓ Dropped old FTS table and triggers\n";

    $db->exec("
        CREATE VIRTUAL TABLE courses_fts USING fts5(
            CourseID UNINDEXED,
            CourseName,
            CourseShort,
            ItemCode,
            CourseDescription,
            CourseAbstract,
            Topics,
            Audience,
            Keywords,
            Prerequisites,
            content='courses',
            content_rowid='rowid'
        )
    ");
    echo "✓ Created FTS5 virtual table (with ItemCode)\n";

    $db->exec("
        CREATE TRIGGER courses_fts_insert AFTER INSERT ON courses BEGIN
            INSERT INTO courses_fts(rowid, CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Topics, Audience, Keywords, Prerequisites)
            VALUES (new.rowid, new.CourseID, new.CourseName, new.CourseShort, new.ItemCode, new.CourseDescription, new.CourseAbstract, new.Topics, new.Audience, new.Keywords, new.Prerequisites);
        END
    ");

    $db->exec("
        CREATE TRIGGER courses_fts_update AFTER UPDATE ON courses BEGIN
            INSERT INTO courses_fts(courses_fts, rowid, CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Topics, Audience, Keywords, Prerequisites)
            VALUES ('delete', old.rowid, old.CourseID, old.CourseName, old.CourseShort, old.ItemCode, old.CourseDescription, old.CourseAbstract, old.Topics, old.Audience, old.Keywords, old.Prerequisites);
            INSERT INTO courses_fts(rowid, CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Topics, Audience, Keywords, Prerequisites)
            VALUES (new.rowid, new.CourseID, new.CourseName, new.CourseShort, new.ItemCode, new.CourseDescription, new.CourseAbstract, new.Topics, new.Audience, new.Keywords, new.Prerequisites);
        END
    ");

    $db->exec("
        CREATE TRIGGER courses_fts_delete AFTER DELETE ON courses BEGIN
            INSERT INTO courses_fts(courses_fts, rowid, CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Topics, Audience, Keywords, Prerequisites)
            VALUES ('delete', old.rowid, old.CourseID, old.CourseName, old.CourseShort, old.ItemCode, old.CourseDescription, old.CourseAbstract, old.Topics, old.Audience, old.Keywords, old.Prerequisites);
        END
    ");
    echo "✓ Recreated insert/update/delete triggers\n";

    $stmt = $db->prepare("
        INSERT INTO courses_fts(rowid, CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Topics, Audience, Keywords, Prerequisites)
        SELECT rowid, CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Topics, Audience, Keywords, Prerequisites
        FROM courses
    ");
    $stmt->execute();
    echo "✓ Repopulated FTS table with " . $stmt->rowCount() . " courses\n";

    $db->exec("INSERT INTO courses_fts(courses_fts) VALUES('optimize')");
    echo "✓ Optimized FTS table\n";

    echo "\nDone.\n";
} catch (PDOException $e) {
    echo "Error: " . $e->getMessage() . "\n";
    exit(1);
}
