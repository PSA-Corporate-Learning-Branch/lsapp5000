<?php
/**
 * Stage 2: Course Synchronization (elm-course-sync.php)
 * Synchronizes courses from intermediate CSV with course_management.db
 */

// Set Pacific timezone for all date/time operations
date_default_timezone_set('America/Vancouver');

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

// Get existing ACTIVE courses from database that are from PSA Learning System
$existingCourses = [];
$stmt = $db->query("SELECT CourseID, ELMCourseID, CourseName, CourseDescription, Method, Category, Keywords, Topics, Audience, LearningHubPartner, HUBInclude, HubIncludePersist, Status FROM courses WHERE Platform = 'PSA Learning System' AND ELMCourseID IS NOT NULL AND ELMCourseID <> '' AND Status = 'Active'");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $existingCourses[$row['ELMCourseID']] = $row;
}

// Track statistics
$stats = [
    'new' => 0,
    'updated' => 0,
    'reactivated' => 0,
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
    $partnerName = $course['Course Owner Org'] ?? '';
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

    // Check if course exists (active or inactive) to determine if it's new or update
    $existingCourseStmt = $db->prepare("SELECT CourseID, ELMCourseID, CourseName, CourseDescription, Method, Category, Keywords, Topics, Audience, LearningHubPartner, HUBInclude, HubIncludePersist, Status FROM courses WHERE Platform = 'PSA Learning System' AND ELMCourseID = ? LIMIT 1");
    $existingCourseStmt->execute([$elmCourseId]);
    $existingCourse = $existingCourseStmt->fetch(PDO::FETCH_ASSOC);

    if ($existingCourse) {
        // Update existing course (whether active or inactive)
        $existing = $existingCourse;
        $courseId = $existing['CourseID'];

        // Prepare new values
        $newCourseName = $course['Course Name'] ?? '';
        $newCourseDescription = html_entity_decode($course['Course Description'] ?? '', ENT_QUOTES | ENT_HTML5);
        $newMethod = $deliveryMethod;
        // Preserve existing Category unless CSV has a non-empty value
        $csvCategory = trim($course['Category'] ?? '');
        $newCategory = !empty($csvCategory) ? $csvCategory : $existing['Category'];
        $newKeywords = $course['Keywords'] ?? '';
        $newTopics = $course['Topic'] ?? '';
        $newAudience = $course['Audience'] ?? '';
        // Only update partner if we found a valid mapping, otherwise preserve existing
        $newPartner = $partnerId !== null ? $partnerId : $existing['LearningHubPartner'];
        $newStatus = 'Active';
        $newHubInclude = 'Yes';
        $newHubIncludeSync = 'Yes';

        // Check for changes and log them
        $hasChanges = false;
        $wasInactive = $existing['Status'] === 'Inactive';

        // First check for field changes (without logging header yet)
        $fieldChanges = [];
        $fieldChanges[] = logFieldChanges($log, $courseId, $newCourseName, 'CourseName', $existing['CourseName'], $newCourseName);
        $fieldChanges[] = logFieldChanges($log, $courseId, $newCourseName, 'CourseDescription', $existing['CourseDescription'], $newCourseDescription);
        $fieldChanges[] = logFieldChanges($log, $courseId, $newCourseName, 'Method', $existing['Method'], $newMethod);
        $fieldChanges[] = logFieldChanges($log, $courseId, $newCourseName, 'Category', $existing['Category'], $newCategory);
        $fieldChanges[] = logFieldChanges($log, $courseId, $newCourseName, 'Keywords', $existing['Keywords'], $newKeywords);
        $fieldChanges[] = logFieldChanges($log, $courseId, $newCourseName, 'Topics', $existing['Topics'], $newTopics);
        $fieldChanges[] = logFieldChanges($log, $courseId, $newCourseName, 'Audience', $existing['Audience'], $newAudience);
        $fieldChanges[] = logFieldChanges($log, $courseId, $newCourseName, 'LearningHubPartner', $existing['LearningHubPartner'], $newPartner);
        $fieldChanges[] = logFieldChanges($log, $courseId, $newCourseName, 'Status', $existing['Status'], $newStatus);
        $fieldChanges[] = logFieldChanges($log, $courseId, $newCourseName, 'HUBInclude', $existing['HUBInclude'], $newHubInclude);

        $hasFieldChanges = in_array(true, $fieldChanges);

        if ($wasInactive) {
            fwrite($log, "REACTIVATED: $courseId - {$course['Course Name']}\n");
            fwrite($log, "  → Status: \"Inactive\" → \"Active\"\n");
            fwrite($log, "  → Reason: Course returned to PSA Learning System feed\n");
            $hasChanges = true;
        } elseif ($hasFieldChanges) {
            fwrite($log, "UPDATED: $courseId - {$course['Course Name']}\n");
            $hasChanges = true;
        }

        // Only log the field changes if we have an update header
        if ($hasChanges) {
            // Re-run field changes to actually log them (since previous calls were just for detection)
            logFieldChanges($log, $courseId, $newCourseName, 'CourseName', $existing['CourseName'], $newCourseName);
            logFieldChanges($log, $courseId, $newCourseName, 'CourseDescription', $existing['CourseDescription'], $newCourseDescription);
            logFieldChanges($log, $courseId, $newCourseName, 'Method', $existing['Method'], $newMethod);
            logFieldChanges($log, $courseId, $newCourseName, 'Category', $existing['Category'], $newCategory);
            logFieldChanges($log, $courseId, $newCourseName, 'Keywords', $existing['Keywords'], $newKeywords);
            logFieldChanges($log, $courseId, $newCourseName, 'Topics', $existing['Topics'], $newTopics);
            logFieldChanges($log, $courseId, $newCourseName, 'Audience', $existing['Audience'], $newAudience);
            logFieldChanges($log, $courseId, $newCourseName, 'LearningHubPartner', $existing['LearningHubPartner'], $newPartner);
            logFieldChanges($log, $courseId, $newCourseName, 'Status', $existing['Status'], $newStatus);
            logFieldChanges($log, $courseId, $newCourseName, 'HUBInclude', $existing['HUBInclude'], $newHubInclude);

            if ($wasInactive && !$hasFieldChanges) {
                fwrite($log, "  → Only reactivation, no other changes\n");
            }
        }

        $updateStmt = $db->prepare("
            UPDATE courses SET
                CourseName = :courseName,
                CourseDescription = :courseDescription,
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
            ':courseName' => $newCourseName,
            ':courseDescription' => $newCourseDescription,
            ':method' => $newMethod,
            ':category' => $newCategory,
            ':keywords' => $newKeywords,
            ':topics' => $newTopics,
            ':audience' => $newAudience,
            ':partner' => $newPartner,
            ':modified' => date('Y-m-d H:i:s'),
            ':hubInclude' => $newHubInclude,
            ':slug' => $slug
        ];

        $updateStmt->execute($params);
        if ($wasInactive) {
            $stats['reactivated']++;
        } else {
            $stats['updated']++;
        }
        fwrite($log, "\n");

    } else {
        // Insert new course
        $courseId = 'ELM_' . date('YmdHis') . '_' . rand(1000, 9999);

        $insertStmt = $db->prepare("
            INSERT INTO courses (
                CourseID, ELMCourseID, Status, CourseName, CourseDescription,
                Method, Category, Keywords, Topics,
                Audience, LearningHubPartner, Modified, HUBInclude,
                CourseNameSlug, HubIncludeSync, RegistrationLink, Platform
            ) VALUES (
                :courseId, :elmCourseId, 'Active', :courseName, :courseDescription,
                :method, :category, :keywords, :topics,
                :audience, :partner, :modified, 'Yes',
                :slug, 'Yes', :registrationLink, 'PSA Learning System'
            )
        ");

        $params = [
            ':courseId' => $courseId,
            ':elmCourseId' => $elmCourseId,
            ':courseName' => $course['Course Name'] ?? '',
            ':courseDescription' => html_entity_decode($course['Course Description'] ?? '', ENT_QUOTES | ENT_HTML5),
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
        fwrite($log, "  → ELMCourseID: {$elmCourseId}\n");
        fwrite($log, "  → CourseName: \"{$params[':courseName']}\"\n");
        fwrite($log, "  → Method: \"{$params[':method']}\"\n");
        fwrite($log, "  → Category: \"{$params[':category']}\"\n");
        fwrite($log, "  → Topics: \"{$params[':topics']}\"\n");
        fwrite($log, "  → Audience: \"{$params[':audience']}\"\n");
        fwrite($log, "  → Partner: " . ($partnerId ? $partnerId : 'null') . "\n");
        fwrite($log, "  → Platform: PSA Learning System\n");
        fwrite($log, "\n");
    }
}

// Handle PSA Learning System courses that are no longer in the feed
foreach ($existingCourses as $elmId => $existing) {
    if (!in_array($elmId, $processedELMIds) && !empty($elmId)) {
        // Check persistence flag
        if ($existing['HubIncludePersist'] === 'Yes') {
            // Keep visible but mark as inactive
            fwrite($log, "PERSISTED (Inactive): {$existing['CourseID']} - {$existing['CourseName']}\n");
            fwrite($log, "  → ELMCourseID: {$elmId}\n");
            fwrite($log, "  → HubIncludePersistState: \"Active\" → \"Inactive\"\n");
            fwrite($log, "  → Reason: Course no longer in feed but marked for persistence\n");
            fwrite($log, "\n");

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
        } else {
            // Deactivate the course
            fwrite($log, "DEACTIVATED: {$existing['CourseID']} - {$existing['CourseName']}\n");
            fwrite($log, "  → ELMCourseID: {$elmId}\n");
            fwrite($log, "  → Status: \"{$existing['Status']}\" → \"Inactive\"\n");
            fwrite($log, "  → HUBInclude: \"{$existing['HUBInclude']}\" → \"No\"\n");
            fwrite($log, "  → HubIncludeSync: \"Yes\" → \"No\"\n");
            fwrite($log, "  → Reason: Course no longer in PSA Learning System feed\n");
            fwrite($log, "\n");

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
        }
    }
}

// Write summary
fwrite($log, "\n=====================================\n");
fwrite($log, "SYNCHRONIZATION SUMMARY\n");
fwrite($log, "=====================================\n");
fwrite($log, "Date: " . date('Y-m-d H:i:s') . "\n");
fwrite($log, "Feed courses processed: " . count($courses) . "\n");
fwrite($log, "Database courses checked: " . count($existingCourses) . "\n");
fwrite($log, "\nResults:\n");
fwrite($log, "  • New courses created: {$stats['new']}\n");
fwrite($log, "  • Existing courses updated: {$stats['updated']}\n");
fwrite($log, "  • Previously inactive courses reactivated: {$stats['reactivated']}\n");
fwrite($log, "  • Courses deactivated: {$stats['deactivated']}\n");
fwrite($log, "\nScope: Only PSA Learning System platform courses with ELM Course IDs\n");
fwrite($log, "=====================================\n");
fclose($log);

// Rebuild FTS index to ensure search functionality works
try {
    $db->exec("INSERT INTO courses_fts(courses_fts) VALUES('rebuild')");
    echo "FTS index rebuilt successfully\n";
} catch (PDOException $e) {
    echo "Warning: Failed to rebuild FTS index: " . $e->getMessage() . "\n";
}

echo "Synchronization complete!\n";
echo "New: {$stats['new']}, Updated: {$stats['updated']}, Reactivated: {$stats['reactivated']}, Deactivated: {$stats['deactivated']}\n";
echo "Log written to: $logFile\n";

// Helper functions

function logFieldChanges($log, $courseId, $courseName, $fieldName, $oldValue, $newValue) {
    if ($oldValue !== $newValue) {
        $oldDisplay = $oldValue === null ? '(null)' : (strlen($oldValue) > 100 ? substr($oldValue, 0, 97) . '...' : $oldValue);
        $newDisplay = $newValue === null ? '(null)' : (strlen($newValue) > 100 ? substr($newValue, 0, 97) . '...' : $newValue);
        fwrite($log, "  → $fieldName: \"$oldDisplay\" → \"$newDisplay\"\n");
        return true;
    }
    return false;
}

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

