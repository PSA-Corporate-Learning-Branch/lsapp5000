<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Stage 3: Publish JSON Feeds
 *
 * Generates JSON feed files from the database and publishes them to
 * PUBLISH_DIR for consumption by the LearningHUB website.
 *
 * Outputs:
 *   1. bcps-corporate-learning-courses.json  — JSON Feed 1.0 of active Hub courses
 *   2. bcps-corporate-learning-partners.json  — active partners (admin contacts stripped)
 *   3. bcps-development-partners.json         — development partners with contacts
 *
 * Publish directory:
 *   - Development: storage/publish/   (default)
 *   - Production:  set PUBLISH_DIR in config.local.php
 *                  e.g. define('PUBLISH_DIR', 'E:/WebSites/lsapp-data/');
 *
 * The production server uses a symlink from the public web root to this
 * directory, working around IIS App Pool file system restrictions.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/includes/feed_publish_helpers.php';

// Publish directory — configurable for production cross-pool publishing
if (!defined('PUBLISH_DIR')) {
    define('PUBLISH_DIR', normalizePath(STORAGE_DIR . 'publish' . DIRECTORY_SEPARATOR));
}

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Error: Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

// Register audit functions (not strictly needed for reads, but avoids errors if triggers fire)
$db->sqliteCreateFunction('audit_actor', fn () => 'feed-publish', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', fn () => null, 2);

ensureDirectoryExists(PUBLISH_DIR);

$errors = [];
$counts = [];

// ═══════════════════════════════════════════════════════════════════════
// 1. Course Feed (JSON Feed 1.0)
// ═══════════════════════════════════════════════════════════════════════

// hub_published is the single gate for what gets published. See
// docs/guides/data-sync.md § "How feed publishing decides what to include"
// for the full model — HubIncludeSync, hub_persistent, hub_persist_state,
// hub_persist_message, and hub_persist_expires_at are layered on top of
// this and handled later in the loop.
$courses = $db->query("
    SELECT c.*, p.name AS PartnerName, dm.name AS Method, a.name AS Audience, t.name AS Topics
    FROM courses c
    LEFT JOIN partners p ON c.LearningHubPartner = p.id
    LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
    LEFT JOIN audiences a ON a.id = c.audience_id
    LEFT JOIN topics t ON t.id = c.topic_id
    WHERE c.Status = 'Active'
      AND c.hub_published = 1
      AND c.LearningHubPartner IS NOT NULL
    ORDER BY c.CourseName
")->fetchAll();

// Load development partner relationships
$devPartnerStmt = $db->prepare("
    SELECT dp.id, dp.status, dp.type, dp.name, dp.description, dp.url,
           dp.contact_name, dp.contact_email
    FROM courses_development_partners cdp
    JOIN development_partners dp ON cdp.development_partner_id = dp.id
    WHERE cdp.course_id = ?
    ORDER BY dp.name
");

$feedItems = [];
foreach ($courses as $course) {
    $description = $course['CourseDescription'] ?? '';
    $description = str_replace('&nbsp;', ' ', $description);
    $description = html_entity_decode($description, ENT_QUOTES, 'UTF-8');
    // Sanitize malformed UTF-8 that would cause json_encode to fail
    $description = mb_convert_encoding($description, 'UTF-8', 'UTF-8');

    $registrationUrl = buildFeedRegistrationUrl($course);

    // Persistence flags. Once hub_persist_expires_at has passed, suppress the
    // persistence treatment so the feed item returns to a normal course listing.
    $persistent = (int)($course['hub_persistent'] ?? 0) === 1;
    $expiresAt = (string)($course['hub_persist_expires_at'] ?? '');
    $expiresTs = ($expiresAt !== '') ? strtotime($expiresAt) : false;
    $expired = $expiresTs !== false && $expiresTs < time();
    $persistentEffective = $persistent && !$expired;

    $item = [
        'id' => !empty($course['ItemCode']) ? $course['ItemCode'] : $course['CourseID'],
        'title' => $course['CourseName'] ?? '',
        'summary' => $description,
        'content_text' => $course['CourseName'] ?? '',
        'delivery_method' => $course['Method'] ?? '',
        '_course_id' => $course['CourseID'],
        '_keywords' => $course['Keywords'] ?? '',
        '_audience' => $course['Audience'] ?? '',
        '_topic' => $course['Topics'] ?? '',
        '_slug' => $course['CourseNameSlug'] ?? '',
        '_learning_partner' => $course['PartnerName'] ?? '',
        '_platform' => $course['Platform'] ?? '',
        '_persistent' => $persistentEffective ? 'yes' : 'no',
        'author' => $course['PartnerName'] ?? '',
        'date_published' => formatFeedDate($course['Requested'] ?? ''),
        'date_modified' => formatFeedDate($course['Modified'] ?? ''),
        'tags' => '',
        'url' => $registrationUrl,
    ];

    if ($persistentEffective && !empty($course['hub_persist_message'])) {
        $item['_persist_message'] = $course['hub_persist_message'];
    }
    if ($persistentEffective && !empty($course['hub_persist_state'])) {
        $item['_persist_state'] = $course['hub_persist_state'];
    }

    // Development partners for this course
    $devPartnerStmt->execute([$course['CourseID']]);
    $devPartners = $devPartnerStmt->fetchAll();
    if (!empty($devPartners)) {
        $dpList = [];
        foreach ($devPartners as $dp) {
            $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $dp['name']), '-'));
            $dpList[] = [
                'id' => (int)$dp['id'],
                'status' => $dp['status'],
                'type' => $dp['type'],
                'name' => $dp['name'],
                'slug' => $slug,
                'description' => $dp['description'] ?? '',
                'url' => $dp['url'] ?? '',
            ];
        }
        $item['_development_partners'] = $dpList;
    }

    $feedItems[] = $item;
}

$courseFeed = [
    'version' => 'https://jsonfeed.org/version/1',
    'title' => 'BC Gov Corporate Learning Courses',
    'home_page_url' => 'https://learningcentre.gww.gov.bc.ca/learninghub/',
    'feed_url' => 'https://learn.bcpublicservice.gov.bc.ca/learning-hub/bcps-corporate-learning-courses.json',
    'items' => $feedItems,
];

$courseFile = PUBLISH_DIR . 'bcps-corporate-learning-courses.json';
if (file_put_contents($courseFile, json_encode($courseFeed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
    $errors[] = "Failed to write course feed to $courseFile";
} else {
    $counts['courses'] = count($feedItems);
    echo "Courses: " . count($feedItems) . " items written to $courseFile\n";
}

// ═══════════════════════════════════════════════════════════════════════
// 2. Partners Feed (admin contacts stripped)
// ═══════════════════════════════════════════════════════════════════════

$partners = $db->query("
    SELECT id, name, slug, description, link, employee_facing_contact, status
    FROM partners
    WHERE status = 'active'
    ORDER BY name
")->fetchAll();

$partnerFile = PUBLISH_DIR . 'bcps-corporate-learning-partners.json';
if (file_put_contents($partnerFile, json_encode($partners, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
    $errors[] = "Failed to write partners feed to $partnerFile";
} else {
    $counts['partners'] = count($partners);
    echo "Partners: " . count($partners) . " items written to $partnerFile\n";
}

// ═══════════════════════════════════════════════════════════════════════
// 3. Development Partners Feed
// ═══════════════════════════════════════════════════════════════════════

$devPartners = $db->query("
    SELECT id, status, type, name, description, url, contact_name, contact_email
    FROM development_partners
    ORDER BY name
")->fetchAll();

// Cast IDs to int for JSON consistency
foreach ($devPartners as &$dp) {
    $dp['id'] = (int)$dp['id'];
}
unset($dp);

$devPartnerFile = PUBLISH_DIR . 'bcps-development-partners.json';
if (file_put_contents($devPartnerFile, json_encode($devPartners, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
    $errors[] = "Failed to write dev partners feed to $devPartnerFile";
} else {
    $counts['development_partners'] = count($devPartners);
    echo "Development Partners: " . count($devPartners) . " items written to $devPartnerFile\n";
}

// ═══════════════════════════════════════════════════════════════════════
// Summary
// ═══════════════════════════════════════════════════════════════════════

if (!empty($errors)) {
    echo "\nErrors:\n";
    foreach ($errors as $e) {
        echo "  - $e\n";
    }
    exit(1);
}

echo "\nFeed publish complete. " . array_sum($counts) . " total items across " . count($counts) . " feeds.\n";
echo "Publish directory: " . PUBLISH_DIR . "\n";
