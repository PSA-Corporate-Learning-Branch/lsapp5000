<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Stage 1: Initial Processing (process.php)
 * Merges keywords and catalog JSON files, filters courses, and creates intermediate JSON
 * Creates ONE ROW per unique course code with all keywords merged
 */

// Load application configuration
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/includes/sync_warnings.php';
require_once __DIR__ . '/includes/partner_resolver.php';
require_once __DIR__ . '/includes/sync_helpers.php';
require_once __DIR__ . '/includes/elm_json_reader.php';

// Set Pacific timezone for all date/time operations
// Timezone set in config.php

// Ensure sync directory exists
ensureDirectoryExists(SYNC_DIR);

// File paths (from config.php - files stored in SYNC_DIR)
$outputFile = SYNC_DIR . 'intermediate_courses.json';
$allowEmpty = getenv('ELM_ALLOW_EMPTY_FEED') === '1';
// Failed processing must not leave a stale intermediate ready for Stage 2.
if (file_exists($outputFile)) {
    unlink($outputFile);
}
[$catalogFile, $keywordsFile] = elmCatalogPaths(SYNC_DIR);
$warningsFile = SYNC_DIR . 'intermediate_warnings.json';

$finalCols = elmIntermediateFields();

// Check source files exist
if (!file_exists($keywordsFile)) {
    fwrite(STDERR, "Keywords file not found: $keywordsFile\n");
    exit(1);
}
if (!file_exists($catalogFile)) {
    fwrite(STDERR, "Catalog file not found: $catalogFile\n");
    exit(1);
}

// Database connection — used to resolve partner aliases and surface unknowns.
$dbPath = DATABASE_PATH;
if (!file_exists($dbPath)) {
    fwrite(STDERR, "Database not found at: $dbPath\n");
    exit(1);
}
$db = new PDO("sqlite:$dbPath");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

syncWarningsReset();

echo "Stage 1: Processing ELM data...\n";
echo "Reading keywords file...\n";

// Process keywords JSON
$keywords = readElmJsonExport($keywordsFile, 'GBC_ATWORK_CATALOG_KEYWORDS', $allowEmpty);
$keywordsByCode = mergeKeywords($keywords);

echo "Found " . count($keywordsByCode) . " courses with keywords\n";

// Process catalog JSON
echo "Reading catalog file...\n";
$courses = readElmJsonExport($catalogFile, 'GBC_LEARNINGHUB_SYNC2', $allowEmpty);
$newCourses = mergeCourses($db, $courses, $keywordsByCode);

echo "Processed " . count($newCourses) . " unique courses\n";

// Write final course data to JSON
echo "Writing intermediate JSON...\n";
if ($newCourses === [] && !$allowEmpty) {
    throw new RuntimeException('No courses remain after filtering. Confirm the empty feed before reconciliation.');
}
$rows = array_map(static fn (array $row): array => array_combine($finalCols, array_map('strval', $row)), $newCourses);
writeElmJsonFile($outputFile, ['format' => 'lsapp-elm-courses-v1', 'numrows' => count($rows), 'rows' => $rows]);

// Persist warnings sidecar — Stage 2 reads this and folds into its run log.
writeSyncWarningsFile($warningsFile);

echo "Stage 1 complete!\n";
echo "Output written to: $outputFile\n";
echo "Total unique courses processed: " . count($newCourses) . "\n\n";

// Summary statistics — index 9 is Course Owner Org (Learning Partner) in
// the 15-column intermediate row.
$partnersUsed = [];
foreach ($newCourses as $course) {
    $partner = $course[9];
    $partnersUsed[$partner] = ($partnersUsed[$partner] ?? 0) + 1;
}
arsort($partnersUsed);

echo "Courses by Learning Partner:\n";
foreach ($partnersUsed as $partner => $count) {
    if (!empty($partner)) {
        echo "  - $partner: $count courses\n";
    }
}

$warnings = getSyncWarnings();
if (!empty($warnings)) {
    echo "\nWarnings:\n";
    echo formatSyncWarningsSummary($warnings);
}

// Functions

/**
 * Group keyword rows by course code, capturing the partner key (Keyword Type ID 1039).
 *
 * @param list<array<string, string>> $keywords
 * @return array<string, array{keywords: list<string>, partnerKey: string}>
 */
function mergeKeywords(array $keywords): array
{
    $keywordsByCode = [];
    foreach ($keywords as $keyword) {
        $code = $keyword['Course Code'];
        if (!isset($keywordsByCode[$code])) {
            $keywordsByCode[$code] = ['keywords' => [], 'partnerKey' => ''];
        }
        $key = $keyword['Keyword'];
        if ($keyword['Keyword Type ID'] == 1039) {
            $keywordsByCode[$code]['partnerKey'] = $key;
        }
        $keywordsByCode[$code]['keywords'][] = $key;
    }
    return $keywordsByCode;
}

/**
 * Filter + collapse catalog rows to one 15-column intermediate row per course code.
 *
 * @param list<array<string, string>> $courses
 * @param array<string, array{keywords: list<string>, partnerKey: string}> $keywordsByCode
 * @return list<list<string>>
 */
function mergeCourses(PDO $db, array $courses, array $keywordsByCode): array
{
    $coursesByCode = [];

    // Group courses by Course Code. The Learner Group whitelist mirrors
    // the SQL filter (GBC_ATWORK_CATALOG WHERE clause); keep them in sync.
    foreach ($courses as $course) {
        if (!in_array($course['Learner Group'], ['All Government of British Columbia Learners', 'Ministries - All'], true)) {
            continue;
        }
        $code = $course['Course Code'];
        if (!isset($coursesByCode[$code])) {
            $coursesByCode[$code] = [];
        }
        $coursesByCode[$code][] = $course;
    }

    $newCourses = [];

    // Process each course code separately
    foreach ($coursesByCode as $code => $courseEntries) {
        // Initialize variables for each course
        $categories = '';
        $kwords = '';
        $learningPartner = '';
        $audience = '';
        $group = '';
        $topic = '';

        // Get the first course entry (assuming details are the same across entries)
        $course = $courseEntries[0];

        // Get the keywords and learning partner
        if (isset($keywordsByCode[$code])) {
            $kwordsArray = $keywordsByCode[$code]['keywords'];
            $partnerKey = trim($keywordsByCode[$code]['partnerKey'] ?? '');
            $kwords = implode(', ', $kwordsArray);

            if ($partnerKey === '') {
                // No Keyword Type ID 1039 found, skip this course
                continue;
            }

            // DB-backed alias resolution (replaces hardcoded mapPartnerCode).
            // resolvePartnerAlias records a sync warning if the alias is unknown.
            [$partnerId, $canonicalName] = resolvePartnerAlias($db, $partnerKey);
            if ($canonicalName !== null) {
                $learningPartner = $canonicalName;
            } else {
                // Unknown alias — surface as warning, pass through raw value
                // so Stage 2 can decide what to do (currently: leaves the
                // course's existing LearningHubPartner untouched on update,
                // null on insert).
                $learningPartner = $partnerKey;
            }
        } else {
            // No keywords found, skip this course
            continue;
        }

        // Valid audience values from the audiences lookup table
        $validAudiences = ['All Employees', 'Executive', 'People Leaders', 'Senior Leaders'];

        // Collect categories, audience, group, topic
        foreach ($courseEntries as $entry) {
            $category = $entry['Category'];
            $shortName = $entry['Short Name'];

            if (strlen($category) > 0) {
                switch ($shortName) {
                    case 'Audience':
                        // Only accept known valid audience values;
                        // the source data sometimes misclassifies topics as audiences.
                        if (in_array($category, $validAudiences, true)) {
                            $audience = $category;
                        } else {
                            recordSyncWarning('audience_value_dropped', $category, "course $code");
                        }
                        break;
                    case 'Group':
                        $group = $category; // Store only the last value
                        break;
                    case 'Topic':
                        $topic = $category; // Store only the last value
                        break;
                    default:
                        $categories .= $category . ', ';
                        break;
                }
            }
        }

        // Trim trailing commas and spaces
        $categories = rtrim($categories, ', ');
        $audience = trim($audience);
        $group = trim($group);
        $topic = trim($topic);

        // Build the course array
        $newCourses[] = buildCourseArray($course, $categories, $learningPartner, $kwords, $group, $audience, $topic);
    }

    return $newCourses;
}

/**
 * Assemble one intermediate JSON row (15 columns) from a catalog entry.
 *
 * @param array<string, string> $course
 * @return list<string>
 */
function buildCourseArray(
    array $course,
    string $categories,
    string $learningPartner,
    string $keywords,
    string $group,
    string $audience,
    string $topic
): array {
    // Course Name and Description pass through as plain text. Templates
    // escape on output via htmlspecialchars(); storing pre-encoded values
    // here would force callers to double-decode and corrupt search/exports.
    return [
        $course['Course Code'],
        trim_all($course['Course Name'] ?? ''),
        trim_all($course['Course Description'] ?? ''),
        convertDeliveryMethod($course['Delivery Method'] ?? null),
        $categories,
        $course['Learner Group'],
        $course['Available Classes'],
        $course['Link to ELM Search'],
        $course['Course Last Modified'],
        $learningPartner,
        $course['Course ID'],
        $keywords,
        $group,
        $audience,
        $topic
    ];
}

// trim_all() and convertDeliveryMethod() now live in sync/includes/sync_helpers.php
// (extracted, strict-typed, and unit-tested in tests/Unit/SyncHelpersTest.php).
