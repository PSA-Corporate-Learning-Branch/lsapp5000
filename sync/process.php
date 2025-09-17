<?php
/**
 * Stage 1: Initial Processing (process.php)
 * Merges keywords and catalog CSV files, filters courses, and creates intermediate CSV
 */

// File paths
$keywordsFile = __DIR__ . '/GBC_ATWORK_CATALOG_KEYWORDS.csv';
$catalogFile = __DIR__ . '/GBC_LEARNINGHUB_SYNC2.csv';
$outputFile = __DIR__ . '/intermediate_courses.csv';

// Partner code to full name mapping
$partnerMapping = [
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
    'WHS' => 'Workplace Health and Safety',
    'WHSB' => 'Workplace Health and Safety'
];

// Check source files exist
if (!file_exists($keywordsFile)) {
    die("Keywords file not found: $keywordsFile\n");
}
if (!file_exists($catalogFile)) {
    die("Catalog file not found: $catalogFile\n");
}

echo "Stage 1: Processing ELM data...\n";
echo "Reading keywords file...\n";

// Step 1: Parse keywords CSV
$keywords = [];
$partnersFound = [];
if (($handle = fopen($keywordsFile, 'r')) !== FALSE) {
    $headers = fgetcsv($handle, 0, ',', '"', '\\');

    while (($data = fgetcsv($handle, 0, ',', '"', '\\')) !== FALSE) {
        $courseCode = trim($data[0] ?? '');
        $keyword = trim($data[2] ?? '');
        $typeId = trim($data[3] ?? '');

        if (empty($courseCode)) continue;

        if (!isset($keywords[$courseCode])) {
            $keywords[$courseCode] = [
                'keywords' => [],
                'partner' => '',
                'audience' => [],
                'topic' => [],
                'group' => []
            ];
        }

        // Type ID 1039 identifies Learning Partner
        if ($typeId == '1039') {
            $keywords[$courseCode]['partner'] = $keyword;
            $partnersFound[$keyword] = true;
        } else {
            // Categorize keywords by type
            $keywordLower = strtolower($keyword);

            if (strpos($keywordLower, 'audience:') === 0) {
                $keywords[$courseCode]['audience'][] = substr($keyword, 9);
            } elseif (strpos($keywordLower, 'topic:') === 0) {
                $keywords[$courseCode]['topic'][] = substr($keyword, 6);
            } elseif (strpos($keywordLower, 'group:') === 0) {
                $keywords[$courseCode]['group'][] = substr($keyword, 6);
            } else {
                $keywords[$courseCode]['keywords'][] = $keyword;
            }
        }
    }
    fclose($handle);
}

echo "Found " . count($keywords) . " courses with keywords\n";
echo "Partners found: " . implode(', ', array_keys($partnersFound)) . "\n\n";

// Step 2: Parse catalog CSV and filter courses
echo "Reading catalog file and filtering courses...\n";

$courses = [];
$skippedCount = 0;
$includedCount = 0;

if (($handle = fopen($catalogFile, 'r')) !== FALSE) {
    $headers = fgetcsv($handle, 0, ',', '"', '\\');

    // Find column indices
    $colMap = array_flip($headers);

    while (($data = fgetcsv($handle, 0, ',', '"', '\\')) !== FALSE) {
        // Extract fields using column map
        $courseCode = trim($data[$colMap['Course Code']] ?? '');
        $learnerGroup = trim($data[$colMap['Learner Group']] ?? '');

        // Filter by Learner Group
        $allowedGroups = [
            'All Government of British Columbia Learners',
            'Excluded Managers',
            'Ministries - All'
        ];

        if (!in_array($learnerGroup, $allowedGroups)) {
            $skippedCount++;
            continue;
        }

        $includedCount++;

        // Get course keywords data
        $courseKeywords = $keywords[$courseCode] ?? [
            'keywords' => [],
            'partner' => '',
            'audience' => [],
            'topic' => [],
            'group' => []
        ];

        // Process Short Name field for categorization
        $shortName = trim($data[$colMap['Short Name']] ?? '');
        $shortNameLower = strtolower($shortName);

        $audience = '';
        $group = '';
        $topic = '';
        $categories = [];

        // Categorize based on Short Name content
        if (strpos($shortNameLower, 'audience') !== false) {
            $audience = $shortName;
        } elseif (strpos($shortNameLower, 'group') !== false) {
            $group = $shortName;
        } elseif (strpos($shortNameLower, 'topic') !== false) {
            $topic = $shortName;
        } else {
            $categories[] = $shortName;
        }

        // Merge with keyword-based categorization
        if (empty($audience) && !empty($courseKeywords['audience'])) {
            $audience = implode(', ', $courseKeywords['audience']);
        }
        if (empty($group) && !empty($courseKeywords['group'])) {
            $group = implode(', ', $courseKeywords['group']);
        }
        if (empty($topic) && !empty($courseKeywords['topic'])) {
            $topic = implode(', ', $courseKeywords['topic']);
        }

        // Map partner code to full name
        $partner = $courseKeywords['partner'];
        if (!empty($partner) && isset($partnerMapping[$partner])) {
            $partner = $partnerMapping[$partner];
        }

        // Extract duration from course name or description
        $duration = extractDuration(
            $data[$colMap['Course Name']] ?? '',
            $data[$colMap['Course Description']] ?? ''
        );

        // Combine categories
        $allCategories = array_merge(
            $categories,
            explode(',', $data[$colMap['Category']] ?? '')
        );
        $allCategories = array_unique(array_filter(array_map('trim', $allCategories)));

        // Build course record
        $courses[] = [
            'Course Code' => $courseCode,
            'Course Name' => trim($data[$colMap['Course Name']] ?? ''),
            'Course Description' => trim($data[$colMap['Course Description']] ?? ''),
            'Delivery Method' => normalizeDeliveryMethod($data[$colMap['Delivery Method']] ?? ''),
            'Category' => implode(', ', $allCategories),
            'Learner Group' => $learnerGroup,
            'Duration' => $duration,
            'Available Classes' => trim($data[$colMap['Available Classes']] ?? ''),
            'Link to ELM Search' => trim($data[$colMap['Link to ELM Search']] ?? ''),
            'Course Last Modified' => trim($data[$colMap['Course Last Modified']] ?? ''),
            'Course Owner Org' => trim($data[$colMap['Course Owner Org']] ?? ''),
            'Course ID' => trim($data[$colMap['Course ID']] ?? ''),
            'Keywords' => implode(', ', $courseKeywords['keywords']),
            'Learning Partner' => $partner,
            'Group' => $group,
            'Audience' => $audience,
            'Topic' => $topic
        ];
    }
    fclose($handle);
}

echo "Included $includedCount courses (skipped $skippedCount)\n";

// Step 3: Write intermediate CSV
echo "Writing intermediate CSV...\n";

$output = fopen($outputFile, 'w');

// Write headers
$headers = array_keys($courses[0] ?? [
    'Course Code', 'Course Name', 'Course Description', 'Delivery Method',
    'Category', 'Learner Group', 'Duration', 'Available Classes',
    'Link to ELM Search', 'Course Last Modified', 'Course Owner Org',
    'Course ID', 'Keywords', 'Learning Partner', 'Group', 'Audience', 'Topic'
]);
fputcsv($output, $headers, ',', '"', '\\');

// Write data
foreach ($courses as $course) {
    fputcsv($output, $course, ',', '"', '\\');
}

fclose($output);

echo "Stage 1 complete!\n";
echo "Output written to: $outputFile\n";
echo "Total courses processed: " . count($courses) . "\n\n";

// Summary statistics
$partnersUsed = array_count_values(array_column($courses, 'Learning Partner'));
arsort($partnersUsed);

echo "Courses by Learning Partner:\n";
foreach ($partnersUsed as $partner => $count) {
    if (!empty($partner)) {
        echo "  - $partner: $count courses\n";
    }
}

$emptyPartnerCount = $partnersUsed[''] ?? 0;
echo "  - No partner assigned: $emptyPartnerCount courses\n";

// Helper functions

function normalizeDeliveryMethod($method) {
    $method = strtolower(trim($method));

    if (strpos($method, 'virtual') !== false || strpos($method, 'webinar') !== false) {
        return 'Virtual';
    }
    if (strpos($method, 'moodle') !== false || strpos($method, 'elearn') !== false ||
        strpos($method, 'online') !== false || strpos($method, 'self-paced') !== false) {
        return 'eLearning';
    }
    if (strpos($method, 'classroom') !== false || strpos($method, 'in-person') !== false ||
        strpos($method, 'face-to-face') !== false) {
        return 'Classroom';
    }
    if (strpos($method, 'blend') !== false || strpos($method, 'hybrid') !== false) {
        return 'Blended';
    }

    // Keep original if no match
    return ucfirst($method);
}

function extractDuration($courseName, $courseDescription) {
    // Look for patterns like "2 days", "3 hours", "90 minutes" etc.
    $text = $courseName . ' ' . $courseDescription;

    // Common duration patterns
    $patterns = [
        '/(\d+)\s*days?/i' => 'days',
        '/(\d+)\s*hours?/i' => 'hours',
        '/(\d+)\s*minutes?/i' => 'minutes',
        '/(\d+)\s*mins?/i' => 'minutes',
        '/(\d+\.?\d*)\s*hrs?/i' => 'hours',
        '/half[\s-]?day/i' => '0.5 days',
        '/full[\s-]?day/i' => '1 day'
    ];

    foreach ($patterns as $pattern => $unit) {
        if (preg_match($pattern, $text, $matches)) {
            if (is_numeric($matches[0])) {
                return $matches[1] . ' ' . $unit;
            } else {
                return $matches[0];
            }
        }
    }

    return '';
}