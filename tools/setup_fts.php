<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Setup Full-Text Search (FTS5) for course search with BM25 ranking
 */

// Set Pacific timezone for all date/time operations
// Timezone set in config.php

require_once __DIR__ . '/../includes/db_connection.php';

echo "Setting up Full-Text Search for courses...\n";

try {
    // Drop existing FTS table and triggers if they exist
    $db->exec("DROP TABLE IF EXISTS courses_fts");
    $db->exec("DROP TRIGGER IF EXISTS courses_fts_insert");
    $db->exec("DROP TRIGGER IF EXISTS courses_fts_update");
    $db->exec("DROP TRIGGER IF EXISTS courses_fts_delete");

    // Create FTS5 virtual table with BM25 ranking (default in FTS5)
    $createFtsTable = "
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
        )";

    $db->exec($createFtsTable);
    echo "✓ Created FTS5 virtual table\n";

    // Create triggers to keep FTS table in sync with courses table

    // Insert trigger
    $insertTrigger = "
        CREATE TRIGGER courses_fts_insert AFTER INSERT ON courses BEGIN
            INSERT INTO courses_fts(CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Topics, Audience, Keywords, Prerequisites)
            VALUES (new.CourseID, new.CourseName, new.CourseShort, new.ItemCode, new.CourseDescription, new.CourseAbstract, new.Topics, new.Audience, new.Keywords, new.Prerequisites);
        END";

    $db->exec($insertTrigger);
    echo "✓ Created insert trigger\n";

    // Update trigger
    $updateTrigger = "
        CREATE TRIGGER courses_fts_update AFTER UPDATE ON courses BEGIN
            UPDATE courses_fts SET
                CourseID = new.CourseID,
                CourseName = new.CourseName,
                CourseShort = new.CourseShort,
                ItemCode = new.ItemCode,
                CourseDescription = new.CourseDescription,
                CourseAbstract = new.CourseAbstract,
                Topics = new.Topics,
                Audience = new.Audience,
                Keywords = new.Keywords,
                Prerequisites = new.Prerequisites
            WHERE CourseID = old.CourseID;
        END";

    $db->exec($updateTrigger);
    echo "✓ Created update trigger\n";

    // Delete trigger
    $deleteTrigger = "
        CREATE TRIGGER courses_fts_delete AFTER DELETE ON courses BEGIN
            DELETE FROM courses_fts WHERE CourseID = old.CourseID;
        END";

    $db->exec($deleteTrigger);
    echo "✓ Created delete trigger\n";

    // Populate FTS table with existing data (all courses, not just active)
    $populateQuery = "
        INSERT INTO courses_fts(CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Topics, Audience, Keywords, Prerequisites)
        SELECT CourseID, CourseName, CourseShort, ItemCode, CourseDescription, CourseAbstract, Topics, Audience, Keywords, Prerequisites
        FROM courses";

    $stmt = $db->prepare($populateQuery);
    $stmt->execute();
    $rowCount = $stmt->rowCount();

    echo "✓ Populated FTS table with $rowCount courses\n";

    // Optimize the FTS table
    $db->exec("INSERT INTO courses_fts(courses_fts) VALUES('optimize')");
    echo "✓ Optimized FTS table\n";

    echo "\nFull-Text Search setup complete!\n";
    echo "The FTS table will automatically stay in sync with the courses table.\n";
} catch (PDOException $e) {
    echo "Error setting up FTS: " . $e->getMessage() . "\n";
    exit(1);
}
