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

// Set Pacific timezone for all date/time operations
date_default_timezone_set('America/Vancouver');

// Ensure sync directory exists
ensureDirectoryExists(SYNC_DIR);

// File paths (from config.php - files stored in SYNC_DIR)
$keywordsFile = SYNC_DIR . 'GBC_ATWORK_CATALOG_KEYWORDS.csv';
$catalogFile = SYNC_DIR . 'GBC_LEARNINGHUB_SYNC2.csv';
$outputFile = SYNC_DIR . 'intermediate_courses.csv';

$finalCols = ['Course Code', 'Course Name', 'Course Description', 'Delivery Method', 'Category', 'Learner Group',
              'Duration', 'Available Classes', 'Link to ELM Search', 'Course Last Modified',
              'Course Owner Org', 'Course ID', 'Keywords', 'Group', 'Audience', 'Topic'];

// Check source files exist
if (!file_exists($keywordsFile)) {
    die("Keywords file not found: $keywordsFile\n");
}
if (!file_exists($catalogFile)) {
    die("Catalog file not found: $catalogFile\n");
}

echo "Stage 1: Processing ELM data...\n";
echo "Reading keywords file...\n";

// Process keywords CSV
$keywords = processCsvFile($keywordsFile);
$keywordsByCode = mergeKeywords($keywords);

echo "Found " . count($keywordsByCode) . " courses with keywords\n";

// Process catalog CSV
echo "Reading catalog file...\n";
$courses = processCsvFile($catalogFile);
$newCourses = mergeCourses($courses, $keywordsByCode);

echo "Processed " . count($newCourses) . " unique courses\n";

// Write final course data to CSV
echo "Writing intermediate CSV...\n";
writeCsv($outputFile, $finalCols, $newCourses);

echo "Stage 1 complete!\n";
echo "Output written to: $outputFile\n";
echo "Total unique courses processed: " . count($newCourses) . "\n\n";

// Summary statistics
$partnersUsed = [];
foreach ($newCourses as $course) {
    $partner = $course[10]; // Course Owner Org column (Learning Partner)
    $partnersUsed[$partner] = ($partnersUsed[$partner] ?? 0) + 1;
}
arsort($partnersUsed);

echo "Courses by Learning Partner:\n";
foreach ($partnersUsed as $partner => $count) {
    if (!empty($partner)) {
        echo "  - $partner: $count courses\n";
    }
}

// Functions
function processCsvFile($filename)
{
    if (($handle = fopen($filename, "r")) === false) {
        return [];
    }

    $csvData = [];
    $columnNames = fgetcsv($handle, 0, ',', '"', '\\');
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

function mergeCourses($courses, $keywordsByCode)
{
    $coursesByCode = [];

    // Group courses by Course Code
    foreach ($courses as $course) {
        if (!in_array($course['Learner Group'], ['All Government of British Columbia Learners', 'Excluded Managers', 'Ministries - All'])) {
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

            if (!empty($partnerKey)) {
                $learningPartner = mapPartnerCode($partnerKey);
            } else {
                // No Keyword Type ID 1039 found, skip this course
                continue;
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
                        // the source data sometimes misclassifies topics as audiences
                        if (in_array($category, $validAudiences)) {
                            $audience = $category;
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

function mapPartnerCode($code)
{
    $partners = [
        'EMCR' => 'Emergency Management and Climate Readiness',
        'PSA' => 'PSA Corporate Learning Branch',
        'WHS' => 'Workplace Health and Safety',
        'DIGITAL' => 'Digital Academy',
        'DA' => 'Digital Academy',
        'HOIL' => 'House of Indigenous Learning',
        'HoIL' => 'House of Indigenous Learning',
        'BIG' => 'Behavioural Insights',
        'CIRMO' => 'Corporate Information and Records Management Office',
        'DIV' => 'Diversity and Inclusion',
        'D&I' => 'Diversity and Inclusion',
        'OCG' => 'Office of the Compt General',
        'LR' => 'Labour Relations',
        'SBC' => 'Service BC - Web Services Branch',
        'CLB' => 'PSA Corporate Learning Branch',
        'WHSB' => 'Workplace Health and Safety',
        'Priorities & Innovation' => 'Leadership, Engagement and Priority Initiatives',
        'DWCS' => 'Digital Workplace and Collaboration Services Branch',
        'Procurement Strategy Gov' => 'Procurement Strategy and Governance Branch',
        'Service BC Web Services Branch' => 'Service BC - Web Services Branch',
        'Benefits Design and Programs' => 'Benefits Design and Programs',
        'Coaching Services' => 'Coaching Services',
        'Conflict Management Office' => 'Conflict Management Office',
        'Labour Relations' => 'Labour Relations',
        'Corporate Ethics Program' => 'Corporate Ethics Program',
        'Gender Equity Office' => 'Gender Equity Office',
        'Executive Talent Programs' => 'Executive Talent Programs',
        'Equity and Belonging' => 'Equity and Belonging'
    ];
    return $partners[$code] ?? $code;
}

function buildCourseArray($course, $categories, $learningPartner, $keywords, $group, $audience, $topic)
{
    return [
        $course['Course Code'],
        htmlspecialchars($course['Course Name'], ENT_QUOTES, 'UTF-8'),
        trim_all($course['Course Description']),
        convertDeliveryMethod($course['Delivery Method']),
        $categories,
        $course['Learner Group'],
        'Not Listed', // Duration placeholder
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
    fputcsv($fp, $headers, ',', '"', '\\');
    foreach ($data as $fields) {
        fputcsv($fp, $fields, ',', '"', '\\');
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
