<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Stage 2: Course Synchronization (elm-course-sync.php)
 * Synchronizes courses from intermediate CSV with course_management.db
 */

// Load application configuration
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/includes/sync_warnings.php';
require_once __DIR__ . '/includes/partner_resolver.php';

// Set Pacific timezone for all date/time operations
// Timezone set in config.php

// Database connection (from config.php)
$dbPath = DATABASE_PATH;
if (!file_exists($dbPath)) {
    die("Database not found at: $dbPath\n");
}

try {
    $db = new PDO("sqlite:$dbPath");
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage() . "\n");
}

// Register custom SQLite functions required by audit triggers
$db->sqliteCreateFunction('audit_actor', fn () => 'elm-course-sync', 0);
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

// Partner alias resolution is DB-backed via partner_aliases (see
// tools/migrate_add_partner_aliases.php). Stage 1 has already converted
// raw ELM keyword codes to canonical partner names; resolvePartnerAlias()
// here covers the case where Stage 1 couldn't (and warns on any unknowns).
syncWarningsReset();

// Get audience name-to-ID mapping from database
$audienceIds = [];
$stmt = $db->query("SELECT id, name FROM audiences");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $audienceIds[$row['name']] = $row['id'];
}

// Get topic name-to-ID mapping from database
$topicIds = [];
$stmt = $db->query("SELECT id, name FROM topics");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $topicIds[$row['name']] = $row['id'];
}

// Read intermediate CSV (from Stage 1 process.php)
$csvFile = SYNC_DIR . 'intermediate_courses.csv';
if (!file_exists($csvFile)) {
    die("Intermediate CSV not found. Please run Stage 1 (process.php) first.\n");
}

$courses = [];
if (($handle = fopen($csvFile, 'r')) !== false) {
    $headers = fgetcsv($handle, 0, ',', '"', '\\');
    while (($data = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
        $course = array_combine($headers, $data);
        $courses[] = $course;
    }
    fclose($handle);
}

ensureSyncLoggingTables($db);

$syncId = null;
$logFile = null;
$log = null;

try {
    // Start database logging
    $syncId = startSyncRun($db);

    // Ensure log directory exists
    ensureDirectoryExists(SYNC_LOGS_DIR);

    // Open log file (keeping file logging as backup)
    $logFile = SYNC_LOGS_DIR . 'sync_log_' . date('Y-m-d_His') . '.txt';
    $log = fopen($logFile, 'w');
    if ($log === false) {
        throw new RuntimeException("Unable to create sync log file at $logFile");
    }
    fwrite($log, "Course Synchronization Log - " . date('Y-m-d H:i:s') . "\n");
    fwrite($log, "=====================================\n");
    fwrite($log, "Sync ID: $syncId\n\n");

    // Surface Stage 1 warnings (sidecar produced by process.php)
    $stage1WarningsFile = SYNC_DIR . 'intermediate_warnings.json';
    $stage1Warnings = readSyncWarningsFile($stage1WarningsFile);
    if (!empty($stage1Warnings)) {
        fwrite($log, "Stage 1 warnings:\n");
        fwrite($log, formatSyncWarningsSummary($stage1Warnings));
        fwrite($log, "\n");
    }

// Get existing ACTIVE courses from database that are from PSA Learning System
    $existingCourses = [];
    $stmt = $db->query("SELECT CourseID, ELMCourseID, CourseName, CourseDescription, Method, Category, Keywords, Topics, Audience, LearningHubPartner, HUBInclude, HubIncludeSync, HubIncludePersist, HubIncludePersistState, Status FROM courses WHERE Platform = 'PSA Learning System' AND ELMCourseID IS NOT NULL AND ELMCourseID <> '' AND Status = 'Active'");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $existingCourses[$row['ELMCourseID']] = $row;
    }

// Track statistics
    $stats = [
    'new' => 0,
    'updated' => 0,
    'reactivated' => 0,
    'unchanged' => 0,
    'removed_from_hub' => 0
    ];

// Process each course from the feed
    $processedELMIds = [];
    foreach ($courses as $course) {
        $elmCourseId = $course['Course ID'] ?? '';
        if (empty($elmCourseId)) {
            continue;
        }

        $processedELMIds[$elmCourseId] = true;

        // Resolve partner via DB-backed alias map. Stage 1 has typically
        // already canonicalized this; the resolver covers fallthrough cases
        // and records a warning for unknowns.
        $partnerName = $course['Course Owner Org'] ?? '';
        [$partnerId, $resolvedName] = resolvePartnerAlias($db, (string)$partnerName);
        if ($resolvedName !== null) {
            $partnerName = $resolvedName;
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

            // Prepare new values. Both name and description are passed
            // through html_entity_decode as defense-in-depth — Stage 1 now
            // emits plain text, but historical or partner-side inputs may
            // still contain entities.
            $newCourseName = html_entity_decode($course['Course Name'] ?? '', ENT_QUOTES | ENT_HTML5);
            $newCourseDescription = html_entity_decode($course['Course Description'] ?? '', ENT_QUOTES | ENT_HTML5);
            $newMethod = $deliveryMethod;
            // Preserve existing Category unless CSV has a non-empty value
            $csvCategory = trim($course['Category'] ?? '');
            $newCategory = !empty($csvCategory) ? $csvCategory : $existing['Category'];
            $newKeywords = $course['Keywords'] ?? '';
            $newTopics = $course['Topic'] ?? '';
            $newAudience = $course['Audience'] ?? '';
            $newAudienceId = $audienceIds[$newAudience] ?? null;
            $newTopicId = $topicIds[$newTopics] ?? null;
            // Only update partner if we found a valid mapping, otherwise preserve existing
            $newPartner = $partnerId !== null ? $partnerId : $existing['LearningHubPartner'];
            $newStatus = 'Active';
            $newHubInclude = 'Yes';
            $newHubIncludeSync = 'Yes';

            // Check for changes and log them
            $hasChanges = false;
            $wasInactive = $existing['Status'] === 'Inactive';

            // First check for field changes (detection only)
            $hasFieldChanges = false;
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['CourseName'], $newCourseName);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['CourseDescription'], $newCourseDescription);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['Method'], $newMethod);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['Category'], $newCategory);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['Keywords'], $newKeywords);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['Topics'], $newTopics);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['Audience'], $newAudience);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['LearningHubPartner'], $newPartner);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['Status'], $newStatus);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['HUBInclude'], $newHubInclude);

            if ($wasInactive) {
                fwrite($log, "REACTIVATED: $courseId - {$course['Course Name']}\n");
                fwrite($log, "  → Status: \"Inactive\" → \"Active\"\n");
                fwrite($log, "  → Reason: Course returned to PSA Learning System feed\n");
                // Database logging for reactivation
                logCourseChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'reactivated', 'Status', 'Inactive', 'Active', 'Course returned to PSA Learning System feed');
                $hasChanges = true;
            } elseif ($hasFieldChanges) {
                fwrite($log, "UPDATED: $courseId - {$course['Course Name']}\n");
                $hasChanges = true;
            } else {
                // Log unchanged courses for debugging
                fwrite($log, "UNCHANGED: $courseId - {$course['Course Name']}\n");
            }

            // Log the field changes if we have updates
            if ($hasChanges) {
                // File logging (keeping for now)
                logSyncFieldChange($log, $courseId, $newCourseName, 'CourseName', $existing['CourseName'], $newCourseName);
                logSyncFieldChange($log, $courseId, $newCourseName, 'CourseDescription', $existing['CourseDescription'], $newCourseDescription);
                logSyncFieldChange($log, $courseId, $newCourseName, 'Method', $existing['Method'], $newMethod);
                logSyncFieldChange($log, $courseId, $newCourseName, 'Category', $existing['Category'], $newCategory);
                logSyncFieldChange($log, $courseId, $newCourseName, 'Keywords', $existing['Keywords'], $newKeywords);
                logSyncFieldChange($log, $courseId, $newCourseName, 'Topics', $existing['Topics'], $newTopics);
                logSyncFieldChange($log, $courseId, $newCourseName, 'Audience', $existing['Audience'], $newAudience);
                logSyncFieldChange($log, $courseId, $newCourseName, 'LearningHubPartner', $existing['LearningHubPartner'], $newPartner);
                logSyncFieldChange($log, $courseId, $newCourseName, 'Status', $existing['Status'], $newStatus);
                logSyncFieldChange($log, $courseId, $newCourseName, 'HUBInclude', $existing['HUBInclude'], $newHubInclude);

                // Database logging for field changes (only if not reactivation)
                if (!$wasInactive) {
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'CourseName', $existing['CourseName'], $newCourseName);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'CourseDescription', $existing['CourseDescription'], $newCourseDescription);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'Method', $existing['Method'], $newMethod);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'Category', $existing['Category'], $newCategory);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'Keywords', $existing['Keywords'], $newKeywords);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'Topics', $existing['Topics'], $newTopics);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'Audience', $existing['Audience'], $newAudience);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'LearningHubPartner', $existing['LearningHubPartner'], $newPartner);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'Status', $existing['Status'], $newStatus);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'HUBInclude', $existing['HUBInclude'], $newHubInclude);
                }

                if ($wasInactive && !$hasFieldChanges) {
                    fwrite($log, "  → Only reactivation, no other changes\n");
                }
                fwrite($log, "\n");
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
                audience_id = :audienceId,
                topic_id = :topicId,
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
                ':audienceId' => $newAudienceId,
                ':topicId' => $newTopicId,
                ':partner' => $newPartner,
                ':modified' => date('Y-m-d H:i:s'),
                ':hubInclude' => $newHubInclude,
                ':slug' => $slug
            ];

            $updateStmt->execute($params);
            if ($wasInactive) {
                $stats['reactivated']++;
            } elseif ($hasFieldChanges) {
                $stats['updated']++;
            } else {
                $stats['unchanged']++;
            }
        } else {
            // Insert new course
            $courseId = 'ELM_' . date('YmdHis') . '_' . rand(1000, 9999);

            $newAudience = $course['Audience'] ?? '';
            $newTopics = $course['Topic'] ?? '';
            $newAudienceId = $audienceIds[$newAudience] ?? null;
            $newTopicId = $topicIds[$newTopics] ?? null;

            $insertStmt = $db->prepare("
            INSERT INTO courses (
                CourseID, ELMCourseID, Status, CourseName, CourseDescription,
                Method, Category, Keywords, Topics,
                Audience, audience_id, topic_id, LearningHubPartner, Modified, HUBInclude,
                CourseNameSlug, HubIncludeSync, RegistrationLink, Platform
            ) VALUES (
                :courseId, :elmCourseId, 'Active', :courseName, :courseDescription,
                :method, :category, :keywords, :topics,
                :audience, :audienceId, :topicId, :partner, :modified, 'Yes',
                :slug, 'Yes', :registrationLink, 'PSA Learning System'
            )
        ");

            $params = [
            ':courseId' => $courseId,
            ':elmCourseId' => $elmCourseId,
            ':courseName' => html_entity_decode($course['Course Name'] ?? '', ENT_QUOTES | ENT_HTML5),
            ':courseDescription' => html_entity_decode($course['Course Description'] ?? '', ENT_QUOTES | ENT_HTML5),
            ':method' => $deliveryMethod,
            ':category' => $course['Category'] ?? '',
            ':keywords' => $course['Keywords'] ?? '',
            ':topics' => $newTopics,
            ':audience' => $newAudience,
            ':audienceId' => $newAudienceId,
            ':topicId' => $newTopicId,
            ':partner' => $partnerId,
            ':modified' => date('Y-m-d H:i:s'),
            ':slug' => $slug,
            ':registrationLink' => $course['Link to ELM Search'] ?? ''
            ];

            $insertStmt->execute($params);
            $stats['new']++;

            // Database logging for new course
            logCourseChange($db, $syncId, $courseId, $elmCourseId, $params[':courseName'], 'new', null, null, null, 'New course from PSA Learning System feed');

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
        if (!isset($processedELMIds[$elmId]) && !empty($elmId)) {
            // Check persistence flag (case insensitive)
            if (strtolower((string)$existing['HubIncludePersist']) === 'yes') {
                // Course is flagged persistent — mark its persist state as
                // Inactive. Skip if it's already Inactive so we don't
                // re-log a no-op transition every sync.
                $oldPersistState = (string)($existing['HubIncludePersistState'] ?? '');
                if (strtolower($oldPersistState) === 'inactive') {
                    continue;
                }
                fwrite($log, "PERSISTED (Inactive): {$existing['CourseID']} - {$existing['CourseName']}\n");
                fwrite($log, "  → ELMCourseID: {$elmId}\n");
                fwrite($log, "  → HubIncludePersistState: \"{$oldPersistState}\" → \"Inactive\"\n");
                fwrite($log, "  → Reason: Course no longer in feed but marked for persistence\n");
                fwrite($log, "\n");

                logCourseChange($db, $syncId, $existing['CourseID'], $elmId, $existing['CourseName'], 'persisted_inactive', 'HubIncludePersistState', $oldPersistState, 'Inactive', 'Course no longer in feed but marked for persistence');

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
                // Course not flagged persistent — strip it from the hub
                // listing. Skip courses already in the terminal "removed
                // from hub" state (HUBInclude='No' AND HubIncludeSync='No')
                // so we don't re-log a no-op transition every sync.
                $oldHubInclude = (string)($existing['HUBInclude'] ?? '');
                $oldHubIncludeSync = (string)($existing['HubIncludeSync'] ?? '');
                if (strtolower($oldHubInclude) === 'no' && strtolower($oldHubIncludeSync) === 'no') {
                    continue;
                }

                fwrite($log, "REMOVED FROM HUB: {$existing['CourseID']} - {$existing['CourseName']}\n");
                fwrite($log, "  → ELMCourseID: {$elmId}\n");
                fwrite($log, "  → Status: \"{$existing['Status']}\" → \"Active\" (unchanged)\n");
                fwrite($log, "  → HUBInclude: \"{$oldHubInclude}\" → \"No\"\n");
                fwrite($log, "  → HubIncludeSync: \"{$oldHubIncludeSync}\" → \"No\"\n");
                fwrite($log, "  → Reason: Course no longer in PSA Learning System feed but kept active\n");
                fwrite($log, "\n");

                // Only log the columns that actually changed.
                if (strtolower($oldHubInclude) !== 'no') {
                    logCourseChange($db, $syncId, $existing['CourseID'], $elmId, $existing['CourseName'], 'removed_from_hub', 'HUBInclude', $oldHubInclude, 'No', 'Course no longer in PSA Learning System feed but kept active');
                }
                if (strtolower($oldHubIncludeSync) !== 'no') {
                    logCourseChange($db, $syncId, $existing['CourseID'], $elmId, $existing['CourseName'], 'removed_from_hub', 'HubIncludeSync', $oldHubIncludeSync, 'No', 'Course no longer in PSA Learning System feed but kept active');
                }

                $updateStmt = $db->prepare("
                UPDATE courses SET
                    HUBInclude = 'No',
                    HubIncludeSync = 'No',
                    Modified = :modified
                WHERE CourseID = :courseId
            ");
                $updateStmt->execute([
                ':courseId' => $existing['CourseID'],
                ':modified' => date('Y-m-d H:i:s')
                ]);
                $stats['removed_from_hub']++;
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
    fwrite($log, "  • Courses unchanged: {$stats['unchanged']}\n");
    fwrite($log, "  • Courses removed from Hub (but kept active): {$stats['removed_from_hub']}\n");
    fwrite($log, "\nScope: Only PSA Learning System platform courses with ELM Course IDs\n");

    $stage2Warnings = getSyncWarnings();
    if (!empty($stage2Warnings)) {
        fwrite($log, "\nStage 2 warnings:\n");
        fwrite($log, formatSyncWarningsSummary($stage2Warnings));
    }

    fwrite($log, "=====================================\n");
    fclose($log);
    $log = null;

// Complete database logging
    $stats['feed_processed'] = count($courses);
    $stats['db_checked'] = count($existingCourses);
    completeSyncRun($db, $syncId, $stats, $logFile);

// Rebuild FTS index to ensure search functionality works
    try {
        $db->exec("INSERT INTO courses_fts(courses_fts) VALUES('rebuild')");
        echo "FTS index rebuilt successfully\n";
    } catch (PDOException $e) {
        echo "Warning: Failed to rebuild FTS index: " . $e->getMessage() . "\n";
    }

    echo "Synchronization complete!\n";
    echo "Sync ID: $syncId\n";
    echo "New: {$stats['new']}, Updated: {$stats['updated']}, Reactivated: {$stats['reactivated']}, Unchanged: {$stats['unchanged']}, Removed from Hub: {$stats['removed_from_hub']}\n";
    echo "Log written to: $logFile\n";
    echo "Database logging completed for sync run $syncId\n";
} catch (Throwable $e) {
    if (is_resource($log)) {
        fwrite($log, "\nERROR: " . $e->getMessage() . "\n");
        fclose($log);
        $log = null;
    }

    if ($syncId !== null) {
        failSyncRun($db, $syncId, $e->getMessage(), $logFile);
    }

    $errorMessage = $e->getMessage();
    if (defined('STDERR')) {
        fwrite(STDERR, "Synchronization failed: $errorMessage\n");
    } else {
        echo "Synchronization failed: $errorMessage\n";
    }
    exit(1);
}

// Database Logging Functions

function startSyncRun($db)
{
    $stmt = $db->prepare("
        INSERT INTO sync_runs (started_at, status)
        VALUES (datetime('now', 'localtime'), 'running')
    ");
    $stmt->execute();
    return $db->lastInsertId();
}

function completeSyncRun($db, $syncId, $stats, $logFile = null)
{
    $stmt = $db->prepare("
        UPDATE sync_runs SET
            completed_at = datetime('now', 'localtime'),
            status = 'completed',
            feed_courses_processed = :feed_processed,
            database_courses_checked = :db_checked,
            new_courses = :new,
            updated_courses = :updated,
            reactivated_courses = :reactivated,
            unchanged_courses = :unchanged,
            removed_from_hub = :removed,
            log_file_path = :log_file
        WHERE sync_id = :sync_id
    ");
    $stmt->execute([
        ':sync_id' => $syncId,
        ':feed_processed' => $stats['feed_processed'] ?? 0,
        ':db_checked' => $stats['db_checked'] ?? 0,
        ':new' => $stats['new'] ?? 0,
        ':updated' => $stats['updated'] ?? 0,
        ':reactivated' => $stats['reactivated'] ?? 0,
        ':unchanged' => $stats['unchanged'] ?? 0,
        ':removed' => $stats['removed_from_hub'] ?? 0,
        ':log_file' => $logFile
    ]);
}

function failSyncRun($db, $syncId, $errorMessage, $logFile = null)
{
    if ($syncId === null) {
        return;
    }

    $message = substr($errorMessage ?? 'Unknown error', 0, 2000);
    $stmt = $db->prepare("
        UPDATE sync_runs SET
            completed_at = datetime('now', 'localtime'),
            status = 'error',
            error_message = :error_message,
            log_file_path = COALESCE(:log_file, log_file_path)
        WHERE sync_id = :sync_id
    ");
    $stmt->execute([
        ':sync_id' => $syncId,
        ':error_message' => $message,
        ':log_file' => $logFile
    ]);
}

function logCourseChange($db, $syncId, $courseId, $elmCourseId, $courseName, $changeType, $fieldName = null, $oldValue = null, $newValue = null, $reason = null)
{
    $stmt = $db->prepare("
        INSERT INTO course_changes (
            sync_id, course_id, elm_course_id, course_name,
            change_type, field_name, old_value, new_value, change_reason
        ) VALUES (
            :sync_id, :course_id, :elm_course_id, :course_name,
            :change_type, :field_name, :old_value, :new_value, :reason
        )
    ");
    $stmt->execute([
        ':sync_id' => $syncId,
        ':course_id' => $courseId,
        ':elm_course_id' => $elmCourseId,
        ':course_name' => $courseName,
        ':change_type' => $changeType,
        ':field_name' => $fieldName,
        ':old_value' => $oldValue,
        ':new_value' => $newValue,
        ':reason' => $reason
    ]);
}

function logFieldChange($db, $syncId, $courseId, $elmCourseId, $courseName, $fieldName, $oldValue, $newValue)
{
    if ($oldValue !== $newValue) {
        logCourseChange($db, $syncId, $courseId, $elmCourseId, $courseName, 'updated', $fieldName, $oldValue, $newValue);
        return true;
    }
    return false;
}

// Helper functions

function hasFieldChanged($oldValue, $newValue)
{
    return $oldValue !== $newValue;
}

function logSyncFieldChange($log, $courseId, $courseName, $fieldName, $oldValue, $newValue)
{
    if ($oldValue !== $newValue) {
        $oldDisplay = $oldValue === null ? '(null)' : (strlen($oldValue) > 100 ? substr($oldValue, 0, 97) . '...' : $oldValue);
        $newDisplay = $newValue === null ? '(null)' : (strlen($newValue) > 100 ? substr($newValue, 0, 97) . '...' : $newValue);
        fwrite($log, "  → $fieldName: \"$oldDisplay\" → \"$newDisplay\"\n");
        return true;
    }
    return false;
}

function generateSlug($text)
{
    $text = strtolower($text);
    $text = preg_replace('/[^a-z0-9-]+/', '-', $text);
    $text = preg_replace('/-+/', '-', $text);
    $text = trim($text, '-');
    return $text;
}

function normalizeDeliveryMethod($method)
{
    $value = trim((string) $method);
    if ($value === '') {
        return '';
    }

    $normalized = strtolower($value);

    if (strpos($normalized, 'curated pathway') !== false) {
        return 'Curated Pathway';
    }

    if (strpos($normalized, 'virtual') !== false || strpos($normalized, 'online') !== false) {
        return 'Virtual';
    }

    if (
        strpos($normalized, 'moodle') !== false ||
        strpos($normalized, 'elearn') !== false ||
        strpos($normalized, 'self-paced') !== false ||
        strpos($normalized, 'self directed') !== false
    ) {
        return 'eLearning';
    }

    if (strpos($normalized, 'class') !== false || strpos($normalized, 'person') !== false) {
        return 'Classroom';
    }

    if (strpos($normalized, 'webinar') !== false) {
        return 'Webinar';
    }

    if (strpos($normalized, 'blend') !== false) {
        return 'Blended';
    }

    return ucwords($normalized);
}

function ensureSyncLoggingTables($db)
{
    $schemaFile = __DIR__ . '/schema.sql';
    if (!file_exists($schemaFile)) {
        throw new RuntimeException("Sync logging schema file not found at $schemaFile");
    }

    $schemaSql = file_get_contents($schemaFile);
    if ($schemaSql === false) {
        throw new RuntimeException("Unable to read sync logging schema file at $schemaFile");
    }

    $db->exec($schemaSql);
}
