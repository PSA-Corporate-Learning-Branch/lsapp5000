<?php
/**
 * Setup lookup tables for topics, audiences, and delivery methods
 */

require_once 'db_connection.php';

echo "Setting up lookup tables for topics, audiences, and delivery methods...\n";
echo "=======================================================================\n\n";

try {
    // Start transaction
    $db->beginTransaction();
    
    // 1. Create Topics table
    echo "1. Creating topics table...\n";
    $db->exec("DROP TABLE IF EXISTS topics");
    $db->exec("
        CREATE TABLE topics (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            slug TEXT,
            display_order INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
    
    // 2. Create Audiences table
    echo "2. Creating audiences table...\n";
    $db->exec("DROP TABLE IF EXISTS audiences");
    $db->exec("
        CREATE TABLE audiences (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            slug TEXT,
            display_order INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
    
    // 3. Create Delivery Methods table
    echo "3. Creating delivery_methods table...\n";
    $db->exec("DROP TABLE IF EXISTS delivery_methods");
    $db->exec("
        CREATE TABLE delivery_methods (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            slug TEXT,
            display_order INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
    
    echo "✓ Tables created successfully\n\n";
    
    // 4. Extract and insert unique topics
    echo "4. Extracting unique topics from courses...\n";
    $topicsStmt = $db->query("
        SELECT DISTINCT Topics 
        FROM courses 
        WHERE Topics IS NOT NULL 
        AND Topics != ''
        AND Status = 'Active'
        ORDER BY Topics
    ");
    
    $topicCount = 0;
    while ($row = $topicsStmt->fetch()) {
        $topic = trim($row['Topics']);
        if (!empty($topic)) {
            $slug = strtolower(str_replace([' ', ',', '&'], ['-', '', 'and'], $topic));
            $insertStmt = $db->prepare("INSERT OR IGNORE INTO topics (name, slug, display_order) VALUES (?, ?, ?)");
            $insertStmt->execute([$topic, $slug, $topicCount * 10]);
            $topicCount++;
        }
    }
    echo "   ✓ Inserted $topicCount topics\n";
    
    // 5. Extract and insert unique audiences
    echo "5. Extracting unique audiences from courses...\n";
    $audiencesStmt = $db->query("
        SELECT DISTINCT Audience 
        FROM courses 
        WHERE Audience IS NOT NULL 
        AND Audience != ''
        AND Status = 'Active'
        ORDER BY Audience
    ");
    
    $audienceCount = 0;
    while ($row = $audiencesStmt->fetch()) {
        $audience = trim($row['Audience']);
        if (!empty($audience)) {
            $slug = strtolower(str_replace([' ', ',', '&'], ['-', '', 'and'], $audience));
            $insertStmt = $db->prepare("INSERT OR IGNORE INTO audiences (name, slug, display_order) VALUES (?, ?, ?)");
            $insertStmt->execute([$audience, $slug, $audienceCount * 10]);
            $audienceCount++;
        }
    }
    echo "   ✓ Inserted $audienceCount audiences\n";
    
    // 6. Extract and insert unique delivery methods
    echo "6. Extracting unique delivery methods from courses...\n";
    $methodsStmt = $db->query("
        SELECT DISTINCT Method 
        FROM courses 
        WHERE Method IS NOT NULL 
        AND Method != ''
        AND Status = 'Active'
        ORDER BY Method
    ");
    
    $methodCount = 0;
    while ($row = $methodsStmt->fetch()) {
        $method = trim($row['Method']);
        if (!empty($method)) {
            $slug = strtolower(str_replace([' ', ',', '&'], ['-', '', 'and'], $method));
            $insertStmt = $db->prepare("INSERT OR IGNORE INTO delivery_methods (name, slug, display_order) VALUES (?, ?, ?)");
            $insertStmt->execute([$method, $slug, $methodCount * 10]);
            $methodCount++;
        }
    }
    echo "   ✓ Inserted $methodCount delivery methods\n";
    
    // Commit transaction
    $db->commit();
    
    echo "\n=======================================================================\n";
    echo "Summary:\n";
    echo "--------\n";
    
    // Display all topics
    echo "\nTopics ($topicCount):\n";
    $stmt = $db->query("SELECT * FROM topics ORDER BY display_order, name");
    while ($row = $stmt->fetch()) {
        echo "   - {$row['name']} (id: {$row['id']})\n";
    }
    
    // Display all audiences
    echo "\nAudiences ($audienceCount):\n";
    $stmt = $db->query("SELECT * FROM audiences ORDER BY display_order, name");
    while ($row = $stmt->fetch()) {
        echo "   - {$row['name']} (id: {$row['id']})\n";
    }
    
    // Display all delivery methods
    echo "\nDelivery Methods ($methodCount):\n";
    $stmt = $db->query("SELECT * FROM delivery_methods ORDER BY display_order, name");
    while ($row = $stmt->fetch()) {
        echo "   - {$row['name']} (id: {$row['id']})\n";
    }
    
    echo "\n✓ Lookup tables setup complete!\n";
    
    // Optional: Create junction tables for many-to-many relationships
    echo "\n7. Creating junction tables for many-to-many relationships...\n";
    
    // Create course_topics junction table
    $db->exec("DROP TABLE IF EXISTS course_topics");
    $db->exec("
        CREATE TABLE course_topics (
            course_id TEXT,
            topic_id INTEGER,
            PRIMARY KEY (course_id, topic_id),
            FOREIGN KEY (course_id) REFERENCES courses(CourseID),
            FOREIGN KEY (topic_id) REFERENCES topics(id)
        )
    ");
    
    // Create course_audiences junction table
    $db->exec("DROP TABLE IF EXISTS course_audiences");
    $db->exec("
        CREATE TABLE course_audiences (
            course_id TEXT,
            audience_id INTEGER,
            PRIMARY KEY (course_id, audience_id),
            FOREIGN KEY (course_id) REFERENCES courses(CourseID),
            FOREIGN KEY (audience_id) REFERENCES audiences(id)
        )
    ");
    
    // Create course_delivery_methods junction table
    $db->exec("DROP TABLE IF EXISTS course_delivery_methods");
    $db->exec("
        CREATE TABLE course_delivery_methods (
            course_id TEXT,
            delivery_method_id INTEGER,
            PRIMARY KEY (course_id, delivery_method_id),
            FOREIGN KEY (course_id) REFERENCES courses(CourseID),
            FOREIGN KEY (delivery_method_id) REFERENCES delivery_methods(id)
        )
    ");
    
    echo "✓ Junction tables created\n";
    
    // Add indexes for better performance
    echo "\n8. Creating indexes for better performance...\n";
    $db->exec("CREATE INDEX idx_topics_name ON topics(name)");
    $db->exec("CREATE INDEX idx_audiences_name ON audiences(name)");
    $db->exec("CREATE INDEX idx_delivery_methods_name ON delivery_methods(name)");
    $db->exec("CREATE INDEX idx_course_topics_course ON course_topics(course_id)");
    $db->exec("CREATE INDEX idx_course_audiences_course ON course_audiences(course_id)");
    $db->exec("CREATE INDEX idx_course_delivery_methods_course ON course_delivery_methods(course_id)");
    
    echo "✓ Indexes created\n";
    
    echo "\nSetup complete! You can now populate the junction tables to establish relationships.\n";
    
} catch (PDOException $e) {
    $db->rollBack();
    echo "Error: " . $e->getMessage() . "\n";
    exit(1);
}
?>