#!/usr/bin/env php
<?php

/**
 * Seed Database for Lighthouse/Axe/Screenshot Testing
 *
 * Creates a fresh database with realistic fake data for CI accessibility
 * audits and screenshot captures. No PII — all names and details are fictional.
 *
 * Used by GitHub Actions workflows and local screenshot generation.
 */

if (php_sapi_name() !== 'cli') {
    die('CLI only');
}

echo "Seeding database for testing...\n";
echo str_repeat('=', 60) . "\n\n";

// Set up paths — use a separate test database so the real one is never touched
$projectRoot = dirname(__DIR__);
$storageDir = $projectRoot . '/storage';
$dbFile = $storageDir . '/test_course_management.db';
$schemaFile = $projectRoot . '/database/schema.sql';

// Create storage directory
if (!is_dir($storageDir)) {
    mkdir($storageDir, 0755, true);
    echo "Created storage directory\n";
}

// Create subdirectories
foreach (['sync', 'sync/logs', 'uploads', 'uploads/course-changes', 'cache/github'] as $subdir) {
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

// Remove existing test database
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
// Seed Realistic Fake Data
// =============================================================================

echo "Seeding test data...\n";
$now = time();

// Helper: generate a course ID in the ELM format
function elmId(): string
{
    return date('YmdHis') . rand(100, 999);
}

$db->beginTransaction();

// -------------------------------------------------------------------------
// People — 30 fictional staff across all teams
// -------------------------------------------------------------------------
$people = [
    // Operations & Technology
    ['jmoreau',  'Operations',     'Jordan Moreau',      'jordan.moreau@example.gov.bc.ca',      'Full Stack Developer',                   null,             'Active', 2, 'she/her'],
    ['tkessler', 'Operations',     'Taylor Kessler',     'taylor.kessler@example.gov.bc.ca',     'Systems Administrator',                  null,             'Active', 1, 'they/them'],
    ['rpatel',   'Operations',     'Ravi Patel',         'ravi.patel@example.gov.bc.ca',         'Web Developer',                          null,             'Active', 0, 'he/him'],
    ['nwong',    'Operations',     'Nina Wong',          'nina.wong@example.gov.bc.ca',          'Director, Ops & Technology',              'Director',       'Active', 1, 'she/her'],

    // Corp Learning All Employees
    ['clampard', 'Employees',      'Colette Lampard',    'colette.lampard@example.gov.bc.ca',    'Director, Corporate Learning',           'Executive Director', 'Active', 2, 'she/her'],
    ['mredmond', 'Employees',      'Marcus Redmond',     'marcus.redmond@example.gov.bc.ca',     'Corporate Learning Specialist',          null,             'Active', 0, 'he/him'],
    ['agraham',  'Employees',      'Anika Graham',       'anika.graham@example.gov.bc.ca',       'Corporate Learning Specialist',          null,             'Active', 0, 'she/her'],
    ['snavarro', 'Employees',      'Sofia Navarro',      'sofia.navarro@example.gov.bc.ca',      'Program Coordinator',                    null,             'Active', 0, 'she/her'],
    ['bfischer', 'Employees',      'Ben Fischer',        'ben.fischer@example.gov.bc.ca',        'Director, All Employees',                'Director',       'Active', 1, 'he/him'],

    // People Leaders
    ['lchandra', 'Leaders',        'Lakshmi Chandra',    'lakshmi.chandra@example.gov.bc.ca',    'Director, People Leaders',               'Director',       'Active', 1, 'she/her'],
    ['dtheriault','Leaders',       'Danielle Theriault', 'danielle.theriault@example.gov.bc.ca', 'Senior Learning Designer',               null,             'Active', 0, 'she/her'],
    ['obenoit',  'Leaders',        'Olivier Benoit',     'olivier.benoit@example.gov.bc.ca',     'Learning Consultant',                    null,             'Active', 0, 'he/him'],

    // Coaching
    ['kfairley', 'Coaching',       'Karen Fairley',      'karen.fairley@example.gov.bc.ca',      'Executive Coach',                        null,             'Active', 0, 'she/her'],
    ['jmcintyre','Coaching',       'James McIntyre',     'james.mcintyre@example.gov.bc.ca',     'Leadership Coach',                       null,             'Active', 0, 'he/him'],

    // Leadership Development
    ['pnguyen',  'LeadershipDev',  'Priya Nguyen',       'priya.nguyen@example.gov.bc.ca',       'Leadership Development Advisor',         null,             'Active', 0, 'she/her'],
    ['aturner',  'LeadershipDev',  'Alex Turner',        'alex.turner@example.gov.bc.ca',        'Program Manager',                        null,             'Active', 0, 'they/them'],

    // Governance
    ['hmarshall','Governance',     'Hannah Marshall',    'hannah.marshall@example.gov.bc.ca',    'Director, Governance & Evaluation',      'Director',       'Active', 1, 'she/her'],
    ['cdelgado', 'Governance',     'Carlos Delgado',     'carlos.delgado@example.gov.bc.ca',     'Evaluation Analyst',                     null,             'Active', 0, 'he/him'],
    ['ewinters', 'Governance',     'Emma Winters',       'emma.winters@example.gov.bc.ca',       'Planning Officer',                       null,             'Active', 0, 'she/her'],

    // Inactive
    ['roldham',  'Operations',     'Rachel Oldham',      'rachel.oldham@example.gov.bc.ca',      'Former Web Developer',                   null,             'Inactive', 0, null],
    ['tforbes',  'Employees',      'Trent Forbes',       'trent.forbes@example.gov.bc.ca',       'Former Coordinator',                     null,             'Inactive', 0, null],

    // External / contractors
    ['jcarter',  'External',       'Jesse Carter',       'jesse.carter@example.com',             'LMS Consultant',                         null,             'Active', 0, null],

    // Facilitators (various teams)
    ['mhoskins', 'Leaders',        'Morgan Hoskins',     'morgan.hoskins@example.gov.bc.ca',     'Senior Facilitator',                     null,             'Active', 0, 'she/her'],
    ['abrown',   'Employees',      'Avery Brown',        'avery.brown@example.gov.bc.ca',        'Facilitator',                            null,             'Active', 0, 'they/them'],
    ['lcooper',  'Leaders',        'Liam Cooper',        'liam.cooper@example.gov.bc.ca',        'Facilitator',                            null,             'Active', 0, 'he/him'],

    // Lighthouse test user (for auth)
    ['lighthouse-user', 'Operations', 'Lighthouse Test User', 'lighthouse@example.gov.bc.ca',    'Test Account',                           null,             'Active', 2, null],
];

$insertPerson = $db->prepare("
    INSERT INTO people (IDIR, Role, Name, Email, Title, Director, Status, role_level, Pronouns)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
");
foreach ($people as $p) {
    $insertPerson->execute($p);
}
// people.id is INTEGER UNIQUE (not auto-increment); backfill from rowid
// so the FK lookups below resolve. Phase 4 of issue #78 made person_id /
// created_by_id NOT NULL across the schema.
$db->exec("UPDATE people SET id = rowid WHERE id IS NULL");
echo "  Created " . count($people) . " people\n";

// -------------------------------------------------------------------------
// Venues
// -------------------------------------------------------------------------
$venues = [
    [1, 'Victoria Conference Centre',   'Maria Chen',     '250-555-0100', '720 Douglas St',   'Victoria',  'BC', 'V8W 3M7', 'bookings@vcc.example.com',   1, 'Vancouver Island'],
    [2, 'Vancouver Learning Centre',    'David Park',     '604-555-0200', '999 Canada Pl',    'Vancouver', 'BC', 'V6C 3T4', 'venue@vlc.example.com',      1, 'Lower Mainland'],
    [3, 'Kamloops Training Room',       'Sarah Mitchell', '250-555-0300', '300 Columbia St',  'Kamloops',  'BC', 'V2C 6L1', 'training@kt.example.com',    1, 'Interior'],
    [4, 'Nanaimo Provincial Building',  'Tom Larose',     '250-555-0400', '6475 Metral Dr',   'Nanaimo',   'BC', 'V9T 2L9', 'rooms@npb.example.com',      1, 'Vancouver Island'],
];
$insertVenue = $db->prepare("INSERT INTO venues (venue_id, venue_name, contact_name, business_phone, address, city, state_province, zip_postal, email, active, region) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
foreach ($venues as $v) {
    $insertVenue->execute($v);
}
echo "  Created " . count($venues) . " venues\n";

// -------------------------------------------------------------------------
// Partners
// -------------------------------------------------------------------------
$partners = [
    [1, 'PSA Corporate Learning Branch', 'psa-corporate-learning-branch', 'Corporate learning and development services for the BC Public Service.'],
    [2, 'House of Indigenous Learning',  'hoil',      'Indigenous-led learning programs for cultural safety and reconciliation.'],
    [3, 'Digital Government',            'dg',        'Digital skills and tools training for government employees.'],
    [4, 'Gender Equity Office',          'geo',       'Gender equity, diversity, and inclusion programs.'],
    [5, 'Lean BC',                       'lean-bc',   'Lean management and continuous improvement training.'],
    [6, 'Labour Relations',              'lr',        'Labour relations and collective agreement training.'],
    [7, 'Workplace Health and Safety',   'whs',       'Occupational health and safety training programs.'],
    [8, 'Service BC',                    'sbc',       'Customer service and front-line skills development.'],
];
$insertPartner = $db->prepare("INSERT INTO partners (id, name, slug, description) VALUES (?,?,?,?)");
foreach ($partners as $p) {
    $insertPartner->execute($p);
}
echo "  Created " . count($partners) . " partners\n";

// -------------------------------------------------------------------------
// Development Partners
// -------------------------------------------------------------------------
$db->exec("INSERT INTO development_partners (id, status, type, name, description, url, contact_name, contact_email)
    VALUES (1, 'active', 'development', 'Toastmasters International', 'Public speaking and leadership development.', 'https://www.toastmasters.org', 'Regional Rep', 'region@toastmasters.example.com')");
$db->exec("INSERT INTO development_partners (id, status, type, name, description, url, contact_name, contact_email)
    VALUES (2, 'active', 'development', 'SDPR - Equity and Belonging', 'Social development and poverty reduction equity programs.', 'https://www2.gov.bc.ca/gov/content/governments/organizational-structure/ministries-organizations/ministries/social-development-poverty-reduction', 'Program Lead', 'equity@sdpr.example.gov.bc.ca')");
echo "  Created 2 development partners\n";

// -------------------------------------------------------------------------
// Courses — 20 realistic courses
// -------------------------------------------------------------------------
$courses = [
    // topic_id: 1=Being a PS Employee, 2=Communication, 3=EDI, 4=Ethics, 5=Finance, 6=Health/Safety,
    //           8=HR Mgmt, 9=IT/Digital, 10=Indigenous, 11=Info Mgmt, 12=Innovation, 13=Leadership,
    //           14=Policy, 15=Procurement, 16=Project Mgmt, 17=Respectful Workplaces
    // audience_id: 1=All Employees, 2=Executive, 4=People Leaders, 6=Senior Leaders
    // delivery_method_id: 1=Blended, 3=Classroom, 4=Curated Pathway, 5=Webinar, 6=eLearning
    // Featured is uniformly 0 — legacy code had been flipping it on every edit so the historic
    // distribution was meaningless; column is kept for a possible future "promote this course" UI.
    ['FCON',          'Active',    'Fierce Conversations',                                             'FCON',           2,  4, 3, 'PSA Learning System',  1, 'A culture of higher performing teams of trusted feedback.', 10, 25, 0],
    ['ISW',           'Active',    'Instructional Skills Workshop',                                    'ISW',            2,  1, 3, 'PSA Learning System',  1, 'Intensive facilitation skills development program.',         8,  16, 0],
    ['DEI-FOUND',     'Active',    'Diversity and Inclusion: Foundations for Executive and Senior Leaders', 'DEI Foundations', 3, 6, 5, 'PSA Learning System', 1, 'Building inclusive leadership at the executive level.',     12, 35, 0],
    ['DEI-ESS',       'Active',    'Diversity and Inclusion Essentials',                               'DEI Essentials', 3,  1, 6, 'PSA Learning System',  1, 'Foundation course on diversity and inclusion for all staff.', 0, 0, 0],
    ['AR-PATHWAY',    'Active',    'Anti-Racism in BCPS Pathway',                                     'ARPathway',      3, 1, 4, 'PSA Learning Curator', 1, 'Self-paced anti-racism learning pathway.', 0, 0, 0],
    ['LEAN-TEAM',     'Active',    'Lean Daily Management - My Team',                                 'Lean Team',      12, 4, 3, 'PSA Learning System',  5, 'Applying lean principles at the team level.',               10, 20, 0],
    ['LEAN-ORG',      'Active',    'Lean Daily Management - My Organization',                         'Lean Org',       12, 6, 1, 'PSA Learning System',  5, 'Strategic lean management for senior leaders.',              8, 15, 0],
    ['HOIL-COHORT',   'Active',    'House of Indigenous Learning - Cohort Information Sessions',       'HoIL Cohort',    10,  1, 5, 'PSA Learning System',  2, 'Orientation sessions for Indigenous learning cohorts.',     15, 40, 0],
    ['PM-200',        'Active',    'PM 200: Applied Project Management',                              'PM 200',         16,  1, 3, 'PSA Learning System',  1, 'Applied project management skills for practitioners.',       12, 24, 0],
    ['EI-HEALTH',     'Active',    'Health and Well-Being: Emotional Intelligence',                   'EI Health',      6,  1, 5, 'PSA Learning System',  7, 'Building emotional intelligence for workplace wellness.',   15, 30, 0],
    ['RETIRE-TRANS',  'Active',    'Successful Transition to Retirement',                             'Retire',         6,  1, 3, 'PSA Learning System',  1, 'Planning for a successful transition to retirement.',       10, 25, 0],
    ['PECSF-101',     'Active',    'PECSF 101 - Did You Know? Canvasser Training',                   'PECSF 101',      1,  1, 5, 'PSA Learning System',  1, 'Volunteer canvasser training for PECSF campaigns.',         10, 50, 0],
    ['IM-117',        'Active',    'IM 117 Information Management',                                   'IM 117',         11,  1, 6, 'PSA Learning System',  1, 'Managing government information, privacy, access.',          0,  0, 0],
    ['COACH-INTRO',   'Active',    'Introduction to Coaching in the Public Service',                  'Coaching Intro', 13,  4, 1, 'PSA Learning System',  1, 'Foundational coaching skills for people leaders.',          10, 20, 0],
    ['DIGITAL-101',   'Active',    'Digital Foundations for Government',                              'Digital 101',    9,  1, 6, 'PSA Learning System',  3, 'Core digital literacy for public service employees.',        0,  0, 0],
    ['RESPECTFUL-WP', 'Active',    'Building Respectful Workplaces',                                  'Respectful WP',  17,  1, 5, 'PSA Learning System',  1, 'Creating and maintaining respectful workplace environments.', 15, 35, 0],
    ['ETHICS-101',    'Active',    'Ethics and Standards of Conduct',                                 'Ethics 101',     4,  1, 6, 'PSA Learning System',  1, 'Understanding the Standards of Conduct for the BCPS.',       0,  0, 0],
    ['WELCOME-BCPS',  'Active',    'Welcome to the BC Public Service Webinar',                        'Welcome BCPS',   1,  1, 5, 'PSA Learning System',  1, 'Orientation for new BC Public Service employees.',          20, 100, 0],
    ['OA-TEST',       'Active',    'Open Access Test Course',                                         'Test OA',        1,  1, 6, 'PSA Learning System',  1, 'Open access course for testing.', 5, 30, 0],
    ['REQ-COURSE',    'Requested', 'Procurement Best Practices',                                     'Proc Best',      15,  1, 3, 'PSA Learning System',  1, 'Best practices in procurement and contracting.', 10, 25, 0],
];

$insertCourse = $db->prepare("
    INSERT INTO courses (course_id, status, course_name, course_short, topic_id, audience_id, delivery_method_id, platform, learninghub_partner_id, course_description, min_enroll, max_enroll, featured)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
");
foreach ($courses as $c) {
    $insertCourse->execute($c);
}
// Mark OA-TEST for open access
$db->exec("UPDATE courses SET open_access_optin = 1 WHERE course_id = 'OA-TEST'");
$db->exec("UPDATE courses SET requested_by_person_id = (SELECT id FROM people WHERE IDIR = 'lighthouse-user' COLLATE NOCASE) WHERE course_id = 'REQ-COURSE'");
echo "  Created " . count($courses) . " courses\n";

// Open Access code
$db->exec("INSERT INTO app_settings (key, value) VALUES ('open_access_code', 'testcode')");
$db->exec("INSERT INTO app_settings (key, value) VALUES ('open_access_code_created', '2025-01-01 00:00:00')");
$db->exec("INSERT INTO app_settings (key, value) VALUES ('open_access_code_created_by', 'lighthouse-user')");
$db->exec("INSERT INTO app_settings (key, value) VALUES ('open_access_code_history', '[]')");

// -------------------------------------------------------------------------
// Course team assignments
// -------------------------------------------------------------------------
$teamAssignments = [
    ['FCON',         'Course Steward',       'mredmond',  '2024-11-07'],
    ['FCON',         'Course Steward',       'jmoreau',   '2024-04-09'], // previous
    ['FCON',         'Developer',            'bfischer',  '2024-04-09'],
    ['ISW',          'Course Steward',       'agraham',   '2024-06-15'],
    ['ISW',          'Developer',            'rpatel',    '2024-06-15'],
    ['DEI-FOUND',    'Course Steward',       'bfischer',  '2024-04-09'],
    ['DEI-FOUND',    'Developer',            'jmoreau',   '2024-04-09'],
    ['DEI-ESS',      'Course Steward',       'bfischer',  '2024-04-09'],
    ['HOIL-COHORT',  'Course Steward',       'snavarro',  '2024-08-01'],
    ['HOIL-COHORT',  'Developer',            'rpatel',    '2024-08-01'],
    ['LEAN-TEAM',    'Course Steward',       'ewinters',  '2024-05-01'],
    ['LEAN-ORG',     'Course Steward',       'ewinters',  '2024-05-01'],
    ['PM-200',       'Course Steward',       'bfischer',  '2024-04-09'],
    ['EI-HEALTH',    'Course Steward',       'snavarro',  '2024-07-01'],
    ['WELCOME-BCPS', 'Course Steward',       'agraham',   '2024-11-01'],
    ['WELCOME-BCPS', 'Developer',            'jmoreau',   '2024-11-01'],
    ['RESPECTFUL-WP','Course Steward',       'mredmond',  '2024-09-01'],
    ['RESPECTFUL-WP','Developer',            'rpatel',    '2024-09-01'],
    ['COACH-INTRO',  'Course Steward',       'kfairley',  '2024-10-01'],
    ['DIGITAL-101',  'Course Steward',       'tkessler',  '2024-03-01'],
    ['DIGITAL-101',  'Developer',            'jmoreau',   '2024-03-01'],
];
$insertTeam = $db->prepare("INSERT INTO courses_people (course_id, role, person_id, date) SELECT ?, ?, id, ? FROM people WHERE IDIR = ? COLLATE NOCASE");
foreach ($teamAssignments as $t) {
    $insertTeam->execute([$t[0], $t[1], $t[3], $t[2]]);
}
echo "  Created " . count($teamAssignments) . " course team assignments\n";

// Link dev partners
$db->exec("INSERT INTO courses_development_partners (course_id, development_partner_id) VALUES ('FCON', 1)");

// Course links for FCON so the sidebar Links section renders with its
// edit/delete controls (exercises the icon-button focus styles and gives the
// audit a populated links list instead of the empty state).
$db->exec("
    INSERT INTO courses_links (course_id, url, link_type_id, description, created_by_id, sort_order)
    SELECT 'FCON', 'https://learning.gov.bc.ca/register/fcon', 1, 'Self-register in ELM', p.id, 0 FROM people p WHERE p.IDIR = 'mhoskins' COLLATE NOCASE
");
$db->exec("
    INSERT INTO courses_links (course_id, url, link_type_id, description, created_by_id, sort_order)
    SELECT 'FCON', 'https://learning.gov.bc.ca/evals/fcon', 3, 'Post-course evaluation', p.id, 10 FROM people p WHERE p.IDIR = 'mhoskins' COLLATE NOCASE
");
$db->exec("
    INSERT INTO courses_links (course_id, url, link_type_id, description, created_by_id, sort_order)
    SELECT 'FCON', '\\\\prod\\Learning\\FCON', 4, 'Production source folder', p.id, 20 FROM people p WHERE p.IDIR = 'mhoskins' COLLATE NOCASE
");
echo "  Created 3 course links for FCON\n";

// -------------------------------------------------------------------------
// Classes — mix of upcoming, past, completed
// -------------------------------------------------------------------------
$futureDate1 = date('Y-m-d', strtotime('+14 days'));
$futureDate2 = date('Y-m-d', strtotime('+21 days'));
$futureDate3 = date('Y-m-d', strtotime('+30 days'));
$futureDate4 = date('Y-m-d', strtotime('+45 days'));
$pastDate1 = date('Y-m-d', strtotime('-7 days'));
$pastDate2 = date('Y-m-d', strtotime('-30 days'));
$pastDate3 = date('Y-m-d', strtotime('-90 days'));

$classes = [
    ['CLS-001', 'Active',    'FCON',        'Fierce Conversations',                     $futureDate1, $futureDate1, 1, 'Victoria Conference Centre',  'Victoria',  10, 25, 18, 'mhoskins'],
    ['CLS-002', 'Active',    'ISW',         'Instructional Skills Workshop',             $futureDate2, date('Y-m-d', strtotime('+25 days')), 2, 'Vancouver Learning Centre', 'Vancouver', 8, 16, 12, 'mhoskins abrown'],
    ['CLS-003', 'Active',    'DEI-FOUND',   'Diversity and Inclusion: Foundations',      $futureDate3, $futureDate3, null, null, null, 12, 35, 28, 'lcooper'],
    ['CLS-004', 'Active',    'WELCOME-BCPS','Welcome to the BC Public Service Webinar', $futureDate4, $futureDate4, null, null, null, 20, 100, 45, 'abrown'],
    ['CLS-005', 'Closed',    'FCON',        'Fierce Conversations',                     $pastDate1,   $pastDate1,   2, 'Vancouver Learning Centre',   'Vancouver', 10, 25, 22, 'mhoskins'],
    ['CLS-006', 'Closed',    'PM-200',      'PM 200: Applied Project Management',       $pastDate2,   $pastDate2,   1, 'Victoria Conference Centre',  'Victoria',  12, 24, 20, 'lcooper'],
    ['CLS-007', 'Closed',    'LEAN-TEAM',   'Lean Daily Management - My Team',          $pastDate3,   $pastDate3,   3, 'Kamloops Training Room',      'Kamloops',  10, 20, 18, 'abrown'],
    ['CLS-008', 'Active',    'EI-HEALTH',   'Health and Well-Being: Emotional Intelligence', $futureDate2, $futureDate2, null, null, null, 15, 30, 8, ''],
    ['CLS-009', 'Active',    'RESPECTFUL-WP','Building Respectful Workplaces',          $futureDate3, $futureDate3, null, null, null, 15, 35, 22, 'mhoskins'],
    ['CLS-010', 'Closed',    'DEI-ESS',     'Diversity and Inclusion Essentials',       $pastDate2,   $pastDate2,   null, null, null, 0, 0, 150, ''],
];
$insertClass = $db->prepare("INSERT INTO classes (class_id, status, course_id, course_name, start_date, end_date, venue_id, venue_name, venue_city, min_enroll, max_enroll, enrolled) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
require_once __DIR__ . '/../includes/class_service.php';
foreach ($classes as $c) {
    $facilitator = array_pop($c);
    $insertClass->execute($c);
    if ($facilitator) {
        setClassFacilitators($db, $c[0], $facilitator);
    }
}
echo "  Created " . count($classes) . " classes\n";

// -------------------------------------------------------------------------
// Change request categories and sample requests
// -------------------------------------------------------------------------
$db->exec("INSERT INTO courses_changes_categories (category, summary, guidance, active, sort_order) VALUES
    ('Content Update', 'Updates to existing course content, slides, or materials.', 'Use this category when course content needs to be revised, corrected, or refreshed. Include details about which modules or sections need changes.', 1, 1),
    ('Close Course', 'Deactivate a course that is no longer offered.', 'Use this when a course should be retired. All future classes will be cancelled.', 1, 2),
    ('Name Change', 'Update the course title or short name.', 'Provide the current name and the new name. Name changes affect the LearningHUB and ELM.', 1, 3),
    ('Open Course', 'Reactivate a previously closed course.', 'Use this to bring a course back into active status.', 1, 4),
    ('Course Info Change', 'Update course metadata (description, audience, prerequisites).', 'Specify which fields need updating and provide the new values.', 1, 5),
    ('Course Delivery Method Update', 'Change how a course is delivered.', 'Provide the current and proposed delivery methods and the rationale for the change.', 1, 6)");

// Sample change requests
$db->exec("INSERT INTO courses_changes (changeid, courseid, category, description, scope, progress, created_by_id, date_created)
    VALUES ('CHG-TEST-001', 'FCON', 'Content Update', 'Update module 3 slides to reflect new policy changes from April 2025. The current content references outdated guidelines.', 'Minor', 'In Progress', (SELECT id FROM people WHERE idir = 'mredmond'), $now)");
$db->exec("INSERT INTO courses_changes (changeid, courseid, category, description, scope, progress, created_by_id, date_created)
    VALUES ('CHG-TEST-002', 'DEI-FOUND', 'Content Update', 'Add new case studies reflecting recent legislative changes to the Human Rights Code.', 'Moderate', 'Not Started', (SELECT id FROM people WHERE idir = 'bfischer'), $now)");
$db->exec("INSERT INTO courses_changes (changeid, courseid, category, description, scope, progress, created_by_id, date_created, assign_to_id)
    VALUES ('CHG-TEST-003', 'LEAN-TEAM', 'Name Change', 'Rename from Lean Daily Management to Lean Leadership Fundamentals to better reflect the broadened scope.', 'Minor', 'In Review', (SELECT id FROM people WHERE idir = 'ewinters'), " . ($now - 86400 * 7) . ", (SELECT id FROM people WHERE idir = 'hmarshall'))");

// Comments and timeline
$db->exec("INSERT INTO courses_changes_comments (changeid, comment, created_by_id, created_at) VALUES ('CHG-TEST-001', 'Initial review completed. Waiting for SME feedback on the updated guidelines.', (SELECT id FROM people WHERE idir = 'agraham'), $now)");
$db->exec("INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by_id, changed_at) VALUES ('CHG-TEST-001', 'progress', 'Not Started', 'In Progress', (SELECT id FROM people WHERE idir = 'mredmond'), $now)");
echo "  Created change request categories and 3 sample requests\n";

// -------------------------------------------------------------------------
// Functions
// -------------------------------------------------------------------------
$functions = [
    [1,  'Learning Development and Delivery', 'Curriculum Management',           'Designing and maintaining learning curricula'],
    [2,  'Learning Development and Delivery', 'Learning Development',            'Creating course content and materials'],
    [3,  'Learning Development and Delivery', 'Course Facilitation',             'Delivering in-person and virtual training sessions'],
    [4,  'Learning Development and Delivery', 'Strategy Development',            'Developing learning strategy and implementation plans'],
    [5,  'Technology Support',                'Learning Technology Plan',         'Planning and evaluating learning technology platforms'],
    [6,  'Technology Support',                'System Setup, Maintenance, and Governance', 'Maintaining and governing learning systems'],
    [7,  'Technology Support',                'Development and Authoring',        'Building and maintaining web applications'],
    [8,  'Strategy and Planning',             'Planning and Priorities',          'Strategic planning and priority alignment'],
    [9,  'Strategy and Planning',             'Governance',                       'Policy oversight and governance frameworks'],
    [10, 'Strategy and Planning',             'Consultation Services',            'Internal consulting and advisory services'],
    [11, 'Learner Journey Management',        'Scheduling',                       'Coordinating class schedules and logistics'],
    [12, 'Learner Journey Management',        'Learner Support',                  'Supporting learners through their development journey'],
    [13, 'Learning Centre Operations',        'Project Management',              'Managing learning projects and initiatives'],
    [14, 'Learning Centre Operations',        'Vendor Management',               'Managing external vendor relationships'],
    [15, 'Coaching Services Operations',      'Coaching',                         'Providing coaching services to leaders'],
    [16, 'Corporate Learning Evaluation',     'Analytics and Reporting',          'Learning analytics and outcome reporting'],
];
$insertFn = $db->prepare("INSERT INTO functions (id, category, name, description) VALUES (?,?,?,?)");
foreach ($functions as $f) {
    $insertFn->execute($f);
}

// Assign people to functions
$fnAssignments = [
    [3, 'mhoskins'], [3, 'abrown'], [3, 'lcooper'],
    [7, 'jmoreau'], [7, 'rpatel'],
    [6, 'tkessler'],
    [1, 'dtheriault'], [2, 'dtheriault'],
    [4, 'obenoit'],
    [8, 'hmarshall'], [9, 'hmarshall'],
    [10, 'ewinters'],
    [11, 'snavarro'], [12, 'snavarro'],
    [13, 'aturner'],
    [15, 'kfairley'], [15, 'jmcintyre'],
    [16, 'cdelgado'],
];
$insertFnPeople = $db->prepare("INSERT INTO functions_people (function_id, person_id) SELECT ?, id FROM people WHERE IDIR = ? COLLATE NOCASE");
foreach ($fnAssignments as $fa) {
    $insertFnPeople->execute([$fa[0], $fa[1]]);
}
echo "  Created " . count($functions) . " functions with " . count($fnAssignments) . " assignments\n";

// -------------------------------------------------------------------------
// Scheduling: a draft term (id=4 to match axe/lighthouse page configs),
// a course_scheduling_config with a frequency, and a scheduling note so the
// audit pages for term.php, frequencies.php, and the course.php scheduling
// tab all render with real data. FCON is Blended + PSA Corporate Learning
// which passes the scheduling-tab gating in course.php.
// -------------------------------------------------------------------------
$mhoskinsId = (int)$db->query("SELECT id FROM people WHERE IDIR = 'mhoskins' COLLATE NOCASE")->fetchColumn();
$db->prepare("
    INSERT INTO scheduling_terms (id, name, start_date, end_date, status, created_by_id)
    VALUES (4, 'Seed Term 2026 May-Aug', '2026-05-01', '2026-08-31', 'draft', ?)
")->execute([$mhoskinsId]);

$monthlyId = (int)$db->query("SELECT id FROM scheduling_frequencies WHERE slug='monthly'")->fetchColumn();
if ($monthlyId > 0) {
    $cscStmt = $db->prepare("
        INSERT INTO course_scheduling_config
            (course_id, frequency_id, webinar_platform, tech_support, facilitator_signup, updated_at)
        VALUES (?, ?, ?, ?, ?, datetime('now','localtime'))
    ");
    $cscStmt->execute([
        'FCON',
        $monthlyId,
        'Teams',
        'When class is over 50 or only one facilitator is available.',
        'Facilitators self-select via Teams channel rotation.',
    ]);

    $db->prepare("
        INSERT OR IGNORE INTO courses_people (course_id, person_id, role, date)
        SELECT 'FCON', id, 'Scheduler', date('now') FROM people WHERE IDIR = 'mhoskins' COLLATE NOCASE
    ")->execute();

    $db->prepare("
        INSERT INTO course_scheduling_notes (course_id, note, created_by_id)
        SELECT 'FCON', 'Seed data: FCON runs monthly out of PSA Corporate Learning.', id FROM people WHERE IDIR = 'mhoskins' COLLATE NOCASE
    ")->execute();
}
echo "  Created scheduling term (id=4) and FCON scheduling config\n";

// Scheduling classes: one standalone session (id=1, for edit-class.php) plus a
// 3-session weekly series (series_id SER-TEST-001, for edit-series.php). These
// also give the term week/month views real sessions to render instead of an
// empty grid. created_by is the plain IDIR string per the column definition.
$schedClassStmt = $db->prepare("
    INSERT INTO scheduling_classes
        (id, term_id, course_id, start_date, start_time, end_time, time_slot,
         delivery_method, platform, min_enroll, max_enroll, series_id, created_by)
    VALUES (?, 4, 'FCON', ?, ?, ?, ?, ?, ?, ?, ?, ?, 'mhoskins')
");
// Standalone class (id=1)
$schedClassStmt->execute([1, '2026-05-12', '09:00', '12:00', 1, 'Webinar', 'Teams', 8, 24, null]);
// Weekly series SER-TEST-001 (ids 2-4)
$schedClassStmt->execute([2, '2026-06-02', '13:00', '16:00', 2, 'Webinar', 'Teams', 8, 24, 'SER-TEST-001']);
$schedClassStmt->execute([3, '2026-06-09', '13:00', '16:00', 2, 'Webinar', 'Teams', 8, 24, 'SER-TEST-001']);
$schedClassStmt->execute([4, '2026-06-16', '13:00', '16:00', 2, 'Webinar', 'Teams', 8, 24, 'SER-TEST-001']);
echo "  Created 4 scheduling classes (1 standalone + 3-session series SER-TEST-001)\n";

// -------------------------------------------------------------------------
// Documentation hub: one synced doc so github-doc.php renders a real page.
// The github_docs_fts mirror auto-populates via the schema's INSERT trigger.
// Enable write mode so new.php (and the doc viewer's edit affordances) render
// instead of redirecting with "writes are currently disabled".
// -------------------------------------------------------------------------
$db->exec("INSERT INTO app_settings (key, value) VALUES ('documentation_write_mode', 'direct-to-main')");
$docContent = "# Test Guide\n\n"
    . "This is seed content for the accessibility audit of the documentation viewer.\n\n"
    . "## Overview\n\n"
    . "It exercises Parsedown rendering with headings, lists, and a link.\n\n"
    . "- First item\n- Second item\n- Third item\n\n"
    . "See the [documentation hub](/documentation/) for more.\n";
$db->prepare("
    INSERT INTO github_docs (path, name, directory, title, content, sha, size)
    VALUES ('docs/test-guide.md', 'test-guide.md', 'docs', 'Test Guide', ?, 'seedsha0000000000000000000000000000000000', ?)
")->execute([$docContent, strlen($docContent)]);
echo "  Created github_docs entry (docs/test-guide.md)\n";

// -------------------------------------------------------------------------
// Saved Queries, Page Feedback, and Resource Reviews
// -------------------------------------------------------------------------
$db->exec("
    INSERT INTO saved_queries (id, name, description, sql_text, parameters_json, created_by, updated_by)
    VALUES (
        1,
        'Featured courses',
        'Quick audit query for featured courses.',
        'SELECT course_id, course_name, status FROM courses WHERE featured = 1 ORDER BY course_name',
        '[]',
        'lighthouse-user',
        'lighthouse-user'
    )
");

$db->exec("
    INSERT INTO page_feedback_threads (
        id, page_url, page_path, page_title, selector, selector_text, note_title, note_body,
        priority, status, visibility, created_by, created_at, sync_status
    ) VALUES (
        1,
        '/course.php?id=FCON',
        '/course.php',
        'Fierce Conversations',
        '#course-description',
        'Course description',
        'Clarify accessibility note',
        'Add a clearer note about captioned video assets in the course materials section.',
        'high',
        'backlog',
        'internal',
        'lighthouse-user',
        datetime('now', 'localtime'),
        'pending'
    )
");
$db->exec("
    INSERT INTO page_feedback_comments (thread_id, body, created_by, created_at, source, sync_status)
    VALUES (
        1,
        'Seeded thread for accessibility audits and UI coverage.',
        'jmoreau',
        datetime('now', 'localtime'),
        'local',
        'pending'
    )
");

$db->exec("
    INSERT INTO resource_reviews (
        review_id, status, created_by, updated_at, updated_by,
        resource_type, course_id, resource_name, resource_owner, delivery_method, duration, audience, topic,
        learning_outcomes, notes, measurable_outcomes, organizational_baseline, learning_metric, support_changing_skills,
        principle_learner_centre, principle_learner_centre_support,
        principle_business_priority, principle_business_priority_support,
        principle_available_jit, principle_available_jit_support,
        principle_empower_growth, principle_empower_growth_support,
        principle_promote_connectedness, principle_promote_connectedness_support,
        principle_anchor_content, principle_anchor_content_support,
        principle_encourage_reflection, principle_encourage_reflection_support,
        principle_overall_percent,
        meets_accessibility, meets_accessibility_detail,
        missing_content, missing_content_detail,
        reduces_risk, reduces_risk_detail,
        significant_reach, significant_reach_detail,
        recommended_updates, recommended_updates_detail,
        uncompleted_update_risk,
        resource_redirect, resource_redirect_detail
    ) VALUES (
        'RR-001', 'Draft', 'lighthouse-user', datetime('now', 'localtime'), 'lighthouse-user',
        'Facilitator Guide', 'FCON', 'Fierce Conversations Facilitator Guide', 'PSA Corporate Learning Branch', 'Classroom', '1 day', 'People Leaders', 'Communication',
        'Support facilitators delivering the updated Fierce Conversations curriculum.',
        'Seed review used by automated accessibility audits.',
        'Facilitators can consistently deliver current material.',
        'Legacy guide references pre-2025 policy content.',
        'Facilitator confidence and delivery consistency.',
        'Supports refreshed facilitation skills and policy awareness.',
        'Yes', 'Structure is easy for facilitators to scan.',
        'Yes', 'Aligned to active course stewardship priorities.',
        'Yes', 'Guide is available where facilitators need it.',
        'Yes', 'Helps facilitators improve delivery quality.',
        'Yes', 'Shared guide supports consistent cohort experience.',
        'Yes', 'Builds on the existing FCON materials set.',
        'Yes', 'Prompts facilitators to debrief and reflect.',
        100,
        'Yes', 'Captions, alt text, and reading order were reviewed.',
        'No', 'Core content is complete.',
        'Yes', 'Reduces delivery drift and outdated guidance.',
        'Yes', 'Used across a core leadership offering.',
        'If Time Allows', 'Tighten the examples in section 3.',
        'Minor inconsistency in facilitator examples.',
        'No', 'No alternate resource needed.'
    )
");
echo "  Created saved query, feedback thread, and resource review fixtures\n";

// -------------------------------------------------------------------------
// Rebuild FTS index
// -------------------------------------------------------------------------
$db->exec("INSERT INTO courses_fts(courses_fts) VALUES('rebuild')");
echo "  FTS index rebuilt\n";

$db->commit();

// =========================================================================
// Content Inventory Database
// =========================================================================
echo "\nCreating content inventory database...\n";
$liDbFile = $storageDir . '/test_content_inventory.db';
if (file_exists($liDbFile)) {
    unlink($liDbFile);
}
$liDb = new PDO("sqlite:$liDbFile");
$liDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$liDb->exec('PRAGMA journal_mode = WAL');
$liDb->exec('PRAGMA foreign_keys = ON');

$liDb->exec("CREATE TABLE IF NOT EXISTS files (
    id INTEGER PRIMARY KEY AUTOINCREMENT, full_path TEXT NOT NULL UNIQUE, directory TEXT NOT NULL,
    name TEXT NOT NULL, extension TEXT, size_bytes INTEGER NOT NULL DEFAULT 0,
    created_at TEXT, modified_at TEXT, accessed_at TEXT, root_folder TEXT,
    depth INTEGER NOT NULL DEFAULT 0, is_junk INTEGER NOT NULL DEFAULT 0,
    is_dead_tech INTEGER NOT NULL DEFAULT 0, queue_status TEXT,
    first_seen_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    last_scanned_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    source TEXT NOT NULL DEFAULT 'learning')");
$liDb->exec("CREATE TABLE IF NOT EXISTS scan_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT, started_at TEXT NOT NULL, completed_at TEXT,
    scan_type TEXT NOT NULL DEFAULT 'incremental', files_scanned INTEGER DEFAULT 0,
    files_added INTEGER DEFAULT 0, files_updated INTEGER DEFAULT 0, files_removed INTEGER DEFAULT 0,
    total_files INTEGER DEFAULT 0, total_size_bytes INTEGER DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'running', error_message TEXT, scan_root TEXT,
    source TEXT NOT NULL DEFAULT 'learning')");
$liDb->exec("CREATE TABLE IF NOT EXISTS summary_by_extension (extension TEXT NOT NULL, file_count INTEGER NOT NULL, total_size_bytes INTEGER NOT NULL, source TEXT NOT NULL DEFAULT 'learning', PRIMARY KEY (extension, source))");
$liDb->exec("CREATE TABLE IF NOT EXISTS summary_by_folder (root_folder TEXT NOT NULL, file_count INTEGER NOT NULL, total_size_bytes INTEGER NOT NULL, source TEXT NOT NULL DEFAULT 'learning', PRIMARY KEY (root_folder, source))");
$liDb->exec("CREATE TABLE IF NOT EXISTS summary_by_modified_year (modified_year TEXT NOT NULL, file_count INTEGER NOT NULL, total_size_bytes INTEGER NOT NULL, source TEXT NOT NULL DEFAULT 'learning', PRIMARY KEY (modified_year, source))");
$liDb->exec("CREATE TABLE IF NOT EXISTS summary_by_accessed_year (accessed_year TEXT NOT NULL, file_count INTEGER NOT NULL, total_size_bytes INTEGER NOT NULL, source TEXT NOT NULL DEFAULT 'learning', PRIMARY KEY (accessed_year, source))");
$liDb->exec("CREATE TABLE IF NOT EXISTS deletion_queue (
    id INTEGER PRIMARY KEY AUTOINCREMENT, file_id INTEGER NOT NULL, original_path TEXT NOT NULL,
    trash_path TEXT, size_bytes INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','approved','rejected','completed','failed')),
    reason TEXT, flagged_by TEXT NOT NULL, flagged_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    reviewed_by TEXT, reviewed_at TEXT, completed_at TEXT, error_message TEXT, batch_id TEXT,
    source TEXT NOT NULL DEFAULT 'learning', FOREIGN KEY (file_id) REFERENCES files(id))");

$sampleFiles = [
    ['E:\\Learning\\test-course\\overview.html',         'E:\\Learning\\test-course',          'overview.html', '.html', 12000,    'test-course',           0, 0],
    ['E:\\Learning\\fierce-conversations\\index.html',   'E:\\Learning\\fierce-conversations', 'index.html',   '.html', 15000,    'fierce-conversations', 0, 0],
    ['E:\\Learning\\fierce-conversations\\slides.pptx',  'E:\\Learning\\fierce-conversations', 'slides.pptx',  '.pptx', 2500000,  'fierce-conversations', 0, 0],
    ['E:\\Learning\\fierce-conversations\\video.mp4',    'E:\\Learning\\fierce-conversations', 'video.mp4',    '.mp4',  85000000, 'fierce-conversations', 0, 0],
    ['E:\\Learning\\dei-essentials\\module1.html',       'E:\\Learning\\dei-essentials',       'module1.html', '.html', 22000,    'dei-essentials',       0, 0],
    ['E:\\Learning\\dei-essentials\\module2.html',       'E:\\Learning\\dei-essentials',       'module2.html', '.html', 18000,    'dei-essentials',       0, 0],
    ['E:\\Learning\\old-flash\\legacy-course.swf',       'E:\\Learning\\old-flash',            'legacy-course.swf', '.swf', 3200000, 'old-flash',        0, 1],
    ['E:\\Learning\\old-flash\\Thumbs.db',               'E:\\Learning\\old-flash',            'Thumbs.db',    '.db',   8000,     'old-flash',            1, 0],
    ['E:\\Learning\\im-117\\scorm\\imsmanifest.xml',     'E:\\Learning\\im-117\\scorm',        'imsmanifest.xml', '.xml', 4500,   'im-117',               0, 0],
    ['E:\\Learning\\im-117\\scorm\\content.html',        'E:\\Learning\\im-117\\scorm',        'content.html', '.html', 35000,    'im-117',               0, 0],
    ['E:\\Learning\\welcome-bcps\\recording.mp4',        'E:\\Learning\\welcome-bcps',         'recording.mp4','.mp4',  120000000,'welcome-bcps',         0, 0],
];
$insertFile = $liDb->prepare("INSERT INTO files (full_path, directory, name, extension, size_bytes, created_at, modified_at, accessed_at, root_folder, is_junk, is_dead_tech) VALUES (?, ?, ?, ?, ?, '2023-06-15 10:00:00', '2024-09-20 14:30:00', '2025-01-10 09:00:00', ?, ?, ?)");
foreach ($sampleFiles as $f) {
    $insertFile->execute($f);
}

$liDb->exec("INSERT INTO summary_by_extension (extension, file_count, total_size_bytes, source)
    SELECT COALESCE(NULLIF(extension, ''), '(none)'), COUNT(*), SUM(size_bytes), COALESCE(source, 'learning') FROM files GROUP BY extension, source");
$liDb->exec("INSERT INTO summary_by_folder (root_folder, file_count, total_size_bytes, source)
    SELECT root_folder, COUNT(*), SUM(size_bytes), COALESCE(source, 'learning') FROM files GROUP BY root_folder, source");
$liDb->exec("INSERT INTO summary_by_modified_year (modified_year, file_count, total_size_bytes, source)
    SELECT substr(modified_at, 1, 4), COUNT(*), SUM(size_bytes), COALESCE(source, 'learning') FROM files GROUP BY substr(modified_at, 1, 4), source");
$liDb->exec("INSERT INTO summary_by_accessed_year (accessed_year, file_count, total_size_bytes)
    SELECT substr(accessed_at, 1, 4), COUNT(*), SUM(size_bytes) FROM files GROUP BY substr(accessed_at, 1, 4)");
$liDb->exec("INSERT INTO scan_runs (started_at, completed_at, scan_type, files_scanned, files_added, total_files, total_size_bytes, status)
    VALUES ('2026-03-24 22:00:00', '2026-03-24 22:01:00', 'csv_import', 11, 11, 11, 210814500, 'completed')");
echo "  Created content inventory DB with " . count($sampleFiles) . " sample files\n";

// =========================================================================
// Newsletter Database
// =========================================================================
echo "\nCreating newsletter database...\n";
$newsletterDbFile = $storageDir . '/test_newsletters.db';
if (file_exists($newsletterDbFile)) {
    unlink($newsletterDbFile);
}
$newsletterDb = new PDO("sqlite:$newsletterDbFile");
$newsletterDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$newsletterDb->exec('PRAGMA journal_mode = WAL');
$newsletterDb->exec('PRAGMA foreign_keys = ON');

$newsletterDb->exec("
    CREATE TABLE newsletters (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        description TEXT,
        form_id TEXT UNIQUE,
        api_username TEXT,
        api_password TEXT,
        api_url TEXT DEFAULT 'https://submit.digital.gov.bc.ca/app/api/v1/forms',
        tracking_url TEXT,
        is_active INTEGER DEFAULT 1,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        type TEXT DEFAULT 'newsletter',
        feature_image_url TEXT,
        template_id INTEGER
    )
");
$newsletterDb->exec("
    CREATE TABLE subscriptions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL,
        newsletter_id INTEGER NOT NULL,
        status TEXT DEFAULT 'active',
        source TEXT DEFAULT 'form',
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        last_audited_at TEXT,
        audit_flag TEXT,
        -- Re-confirmation state machine columns (match production via
        -- tools/migrate_reconfirmation.php). confirm.php and newsletter_dashboard.php
        -- both read these; without them the test mirror drifts from prod.
        confirmed_at TEXT,
        reconfirm_stage INTEGER DEFAULT 0,
        reconfirm_token TEXT,
        reconfirm_token_created_at TEXT,
        UNIQUE(email, newsletter_id)
    )
");
$newsletterDb->exec("
    CREATE TABLE subscription_history (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL,
        newsletter_id INTEGER NOT NULL,
        action TEXT NOT NULL,
        timestamp TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        submission_id TEXT,
        raw_data TEXT
    )
");
$newsletterDb->exec("
    CREATE TABLE last_sync (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        newsletter_id INTEGER NOT NULL,
        last_sync_timestamp TEXT,
        sync_type TEXT DEFAULT 'submissions',
        records_processed INTEGER DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
    )
");
$newsletterDb->exec("
    CREATE TABLE email_campaigns (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        newsletter_id INTEGER,
        subject TEXT NOT NULL,
        html_body TEXT NOT NULL,
        text_body TEXT,
        from_email TEXT NOT NULL,
        sent_to_count INTEGER DEFAULT 0,
        sent_at TEXT,
        ches_transaction_id TEXT,
        status TEXT DEFAULT 'pending',
        processing_status TEXT DEFAULT 'pending',
        processed_count INTEGER DEFAULT 0,
        failed_count INTEGER DEFAULT 0,
        last_processed_id INTEGER DEFAULT 0,
        paused_at TEXT,
        completed_at TEXT,
        error_message TEXT,
        -- scheduled campaigns (tools/migrate_scheduled_campaigns.php)
        scheduled_for TEXT,
        schedule_frequency TEXT,
        schedule_day INTEGER,
        schedule_time TEXT,
        -- saved-query attachment (tools/migrate_saved_queries.php + migrate_newsletter_attachment_format.php)
        query_id INTEGER,
        query_params_json TEXT,
        attachment_filename TEXT,
        attachment_csv TEXT,
        attachment_format TEXT DEFAULT 'csv',
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
    )
");
// email_queue — required by newsletter_dashboard, send_newsletter, campaign_view
// and campaign_monitor. Mirrors tools/migrate_newsletter_db.php (plus the saved-
// query attachment columns from tools/migrate_saved_queries.php).
$newsletterDb->exec("
    CREATE TABLE email_queue (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        campaign_id INTEGER NOT NULL,
        recipient_email TEXT NOT NULL,
        subject TEXT NOT NULL,
        html_body TEXT NOT NULL,
        text_body TEXT,
        from_email TEXT NOT NULL,
        status TEXT DEFAULT 'pending',
        attempts INTEGER DEFAULT 0,
        ches_transaction_id TEXT,
        error_message TEXT,
        attachment_filename TEXT,
        attachment_base64 TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        sent_at TEXT,
        FOREIGN KEY (campaign_id) REFERENCES email_campaigns(id)
    )
");
$newsletterDb->exec("
    CREATE TABLE newsletter_templates (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        description TEXT,
        html_template TEXT NOT NULL,
        is_default INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
    )
");

$newsletterDb->exec("
    INSERT INTO newsletter_templates (id, name, description, html_template, is_default, created_at, updated_at)
    VALUES (
        1,
        'Standard Branch Template',
        'Default responsive wrapper for branch newsletters.',
        '<html><body><h1>{{subject}}</h1><div>{{content}}</div></body></html>',
        1,
        datetime('now', 'localtime'),
        datetime('now', 'localtime')
    )
");
$newsletterDb->exec("
    INSERT INTO newsletters (
        id, name, description, form_id, api_username, api_password, api_url,
        tracking_url, is_active, created_at, updated_at, type, feature_image_url, template_id
    ) VALUES (
        1,
        'Leadership Updates',
        'Monthly updates for learning partners and facilitators.',
        '11111111-1111-1111-1111-111111111111',
        'leadership-updates',
        'encrypted-placeholder',
        'https://submit.digital.gov.bc.ca/app/api/v1/forms',
        'https://example.gov.bc.ca/newsletters/leadership-updates',
        1,
        datetime('now', 'localtime'),
        datetime('now', 'localtime'),
        'newsletter',
        'https://example.gov.bc.ca/images/leadership-updates.png',
        1
    )
");
$newsletterDb->exec("
    INSERT INTO subscriptions (email, newsletter_id, status, source, created_at, updated_at, last_audited_at, audit_flag)
    VALUES
        ('avery.brown@gov.bc.ca', 1, 'active', 'seed', datetime('now', 'localtime'), datetime('now', 'localtime'), datetime('now', 'localtime'), NULL),
        ('morgan.hoskins@gov.bc.ca', 1, 'active', 'seed', datetime('now', 'localtime'), datetime('now', 'localtime'), NULL, NULL)
");
// Give one subscriber a valid re-confirmation token so confirm.php renders its
// success state in the a11y audit. Note: visiting confirm.php consumes the
// token (sets it NULL), so a second audit pass renders the "expired" state —
// both are valid renderConfirmPage() outputs worth auditing.
$confirmToken = str_repeat('a1b2c3d4', 8); // 64 hex chars, matches confirm.php's /^[a-f0-9]{64}$/
$newsletterDb->prepare("
    UPDATE subscriptions
    SET reconfirm_token = ?, reconfirm_stage = 1,
        reconfirm_token_created_at = datetime('now', 'localtime')
    WHERE email = 'avery.brown@gov.bc.ca'
")->execute([$confirmToken]);
$newsletterDb->exec("
    INSERT INTO last_sync (newsletter_id, last_sync_timestamp, sync_type, records_processed, created_at)
    VALUES (1, datetime('now', 'localtime'), 'submissions', 2, datetime('now', 'localtime'))
");
$newsletterDb->exec("
    INSERT INTO email_campaigns (newsletter_id, subject, html_body, text_body, from_email, sent_to_count, status, processing_status, created_at)
    VALUES (1, 'Leadership Updates May 2026', '<p>Seed campaign</p>', 'Seed campaign', 'learning@example.gov.bc.ca', 2, 'pending', 'pending', datetime('now', 'localtime'))
");
echo "  Created newsletter DB with 1 newsletter, 2 subscribers, and 1 template\n";

// =========================================================================
// Surveys Database
// =========================================================================
echo "\nCreating surveys database...\n";
$surveysDbFile = $storageDir . '/test_surveys.db';
if (file_exists($surveysDbFile)) {
    unlink($surveysDbFile);
}
$surveysDb = new PDO("sqlite:$surveysDbFile");
$surveysDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$surveysDb->exec('PRAGMA journal_mode = WAL');
$surveysDb->exec('PRAGMA foreign_keys = ON');

$surveysDb->exec("
    CREATE TABLE surveys (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        form_id TEXT NOT NULL UNIQUE,
        name TEXT NOT NULL DEFAULT '',
        description TEXT NOT NULL DEFAULT '',
        slug TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'pending',
        course_id TEXT,
        form_secret_encrypted TEXT,
        published_version INTEGER,
        published_version_id TEXT,
        questions_json TEXT,
        last_chefs_updated_at TEXT,
        last_responses_synced_at TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
    )
");
$surveysDb->exec("
    CREATE TABLE responses (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        survey_id INTEGER NOT NULL,
        submission_id TEXT NOT NULL,
        confirmation_id TEXT,
        class_code TEXT,
        course_code TEXT,
        submitted_at TEXT NOT NULL,
        response_json TEXT NOT NULL,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        UNIQUE(survey_id, submission_id)
    )
");
$surveysDb->exec("
    CREATE TABLE sync_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        survey_id INTEGER,
        sync_type TEXT NOT NULL DEFAULT 'manual',
        started_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        completed_at TEXT,
        responses_added INTEGER DEFAULT 0,
        responses_total INTEGER DEFAULT 0,
        status TEXT NOT NULL DEFAULT 'running',
        error_message TEXT,
        triggered_by TEXT
    )
");

$surveysDb->exec("
    INSERT INTO surveys (
        id, form_id, name, description, slug, status, course_id,
        published_version, published_version_id, questions_json,
        last_chefs_updated_at, last_responses_synced_at, created_at, updated_at
    ) VALUES (
        1,
        '22222222-2222-2222-2222-222222222222',
        'Fierce Conversations Evaluation',
        'Post-course learner feedback form.',
        'fierce-conversations-evaluation',
        'active',
        'FCON',
        3,
        'v3',
        '[]',
        datetime('now', 'localtime'),
        datetime('now', 'localtime'),
        datetime('now', 'localtime'),
        datetime('now', 'localtime')
    )
");
$surveysDb->exec("
    INSERT INTO responses (survey_id, submission_id, confirmation_id, class_code, course_code, submitted_at, response_json, created_at)
    VALUES
        (1, 'sub-001', 'conf-001', 'CLS-001', 'FCON', datetime('now', '-7 days', 'localtime'), '{\"rating\":5}', datetime('now', 'localtime')),
        (1, 'sub-002', 'conf-002', 'CLS-001', 'FCON', datetime('now', '-2 days', 'localtime'), '{\"rating\":4}', datetime('now', 'localtime'))
");
$surveysDb->exec("
    INSERT INTO sync_runs (survey_id, sync_type, started_at, completed_at, responses_added, responses_total, status, triggered_by)
    VALUES (1, 'manual', datetime('now', '-1 day', 'localtime'), datetime('now', '-1 day', 'localtime'), 2, 2, 'success', 'lighthouse-user')
");
echo "  Created surveys DB with 1 survey and 2 responses\n";

// =========================================================================
// Summary
// =========================================================================
echo "\n" . str_repeat('=', 60) . "\n";
echo "Database seeding complete!\n";
echo "Database: $dbFile\n";
echo "\nTest data includes:\n";
echo "  - " . count($people) . " people (across 7 teams, with ED and 4 directors)\n";
echo "  - " . count($venues) . " venues\n";
echo "  - " . count($partners) . " partners + 2 development partners\n";
echo "  - " . count($courses) . " courses (18 active + 1 requested + 1 open access)\n";
echo "  - " . count($classes) . " classes (4 upcoming, 3 past/closed)\n";
echo "  - " . count($teamAssignments) . " course team assignments (with history)\n";
echo "  - 3 change requests with comments and timeline\n";
echo "  - " . count($functions) . " functions with " . count($fnAssignments) . " assignments\n";
echo "  - Content inventory DB with " . count($sampleFiles) . " sample files\n";
echo "  - Newsletter DB with 1 newsletter and 2 subscribers\n";
echo "  - Surveys DB with 1 survey and 2 responses\n";
