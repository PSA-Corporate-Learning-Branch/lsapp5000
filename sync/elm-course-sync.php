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

// Get delivery method name-to-ID mapping from database
$deliveryMethodIds = [];
$stmt = $db->query("SELECT id, name FROM delivery_methods");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $deliveryMethodIds[$row['name']] = $row['id'];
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
    $stmt = $db->query("SELECT course_id, elm_course_id, course_name, course_description, delivery_method_id, keywords, topic_id, audience_id, learninghub_partner_id, hub_published, hub_include_sync, hub_persistent, hub_persist_state, status FROM _courses WHERE platform = 'PSA Learning System' AND elm_course_id IS NOT NULL AND elm_course_id <> '' AND status = 'Active'");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $existingCourses[$row['elm_course_id']] = $row;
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
        $existingCourseStmt = $db->prepare("SELECT course_id, elm_course_id, course_name, course_description, delivery_method_id, keywords, topic_id, audience_id, learninghub_partner_id, hub_published, hub_persistent, status FROM _courses WHERE platform = 'PSA Learning System' AND elm_course_id = ? LIMIT 1");
        $existingCourseStmt->execute([$elmCourseId]);
        $existingCourse = $existingCourseStmt->fetch(PDO::FETCH_ASSOC);

        if ($existingCourse) {
            // Update existing course (whether active or inactive)
            $existing = $existingCourse;
            $courseId = $existing['course_id'];

            // Prepare new values. Both name and description are passed
            // through html_entity_decode as defense-in-depth — Stage 1 now
            // emits plain text, but historical or partner-side inputs may
            // still contain entities.
            $newCourseName = html_entity_decode($course['Course Name'] ?? '', ENT_QUOTES | ENT_HTML5);
            $newCourseDescription = html_entity_decode($course['Course Description'] ?? '', ENT_QUOTES | ENT_HTML5);
            $newMethod = $deliveryMethod;
            $newDeliveryMethodId = $deliveryMethodIds[$newMethod] ?? null;
            $newKeywords = $course['Keywords'] ?? '';
            $newTopics = $course['Topic'] ?? '';
            $newAudience = $course['Audience'] ?? '';
            $newAudienceId = $audienceIds[$newAudience] ?? null;
            $newTopicId = $topicIds[$newTopics] ?? null;
            // Only update partner if we found a valid mapping, otherwise preserve existing
            $newPartner = $partnerId !== null ? $partnerId : $existing['learninghub_partner_id'];
            $newStatus = 'Active';
            $newHubPublished = 1;
            $newHubIncludeSync = 'Yes';

            // Check for changes and log them
            $hasChanges = false;
            $wasInactive = $existing['status'] === 'Inactive';

            // First check for field changes (detection only)
            $hasFieldChanges = false;
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['course_name'], $newCourseName);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['course_description'], $newCourseDescription);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['delivery_method_id'], $newDeliveryMethodId);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['keywords'], $newKeywords);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['topic_id'], $newTopicId);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['audience_id'], $newAudienceId);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['learninghub_partner_id'], $newPartner);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged($existing['status'], $newStatus);
            $hasFieldChanges = $hasFieldChanges || hasFieldChanged((int)($existing['hub_published'] ?? 0), $newHubPublished);

            if ($wasInactive) {
                fwrite($log, "REACTIVATED: $courseId - {$course['Course Name']}\n");
                fwrite($log, "  → status: \"Inactive\" → \"Active\"\n");
                fwrite($log, "  → Reason: Course returned to PSA Learning System feed\n");
                // Database logging for reactivation
                logCourseChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'reactivated', 'status', 'Inactive', 'Active', 'Course returned to PSA Learning System feed');
                $hasChanges = true;
            } elseif ($hasFieldChanges) {
                fwrite($log, "UPDATED: $courseId - {$course['Course Name']}\n");
                $hasChanges = true;
            } else {
                // Log unchanged courses for debugging
                fwrite($log, "UNCHANGED: $courseId - {$course['Course Name']}\n");
            }

            // Log the field changes if we have updates. Field-name labels use
            // snake_case going forward; historical course_changes rows retain
            // their PascalCase labels (same partitioning as audit_log).
            if ($hasChanges) {
                // File logging (keeping for now)
                logSyncFieldChange($log, $courseId, $newCourseName, 'course_name', $existing['course_name'], $newCourseName);
                logSyncFieldChange($log, $courseId, $newCourseName, 'course_description', $existing['course_description'], $newCourseDescription);
                logSyncFieldChange($log, $courseId, $newCourseName, 'delivery_method_id', $existing['delivery_method_id'], $newDeliveryMethodId);
                logSyncFieldChange($log, $courseId, $newCourseName, 'keywords', $existing['keywords'], $newKeywords);
                logSyncFieldChange($log, $courseId, $newCourseName, 'topic_id', $existing['topic_id'], $newTopicId);
                logSyncFieldChange($log, $courseId, $newCourseName, 'audience_id', $existing['audience_id'], $newAudienceId);
                logSyncFieldChange($log, $courseId, $newCourseName, 'learninghub_partner_id', $existing['learninghub_partner_id'], $newPartner);
                logSyncFieldChange($log, $courseId, $newCourseName, 'status', $existing['status'], $newStatus);
                logSyncFieldChange($log, $courseId, $newCourseName, 'hub_published', $existing['hub_published'], $newHubPublished);

                // Database logging for field changes (only if not reactivation)
                if (!$wasInactive) {
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'course_name', $existing['course_name'], $newCourseName);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'course_description', $existing['course_description'], $newCourseDescription);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'delivery_method_id', $existing['delivery_method_id'], $newDeliveryMethodId);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'keywords', $existing['keywords'], $newKeywords);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'topic_id', $existing['topic_id'], $newTopicId);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'audience_id', $existing['audience_id'], $newAudienceId);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'learninghub_partner_id', $existing['learninghub_partner_id'], $newPartner);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'status', $existing['status'], $newStatus);
                    logFieldChange($db, $syncId, $courseId, $elmCourseId, $newCourseName, 'hub_published', $existing['hub_published'], $newHubPublished);
                }

                if ($wasInactive && !$hasFieldChanges) {
                    fwrite($log, "  → Only reactivation, no other changes\n");
                }
                fwrite($log, "\n");
            }

            $updateStmt = $db->prepare("
            UPDATE _courses SET
                course_name = :courseName,
                course_description = :courseDescription,
                delivery_method_id = :deliveryMethodId,
                keywords = :keywords,
                audience_id = :audienceId,
                topic_id = :topicId,
                learninghub_partner_id = :partner,
                modified_at = :modified,
                hub_published = :hubPublished,
                course_name_slug = :slug,
                status = 'Active',
                hub_include_sync = 'Yes'
            WHERE course_id = :courseId
        ");

            $params = [
                ':courseId' => $courseId,
                ':courseName' => $newCourseName,
                ':courseDescription' => $newCourseDescription,
                ':deliveryMethodId' => $newDeliveryMethodId,
                ':keywords' => $newKeywords,
                ':audienceId' => $newAudienceId,
                ':topicId' => $newTopicId,
                ':partner' => $newPartner,
                ':modified' => date('Y-m-d H:i:s'),
                ':hubPublished' => $newHubPublished,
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
            INSERT INTO _courses (
                course_id, elm_course_id, status, course_name, course_description,
                delivery_method_id, keywords,
                audience_id, topic_id, learninghub_partner_id, modified_at, hub_published,
                course_name_slug, hub_include_sync, registration_link, platform
            ) VALUES (
                :courseId, :elmCourseId, 'Active', :courseName, :courseDescription,
                :deliveryMethodId, :keywords,
                :audienceId, :topicId, :partner, :modified, 1,
                :slug, 'Yes', :registrationLink, 'PSA Learning System'
            )
        ");

            $params = [
            ':courseId' => $courseId,
            ':elmCourseId' => $elmCourseId,
            ':courseName' => html_entity_decode($course['Course Name'] ?? '', ENT_QUOTES | ENT_HTML5),
            ':courseDescription' => html_entity_decode($course['Course Description'] ?? '', ENT_QUOTES | ENT_HTML5),
            ':deliveryMethodId' => $deliveryMethodIds[$deliveryMethod] ?? null,
            ':keywords' => $course['Keywords'] ?? '',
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
            fwrite($log, "  → elm_course_id: {$elmCourseId}\n");
            fwrite($log, "  → course_name: \"{$params[':courseName']}\"\n");
            fwrite($log, "  → method: \"{$deliveryMethod}\"\n");
            fwrite($log, "  → topic: \"{$newTopics}\"\n");
            fwrite($log, "  → audience: \"{$newAudience}\"\n");
            fwrite($log, "  → partner: " . ($partnerId ? $partnerId : 'null') . "\n");
            fwrite($log, "  → platform: PSA Learning System\n");
            fwrite($log, "\n");
        }
    }

// Handle PSA Learning System courses that are no longer in the feed.
// Two branches depending on hub_persistent: persistent courses get their
// hub_persist_state flipped to 'inactive' (kept on the HUB with a
// "no longer available" message); non-persistent courses get stripped from
// the HUB by setting hub_published=0 and hub_include_sync='No'.
// See docs/guides/data-sync.md § "How feed publishing decides what to include".
    foreach ($existingCourses as $elmId => $existing) {
        if (!isset($processedELMIds[$elmId]) && !empty($elmId)) {
            if ((int)($existing['hub_persistent'] ?? 0) === 1) {
                // Course is flagged persistent — mark its persist state as
                // 'inactive'. Skip if it's already inactive so we don't
                // re-log a no-op transition every sync.
                $oldPersistState = (string)($existing['hub_persist_state'] ?? '');
                if ($oldPersistState === 'inactive') {
                    continue;
                }
                fwrite($log, "PERSISTED (inactive): {$existing['course_id']} - {$existing['course_name']}\n");
                fwrite($log, "  → elm_course_id: {$elmId}\n");
                fwrite($log, "  → hub_persist_state: \"{$oldPersistState}\" → \"inactive\"\n");
                fwrite($log, "  → Reason: Course no longer in feed but marked for persistence\n");
                fwrite($log, "\n");

                logCourseChange($db, $syncId, $existing['course_id'], $elmId, $existing['course_name'], 'persisted_inactive', 'hub_persist_state', $oldPersistState, 'inactive', 'Course no longer in feed but marked for persistence');

                $updateStmt = $db->prepare("
                UPDATE _courses SET
                    hub_persist_state = 'inactive',
                    modified_at = :modified
                WHERE course_id = :courseId
            ");
                $updateStmt->execute([
                    ':courseId' => $existing['course_id'],
                    ':modified' => date('Y-m-d H:i:s')
                ]);
            } else {
                // Course not flagged persistent — strip it from the hub
                // listing. Skip courses already in the terminal "removed
                // from hub" state (hub_published=0 AND hub_include_sync='No')
                // so we don't re-log a no-op transition every sync.
                $oldHubPublished = (int)($existing['hub_published'] ?? 0);
                $oldHubIncludeSync = (string)($existing['hub_include_sync'] ?? '');
                if ($oldHubPublished === 0 && strtolower($oldHubIncludeSync) === 'no') {
                    continue;
                }

                fwrite($log, "REMOVED FROM HUB: {$existing['course_id']} - {$existing['course_name']}\n");
                fwrite($log, "  → elm_course_id: {$elmId}\n");
                fwrite($log, "  → status: \"{$existing['status']}\" → \"Active\" (unchanged)\n");
                fwrite($log, "  → hub_published: {$oldHubPublished} → 0\n");
                fwrite($log, "  → hub_include_sync: \"{$oldHubIncludeSync}\" → \"No\"\n");
                fwrite($log, "  → Reason: Course no longer in PSA Learning System feed but kept active\n");
                fwrite($log, "\n");

                // Only log the columns that actually changed.
                if ($oldHubPublished !== 0) {
                    logCourseChange($db, $syncId, $existing['course_id'], $elmId, $existing['course_name'], 'removed_from_hub', 'hub_published', (string)$oldHubPublished, '0', 'Course no longer in PSA Learning System feed but kept active');
                }
                if (strtolower($oldHubIncludeSync) !== 'no') {
                    logCourseChange($db, $syncId, $existing['course_id'], $elmId, $existing['course_name'], 'removed_from_hub', 'hub_include_sync', $oldHubIncludeSync, 'No', 'Course no longer in PSA Learning System feed but kept active');
                }

                $updateStmt = $db->prepare("
                UPDATE _courses SET
                    hub_published = 0,
                    hub_include_sync = 'No',
                    modified_at = :modified
                WHERE course_id = :courseId
            ");
                $updateStmt->execute([
                ':courseId' => $existing['course_id'],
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
