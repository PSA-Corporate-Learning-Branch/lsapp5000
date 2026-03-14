#!/usr/bin/env php
<?php

/**
 * Seed Database for Lighthouse Accessibility Testing
 *
 * Creates a fresh database with sample data for CI accessibility audits.
 * Used by GitHub Actions workflows.
 */

if (php_sapi_name() !== 'cli') {
    die('CLI only');
}

echo "Seeding database for Lighthouse accessibility testing...\n";
echo str_repeat('=', 60) . "\n\n";

// Set up paths
$projectRoot = dirname(__DIR__);
$storageDir = $projectRoot . '/storage';
$dbFile = $storageDir . '/course_management.db';
$schemaFile = $projectRoot . '/database/schema.sql';

// Create storage directory
if (!is_dir($storageDir)) {
    mkdir($storageDir, 0755, true);
    echo "Created storage directory\n";
}

// Create subdirectories
foreach (['sync', 'sync/logs', 'uploads', 'uploads/course-changes'] as $subdir) {
    $path = $storageDir . '/' . $subdir;
    if (!is_dir($path)) {
        mkdir($path, 0755, true);
    }
}
echo "Created storage subdirectories\n";

// Set APP_BASE_PATH to empty for CI (server runs at root, not /lsapp)
$configLocal = $projectRoot . '/config.local.php';
if (!file_exists($configLocal)) {
    file_put_contents($configLocal, "<?php\ndefine('APP_BASE_PATH', '');\n");
    echo "Created config.local.php with APP_BASE_PATH=''\n";
}

// Remove existing database
if (file_exists($dbFile)) {
    unlink($dbFile);
    echo "Removed existing database\n";
}

// Create database with schema
echo "Creating database from schema...\n";
$schema = file_get_contents($schemaFile);
$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Register custom SQLite functions required by audit triggers
$db->sqliteCreateFunction('audit_actor', fn () => 'cli', 0);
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
    foreach ($new as $key => $val) {
        if (!array_key_exists($key, $old)) {
            $diff[$key] = ['old' => null, 'new' => $val];
        }
    }
    return $diff ? json_encode($diff) : null;
}, 2);

$db->exec($schema);
echo "Database schema applied\n\n";

// =============================================================================
// Seed Test Data
// =============================================================================

echo "Seeding test data...\n";
$now = time();

// Create test user (for authentication)
$db->exec("INSERT INTO people (IDIR, Role, Name, Email, Status, Super)
    VALUES ('lighthouse-user', 'Admin', 'Lighthouse Test User', 'lighthouse@example.gov.bc.ca', 'Active', '1')");
echo "  Created lighthouse-user in people table\n";

// Create additional people for course assignments
$db->exec("INSERT INTO people (IDIR, Role, Name, Email, Status, Title, Pronouns, Super)
    VALUES ('jsmith', 'Instructor', 'Jane Smith', 'jane.smith@example.gov.bc.ca', 'Active', 'Senior Facilitator', 'she/her', '1')");
$db->exec("INSERT INTO people (IDIR, Role, Name, Email, Status, Title)
    VALUES ('mjohnson', 'Developer', 'Mike Johnson', 'mike.johnson@example.gov.bc.ca', 'Active', 'Learning Designer')");
echo "  Created sample people records\n";

// Create venues
$db->exec("INSERT INTO venues (VenueID, VenueName, ContactName, BusinessPhone, Address, City, StateProvince, ZIPPostal, email, Active, Region)
    VALUES (1, 'Victoria Conference Centre', 'John Doe', '250-555-0100', '720 Douglas St', 'Victoria', 'BC', 'V8W 3M7', 'bookings@vcc.example.com', 'Yes', 'Vancouver Island')");
$db->exec("INSERT INTO venues (VenueID, VenueName, ContactName, BusinessPhone, Address, City, StateProvince, ZIPPostal, email, Active, Region)
    VALUES (2, 'Vancouver Learning Hub', 'Sarah Lee', '604-555-0200', '999 Canada Pl', 'Vancouver', 'BC', 'V6C 3T4', 'venue@vlh.example.com', 'Yes', 'Lower Mainland')");
echo "  Created sample venues\n";

// Create partners
$db->exec("INSERT INTO partners (id, name, slug, description, link)
    VALUES (1, 'BC Public Service Agency', 'bcpsa', 'The BC Public Service Agency provides corporate human resources services.', 'https://www2.gov.bc.ca/gov/content/careers-myhr/about-the-bc-public-service/bc-public-service-agency')");
$db->exec("INSERT INTO partners (id, name, slug, description, link)
    VALUES (2, 'Office of the Human Rights Commissioner', 'ohrc', 'Independent human rights body for British Columbia.', 'https://bchumanrights.ca')");
echo "  Created sample partners\n";

// Create platforms
$db->exec("INSERT INTO platforms (id, name, description, link)
    VALUES ('moodle', 'Moodle LMS', 'Open-source learning management system', 'https://moodle.example.gov.bc.ca')");
$db->exec("INSERT INTO platforms (id, name, description, link)
    VALUES ('elm', 'Enterprise Learning Management', 'Corporate learning platform', 'https://learning.gov.bc.ca')");
echo "  Created sample platforms\n";

// Create courses
$db->exec("INSERT INTO courses (CourseID, Status, CourseName, CourseShort, CourseDescription, CourseAbstract, Featured, topic_id, audience_id, delivery_method_id, LearningHubPartner, MinEnroll, MaxEnroll)
    VALUES ('COURSE001', 'Active', 'Introduction to Public Service', 'Intro PS', 'A comprehensive introduction to working in the BC Public Service, covering ethics, values, and workplace expectations.', 'Learn the fundamentals of public service work.', 'Yes', 1, 1, 3, 1, 10, 30)");
$db->exec("INSERT INTO courses (CourseID, Status, CourseName, CourseShort, CourseDescription, Featured, topic_id, audience_id, delivery_method_id, MinEnroll, MaxEnroll)
    VALUES ('COURSE002', 'Active', 'Leadership Essentials', 'Lead Essentials', 'Core leadership skills for new and aspiring people leaders in the public service.', 'No', 13, 4, 3, 8, 25)");
$db->exec("INSERT INTO courses (CourseID, Status, CourseName, CourseShort, CourseDescription, Featured, topic_id, audience_id, delivery_method_id, MinEnroll, MaxEnroll)
    VALUES ('COURSE003', 'Active', 'Indigenous Cultural Safety', 'ICS', 'Building cultural safety and humility in the workplace through understanding of Indigenous history and perspectives.', 'Yes', 10, 1, 1, 12, 35)");
echo "  Created sample courses\n";

// Create classes (upcoming)
$futureDate1 = date('Y-m-d', strtotime('+14 days'));
$futureDate2 = date('Y-m-d', strtotime('+21 days'));
$futureDate3 = date('Y-m-d', strtotime('+30 days'));
$pastDate = date('Y-m-d', strtotime('-7 days'));

$db->exec("INSERT INTO classes (ClassID, Status, CourseID, CourseName, StartDate, EndDate, VenueID, VenueName, VenueCity, MinEnroll, MaxEnroll, Enrolled, Facilitating)
    VALUES ('CLASS001', 'Active', 'COURSE001', 'Introduction to Public Service', '$futureDate1', '$futureDate1', 1, 'Victoria Conference Centre', 'Victoria', 10, 30, 15, 'jsmith')");
$db->exec("INSERT INTO classes (ClassID, Status, CourseID, CourseName, StartDate, EndDate, VenueID, VenueName, VenueCity, MinEnroll, MaxEnroll, Enrolled, Facilitating)
    VALUES ('CLASS002', 'Active', 'COURSE002', 'Leadership Essentials', '$futureDate2', '$futureDate2', 2, 'Vancouver Learning Hub', 'Vancouver', 8, 25, 20, 'jsmith')");
$db->exec("INSERT INTO classes (ClassID, Status, CourseID, CourseName, StartDate, EndDate, VenueID, VenueName, VenueCity, MinEnroll, MaxEnroll, Enrolled)
    VALUES ('CLASS003', 'Active', 'COURSE003', 'Indigenous Cultural Safety', '$futureDate3', '$futureDate3', 1, 'Victoria Conference Centre', 'Victoria', 12, 35, 28)");
$db->exec("INSERT INTO classes (ClassID, Status, CourseID, CourseName, StartDate, EndDate, VenueID, VenueName, VenueCity, MinEnroll, MaxEnroll, Enrolled)
    VALUES ('CLASS004', 'Completed', 'COURSE001', 'Introduction to Public Service', '$pastDate', '$pastDate', 2, 'Vancouver Learning Hub', 'Vancouver', 10, 30, 25)");
echo "  Created sample classes\n";

// Create course-people associations
$db->exec("INSERT INTO courses_people (CourseID, Role, IDIR, Date)
    VALUES ('COURSE001', 'Instructor', 'jsmith', '2024-01-15')");
$db->exec("INSERT INTO courses_people (CourseID, Role, IDIR, Date)
    VALUES ('COURSE001', 'Developer', 'mjohnson', '2024-01-10')");
$db->exec("INSERT INTO courses_people (CourseID, Role, IDIR, Date)
    VALUES ('COURSE002', 'Instructor', 'jsmith', '2024-02-01')");
echo "  Created course-people associations\n";

// Create a change request (static ID for audit scripts)
$changeId = 'CHG-TEST-001';
$db->exec("INSERT INTO courses_changes (changeid, courseid, category, description, scope, progress, created_by, date_created)
    VALUES ('$changeId', 'COURSE001', 'Content Update', 'Update module 3 slides to reflect new policy changes from April 2024.', 'Minor', 'In Progress', 'lighthouse-user', $now)");

// Add a comment to the change request
$db->exec("INSERT INTO courses_changes_comments (changeid, comment, created_by, created_at)
    VALUES ('$changeId', 'Initial review completed. Waiting for SME feedback.', 'jsmith', $now)");

// Add timeline entry
$db->exec("INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by, changed_at)
    VALUES ('$changeId', 'progress', 'Not Started', 'In Progress', 'lighthouse-user', $now)");
echo "  Created sample change request with comments\n";

// Create development partners
$db->exec("INSERT INTO development_partners (id, status, type, name, description, url, contact_name, contact_email)
    VALUES (1, 'active', 'development', 'Test Development Partner', 'A sample development partner for accessibility testing.', 'https://example.gov.bc.ca', 'Pat Taylor', 'pat.taylor@example.gov.bc.ca')");
$db->exec("INSERT INTO courses_development_partners (course_id, development_partner_id)
    VALUES ('COURSE001', 1)");
echo "  Created sample development partner\n";

// Create functions for the functional map
$db->exec("INSERT INTO functions (id, category, name, description)
    VALUES (1, 'Facilitation', 'Course Delivery', 'Deliver in-person and virtual training sessions')");
$db->exec("INSERT INTO functions_people (function_id, person_id)
    VALUES (1, 'jsmith')");
echo "  Created sample function\n";

// Add a team member (people.Role must match teams.id)
$db->exec("INSERT INTO people (IDIR, Role, Name, Email, Status, Title, Director)
    VALUES ('teamlead', 'Operations', 'Team Lead User', 'teamlead@example.gov.bc.ca', 'Active', 'Operations Lead', '1')");
echo "  Created team member for teams page\n";

// Create a requested course
$db->exec("INSERT INTO courses (CourseID, Status, CourseName, CourseShort, CourseDescription, Featured, RequestedBy)
    VALUES ('COURSE-REQ1', 'Requested', 'Requested Test Course', 'Req Test', 'A course request for accessibility testing.', 'No', 'lighthouse-user')");
echo "  Created sample requested course\n";

// Rebuild FTS index
echo "\nRebuilding full-text search index...\n";
$db->exec("INSERT INTO courses_fts(courses_fts) VALUES('rebuild')");
echo "  FTS index rebuilt\n";

echo "\n" . str_repeat('=', 60) . "\n";
echo "Lighthouse database seeding complete!\n";
echo "Database: $dbFile\n";
echo "\nTest data includes:\n";
echo "  - 4 people (including lighthouse-user for auth, team member)\n";
echo "  - 2 venues\n";
echo "  - 2 partners + 1 development partner\n";
echo "  - 2 platforms\n";
echo "  - 4 courses (3 active + 1 requested)\n";
echo "  - 4 classes (3 upcoming, 1 past)\n";
echo "  - 1 change request with comments\n";
echo "  - 1 function with person assignment\n";
