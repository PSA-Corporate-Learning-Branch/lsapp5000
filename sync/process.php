<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Stage 1: Initial Processing (process.php)
 * Merges keywords and catalog CSV files, filters courses, and creates intermediate CSV
 * Creates ONE ROW per unique course code with all keywords merged
 */

// Load application configuration
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/includes/sync_warnings.php';
require_once __DIR__ . '/includes/partner_resolver.php';

// Set Pacific timezone for all date/time operations
// Timezone set in config.php

// Ensure sync directory exists
ensureDirectoryExists(SYNC_DIR);

// File paths (from config.php - files stored in SYNC_DIR)
$keywordsFile = SYNC_DIR . 'GBC_ATWORK_CATALOG_KEYWORDS.csv';
$catalogFile = SYNC_DIR . 'GBC_LEARNINGHUB_SYNC2.csv';
$outputFile = SYNC_DIR . 'intermediate_courses.csv';
$warningsFile = SYNC_DIR . 'intermediate_warnings.json';

$finalCols = ['Course Code', 'Course Name', 'Course Description', 'Delivery Method', 'Category', 'Learner Group',
              'Available Classes', 'Link to ELM Search', 'Course Last Modified',
              'Course Owner Org', 'Course ID', 'Keywords', 'Group', 'Audience', 'Topic'];

// Check source files exist
if (!file_exists($keywordsFile)) {
    die("Keywords file not found: $keywordsFile\n");
}
if (!file_exists($catalogFile)) {
    die("Catalog file not found: $catalogFile\n");
}

// Database connection — used to resolve partner aliases and surface unknowns.
$dbPath = DATABASE_PATH;
if (!file_exists($dbPath)) {
    die("Database not found at: $dbPath\n");
}
$db = new PDO("sqlite:$dbPath");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

syncWarningsReset();

echo "Stage 1: Processing ELM data...\n";
echo "Reading keywords file...\n";

// Process keywords CSV
$keywords = processCsvFile($keywordsFile);
$keywordsByCode = mergeKeywords($keywords);

echo "Found " . count($keywordsByCode) . " courses with keywords\n";

// Process catalog CSV
echo "Reading catalog file...\n";
$courses = processCsvFile($catalogFile);
$newCourses = mergeCourses($db, $courses, $keywordsByCode);

echo "Processed " . count($newCourses) . " unique courses\n";

// Write final course data to CSV
echo "Writing intermediate CSV...\n";
writeCsv($outputFile, $finalCols, $newCourses);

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
function processCsvFile($filename)
{
    // ELM exports as Windows-1252, not UTF-8 — without conversion,
    // characters like é (0xE9 in CP1252) read as invalid UTF-8 bytes
    // and get stripped or replaced with � downstream. Detect first
    // so already-UTF-8 inputs pass through untouched. Mirrors the
    // pattern in tools/import_csv_data.php::readCSVFile().
    $content = @file_get_contents($filename);
    if ($content === false) {
        return [];
    }
    $encoding = mb_detect_encoding($content, ['UTF-8', 'Windows-1252', 'ISO-8859-1'], true);
    if ($encoding !== false && $encoding !== 'UTF-8') {
        $content = mb_convert_encoding($content, 'UTF-8', $encoding);
    }
    // Strip UTF-8 BOM if the source had one.
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);

    $handle = fopen('php://memory', 'r+');
    if ($handle === false) {
        return [];
    }
    fwrite($handle, $content);
    rewind($handle);

    $csvData = [];
    $columnNames = fgetcsv($handle, 0, ',', '"', '\\');
    if ($columnNames === false) {
        fclose($handle);
        return [];
    }
    while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
        $csvData[] = array_combine($columnNames, $row);
    }
    fclose($handle);
    return $csvData;
}

function mergeKeywords($keywords)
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

function mergeCourses(PDO $db, $courses, $keywordsByCode)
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

function buildCourseArray($course, $categories, $learningPartner, $keywords, $group, $audience, $topic)
{
    // Course Name and Description pass through as plain text. Templates
    // escape on output via htmlspecialchars(); storing pre-encoded values
    // here would force callers to double-decode and corrupt search/exports.
    return [
        $course['Course Code'],
        trim_all($course['Course Name'] ?? ''),
        trim_all($course['Course Description'] ?? ''),
        convertDeliveryMethod($course['Delivery Method']),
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

function writeCsv($filename, $headers, $data)
{
    $fp = fopen($filename, 'w');
    if ($fp === false) {
        throw new RuntimeException("Unable to open file for writing: $filename");
    }
    fputcsv($fp, $headers, ',', '"', '\\');
    foreach ($data as $fields) {
        fputcsv($fp, csvSafeRow($fields), ',', '"', '\\');
    }
    fclose($fp);
}

function trim_all($str, $what = null, $with = ' ')
{
    $what = $what ?? "\\x00-\\x20";
    return trim(preg_replace("/[" . $what . "]+/", $with, $str), $what);
}

function convertDeliveryMethod($method)
{
    $value = trim($method ?? '');
    if ($value === '') {
        return '';
    }

    $normalized = strtolower($value);

    if (strpos($normalized, 'curated pathway') !== false) {
        return 'Curated Pathway';
    }

    if (strpos($normalized, 'webinar') !== false) {
        return 'Webinar';
    }

    if (strpos($normalized, 'virtual') !== false) {
        return 'Virtual';
    }

    if (
        strpos($normalized, 'moodle') !== false ||
        strpos($normalized, 'self-directed') !== false ||
        strpos($normalized, 'self-paced') !== false ||
        strpos($normalized, 'scheduled learning activities') !== false ||
        strpos($normalized, 'elearn') !== false
    ) {
        return 'eLearning';
    }

    if (strpos($normalized, 'blended') !== false) {
        return 'Blended';
    }

    return ucwords($normalized);
}
