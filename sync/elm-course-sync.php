<?php
/**
 * Stage 2: Course Synchronization (elm-course-sync.php)
 * Synchronizes courses from intermediate CSV with course_management.db
 */

// Database connection
$dbPath = __DIR__ . '/../course_management.db';
if (!file_exists($dbPath)) {
    die("Database not found at: $dbPath\n");
}

try {
    $db = new PDO("sqlite:$dbPath");
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage() . "\n");
}

// Partner name to ID mapping
$partnerMapping = [
    'EMCR' => 'Emergency Management and Climate Readiness',
    'PSA' => 'PSA Corporate Learning Branch',
    'WHS' => 'Workplace Health and Safety',
    'DIGITAL' => 'Digital Academy',
    'HOIL' => 'House of Indigenous Learning',
    'BIG' => 'Behavioural Insights',
    'CIRMO' => 'Corporate Information and Records Management Office',
    'DIV' => 'Diversity and Inclusion',
    'OCG' => 'Office of the Compt General',
    'LR' => 'Labour Relations',
    'SBC' => 'Service BC - Web Services Branch'
];

// Get partner IDs from database
$partnerIds = [];
$stmt = $db->query("SELECT id, name FROM partners");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $partnerIds[$row['name']] = $row['id'];
}

// Read intermediate CSV (from Stage 1 process.php)
$csvFile = __DIR__ . '/intermediate_courses.csv';
if (!file_exists($csvFile)) {
    die("Intermediate CSV not found. Please run Stage 1 (process.php) first.\n");
}

$courses = [];
if (($handle = fopen($csvFile, 'r')) !== FALSE) {
    $headers = fgetcsv($handle, 0, ',', '"', '\\');
    while (($data = fgetcsv($handle, 0, ',', '"', '\\')) !== FALSE) {
        $course = array_combine($headers, $data);
        $courses[] = $course;
    }
    fclose($handle);
}

// Open log file
$logFile = __DIR__ . '/sync_log_' . date('Y-m-d_His') . '.txt';
$log = fopen($logFile, 'w');
fwrite($log, "Course Synchronization Log - " . date('Y-m-d H:i:s') . "\n");
fwrite($log, "=====================================\n\n");

// Get all existing courses from database that are from PSA Learning System
$existingCourses = [];
$stmt = $db->query("SELECT CourseID, ELMCourseID, CourseName, HUBInclude, HubIncludePersist FROM courses WHERE Platform = 'PSA Learning System' AND ELMCourseID IS NOT NULL AND ELMCourseID <> ''");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $existingCourses[$row['ELMCourseID']] = $row;
}

// Track statistics
$stats = [
    'new' => 0,
    'updated' => 0,
    'unchanged' => 0,
    'deactivated' => 0
];

// Process each course from the feed
$processedELMIds = [];
foreach ($courses as $course) {
    $elmCourseId = $course['Course ID'] ?? '';
    if (empty($elmCourseId)) continue;

    $processedELMIds[] = $elmCourseId;

    // Convert partner name to ID
    $partnerName = $course['Learning Partner'] ?? '';
    $partnerId = null;
    if (!empty($partnerName)) {
        // First check if it's a code that needs mapping
        if (isset($partnerMapping[$partnerName])) {
            $partnerName = $partnerMapping[$partnerName];
        }
        // Then get the ID from database
        if (isset($partnerIds[$partnerName])) {
            $partnerId = $partnerIds[$partnerName];
        }
    }

    // Generate slug from course name
    $slug = generateSlug($course['Course Name'] ?? '');

    // Normalize delivery method
    $deliveryMethod = normalizeDeliveryMethod($course['Delivery Method'] ?? '');

    if (isset($existingCourses[$elmCourseId])) {
        // Update existing course
        $existing = $existingCourses[$elmCourseId];
        $courseId = $existing['CourseID'];

        $updateStmt = $db->prepare("
            UPDATE courses SET
                CourseName = :courseName,
                CourseDescription = :courseDescription,
                CourseAbstract = :courseAbstract,
                Method = :method,
                Category = :category,
                Keywords = :keywords,
                Topics = :topics,
                Audience = :audience,
                LearningHubPartner = :partner,
                Modified = :modified,
                HUBInclude = :hubInclude,
                CourseNameSlug = :slug,
                Status = 'Active',
                HubIncludeSync = 'Yes'
            WHERE CourseID = :courseId
        ");

        $params = [
            ':courseId' => $courseId,
            ':courseName' => $course['Course Name'] ?? '',
            ':courseDescription' => html_entity_decode($course['Course Description'] ?? '', ENT_QUOTES | ENT_HTML5),
            ':courseAbstract' => substr(html_entity_decode($course['Course Description'] ?? '', ENT_QUOTES | ENT_HTML5), 0, 200),
            ':method' => $deliveryMethod,
            ':category' => $course['Category'] ?? '',
            ':keywords' => $course['Keywords'] ?? '',
            ':topics' => $course['Topic'] ?? '',
            ':audience' => $course['Audience'] ?? '',
            ':partner' => $partnerId,
            ':modified' => date('Y-m-d H:i:s'),
            ':hubInclude' => 'Yes',
            ':slug' => $slug
        ];

        $updateStmt->execute($params);
        $stats['updated']++;
        fwrite($log, "UPDATED: $courseId - {$course['Course Name']}\n");

    } else {
        // Insert new course
        $courseId = 'ELM_' . date('YmdHis') . '_' . rand(1000, 9999);

        $insertStmt = $db->prepare("
            INSERT INTO courses (
                CourseID, ELMCourseID, Status, CourseName, CourseDescription,
                CourseAbstract, Method, Category, Keywords, Topics,
                Audience, LearningHubPartner, Modified, HUBInclude,
                CourseNameSlug, HubIncludeSync, RegistrationLink, Platform
            ) VALUES (
                :courseId, :elmCourseId, 'Active', :courseName, :courseDescription,
                :courseAbstract, :method, :category, :keywords, :topics,
                :audience, :partner, :modified, 'Yes',
                :slug, 'Yes', :registrationLink, 'PSA Learning System'
            )
        ");

        $params = [
            ':courseId' => $courseId,
            ':elmCourseId' => $elmCourseId,
            ':courseName' => $course['Course Name'] ?? '',
            ':courseDescription' => html_entity_decode($course['Course Description'] ?? '', ENT_QUOTES | ENT_HTML5),
            ':courseAbstract' => substr(html_entity_decode($course['Course Description'] ?? '', ENT_QUOTES | ENT_HTML5), 0, 200),
            ':method' => $deliveryMethod,
            ':category' => $course['Category'] ?? '',
            ':keywords' => $course['Keywords'] ?? '',
            ':topics' => $course['Topic'] ?? '',
            ':audience' => $course['Audience'] ?? '',
            ':partner' => $partnerId,
            ':modified' => date('Y-m-d H:i:s'),
            ':slug' => $slug,
            ':registrationLink' => $course['Link to ELM Search'] ?? ''
        ];

        $insertStmt->execute($params);
        $stats['new']++;
        fwrite($log, "NEW: $courseId - {$course['Course Name']}\n");
    }
}

// Handle PSA Learning System courses that are no longer in the feed
foreach ($existingCourses as $elmId => $existing) {
    if (!in_array($elmId, $processedELMIds) && !empty($elmId)) {
        // Check persistence flag
        if ($existing['HubIncludePersist'] === 'Yes') {
            // Keep visible but mark as inactive
            $updateStmt = $db->prepare("
                UPDATE courses SET
                    HubIncludePersistState = 'Inactive',
                    Modified = :modified
                WHERE CourseID = :courseId
            ");
            $updateStmt->execute([
                ':courseId' => $existing['CourseID'],
                ':modified' => date('Y-m-d H:i:s')
            ]);
            fwrite($log, "PERSISTED (Inactive): {$existing['CourseID']} - {$existing['CourseName']}\n");
        } else {
            // Deactivate the course
            $updateStmt = $db->prepare("
                UPDATE courses SET
                    Status = 'Inactive',
                    HUBInclude = 'No',
                    HubIncludeSync = 'No',
                    Modified = :modified
                WHERE CourseID = :courseId
            ");
            $updateStmt->execute([
                ':courseId' => $existing['CourseID'],
                ':modified' => date('Y-m-d H:i:s')
            ]);
            $stats['deactivated']++;
            fwrite($log, "DEACTIVATED: {$existing['CourseID']} - {$existing['CourseName']}\n");
        }
    }
}

// Write summary
fwrite($log, "\n=====================================\n");
fwrite($log, "Summary:\n");
fwrite($log, "New courses: {$stats['new']}\n");
fwrite($log, "Updated courses: {$stats['updated']}\n");
fwrite($log, "Deactivated courses: {$stats['deactivated']}\n");
fwrite($log, "Total processed: " . count($courses) . "\n");
fclose($log);

// Rebuild FTS index to ensure search functionality works
try {
    $db->exec("INSERT INTO courses_fts(courses_fts) VALUES('rebuild')");
    echo "FTS index rebuilt successfully\n";
} catch (PDOException $e) {
    echo "Warning: Failed to rebuild FTS index: " . $e->getMessage() . "\n";
}

echo "Synchronization complete!\n";
echo "New: {$stats['new']}, Updated: {$stats['updated']}, Deactivated: {$stats['deactivated']}\n";
echo "Log written to: $logFile\n";

// Helper functions

function generateSlug($text) {
    $text = strtolower($text);
    $text = preg_replace('/[^a-z0-9-]+/', '-', $text);
    $text = preg_replace('/-+/', '-', $text);
    $text = trim($text, '-');
    return $text;
}

function normalizeDeliveryMethod($method) {
    $method = strtolower(trim($method));
    if (strpos($method, 'virtual') !== false || strpos($method, 'online') !== false) {
        return 'Virtual';
    }
    if (strpos($method, 'moodle') !== false || strpos($method, 'elearn') !== false) {
        return 'eLearning';
    }
    if (strpos($method, 'class') !== false || strpos($method, 'person') !== false) {
        return 'Classroom';
    }
    if (strpos($method, 'blend') !== false) {
        return 'Blended';
    }
    return ucfirst($method);
}

