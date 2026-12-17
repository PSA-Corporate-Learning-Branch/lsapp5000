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

// The app's zone (includes/config.php), so seeded dates and times mean what the
// pages take them to mean. The CI runners themselves are on UTC.
date_default_timezone_set('America/Vancouver');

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

// NOTE: this script must not write config.local.php. Consumers that serve
// the app at root (lighthouse/axe workflows, run-a11y-local.sh, ci_router)
// set APP_BASE_PATH='' via environment; take-screenshots.sh serves via
// dev_router at /lsapp and needs the '/lsapp' default. A config.local.php
// created here would override the base path for BOTH stacks and 404 every
// asset in whichever one it doesn't match.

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

// Register custom SQLite functions required by audit triggers. The actor and
// IP are variables so the activity-feed section can make its changes as
// seeded people; everything before it is the seed itself, recorded as 'cli'.
$auditActor = 'cli';
$auditIp = 'cli';
$db->sqliteCreateFunction('audit_actor', function () use (&$auditActor): string {
    return $auditActor;
}, 0);
$db->sqliteCreateFunction('audit_ip', function () use (&$auditIp): string {
    return $auditIp;
}, 0);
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
    ['dchow',    'Employees',      'Derek Chow',         'derek.chow@example.gov.bc.ca',         'Facilitator',                            null,             'Active', 0, 'he/him'],
    ['rsantos',  'Leaders',        'Rosa Santos',        'rosa.santos@example.gov.bc.ca',        'Senior Facilitator',                     null,             'Active', 0, 'she/her'],
    ['kboyko',   'Employees',      'Katya Boyko',        'katya.boyko@example.gov.bc.ca',        'Facilitator',                            null,             'Active', 0, 'she/her'],
    ['fmartin',  'Coaching',       'Felix Martin',       'felix.martin@example.gov.bc.ca',       'Leadership Coach and Facilitator',       null,             'Active', 0, 'he/him'],

    // Additional team members
    ['gosei',    'Operations',     'Grace Osei',         'grace.osei@example.gov.bc.ca',         'Business Analyst',                       null,             'Active', 0, 'she/her'],
    ['ldube',    'Governance',     'Lucien Dubé',        'lucien.dube@example.gov.bc.ca',        'Data Analyst',                           null,             'Active', 0, 'he/him'],
    ['wtakahashi','LeadershipDev', 'Wendy Takahashi',    'wendy.takahashi@example.gov.bc.ca',    'Program Advisor',                        null,             'Active', 0, 'she/her'],
    ['rsingh',   'Employees',      'Raj Singh',          'raj.singh@example.gov.bc.ca',          'Learning Coordinator',                   null,             'Active', 0, 'he/him'],
    ['mokafor',  'Leaders',        'Maya Okafor',        'maya.okafor@example.gov.bc.ca',        'Learning Consultant',                    null,             'Active', 0, 'she/her'],
    ['tnielsen', 'Governance',     'Thea Nielsen',       'thea.nielsen@example.gov.bc.ca',       'Evaluation Specialist',                  null,             'Active', 0, 'she/her'],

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
    [5, 'Prince George Learning Hub',   'Janet Kootenay', '250-555-0500', '1044 5th Ave',     'Prince George', 'BC', 'V2L 5G4', 'hub@pglh.example.com',   1, 'Northern BC'],
    [6, 'Kelowna Training Centre',      'Omar Haddad',    '250-555-0600', '1815 Kirschner Rd','Kelowna',   'BC', 'V1Y 4N7', 'training@ktc.example.com',   1, 'Interior'],
    [7, 'Surrey Provincial Office',     'Lena Petrov',    '604-555-0700', '13450 102 Ave',    'Surrey',    'BC', 'V3T 5X3', 'rooms@spo.example.com',      1, 'Lower Mainland'],
    [8, 'Selkirk Waterfront Boardroom', 'Chris Yuen',     '250-555-0800', '2957 Jutland Rd',  'Victoria',  'BC', 'V8T 5J9', 'bookings@swb.example.com',   1, 'Vancouver Island'],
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

    // Policy and Regulation
    ['BN-WRITE',      'Active',    'Writing Effective Briefing Notes',                                'Briefing Notes', 14, 1, 6, 'PSA Learning System',  1, 'Structure, tone, and evidence for briefing notes that decision-makers can act on.', 0, 0, 0],
    ['CABINET-SUB',   'Active',    'Cabinet and Treasury Board Submissions',                          'Cab Subs',       14, 6, 3, 'PSA Learning System',  1, 'Preparing submissions that move smoothly through cabinet and Treasury Board review.', 8, 20, 0],
    ['POLICY-201',    'Active',    'Policy Analysis in Practice',                                     'Policy 201',     14, 1, 1, 'PSA Learning System',  1, 'Applied policy analysis: options development, consultation, and implementation planning.', 10, 24, 0],

    // Finance and Accounting
    ['FIN-CORE',      'Active',    'Core Financial Administration',                                   'Fin Core',       5,  1, 6, 'PSA Learning System',  1, 'The financial administration framework every expense authority needs to know.', 0, 0, 0],
    ['FIN-BUDGET',    'Active',    'Budgeting and Forecasting Fundamentals',                          'Budgeting',      5,  6, 5, 'PSA Learning System',  1, 'Building defensible budgets and forecasts for branch and division planning.', 12, 40, 0],
    ['EXPENSE-101',   'Active',    'Travel and Expense Essentials',                                   'Expense 101',    5,  1, 6, 'PSA Learning System',  1, 'Claiming travel and business expenses correctly the first time.', 0, 0, 0],

    // Procurement and Contract Management
    ['PROC-101',      'Active',    'Procurement Foundations',                                         'Proc 101',       15, 1, 6, 'PSA Learning System',  1, 'Procurement rules, thresholds, and solicitation basics for program staff.', 0, 0, 0],
    ['CONTRACT-MGMT', 'Active',    'Contract Management Essentials',                                  'Contract Mgmt',  15, 4, 3, 'PSA Learning System',  1, 'Managing deliverables, amendments, and vendor performance across the contract lifecycle.', 10, 24, 0],
    ['VENDOR-REL',    'Inactive',  'Working with Vendors',                                            'Vendor Rel',     15, 1, 5, 'PSA Learning System',  1, 'Retired: vendor relationship content merged into Contract Management Essentials.', 10, 40, 0],

    // Project Management and Innovation
    ['PM-100',        'Active',    'PM 100: Project Management Essentials',                           'PM 100',         16, 1, 6, 'PSA Learning System',  1, 'Scoping, scheduling, and risk basics for first-time project leads.', 0, 0, 0],
    ['PM-300',        'Active',    'PM 300: Leading Complex Projects',                                'PM 300',         16, 6, 3, 'PSA Learning System',  1, 'Governance, dependencies, and stakeholder management on multi-team initiatives.', 10, 20, 0],
    ['AGILE-INTRO',   'Active',    'Agile Ways of Working',                                           'Agile Intro',    16, 1, 5, 'PSA Learning System',  3, 'Iterative delivery, standups, and retrospectives adapted for government teams.', 12, 60, 0],
    ['CHANGE-MGMT',   'Active',    'Leading Through Change',                                          'Change Mgmt',    16, 4, 1, 'PSA Learning System',  1, 'Helping teams navigate reorganizations, new systems, and shifting priorities.', 10, 24, 0],
    ['SERVICE-DESIGN','Active',    'Service Design Fundamentals',                                     'Service Design', 12, 1, 1, 'PSA Learning System',  3, 'User research, journey mapping, and prototyping for citizen-centred services.', 10, 24, 0],
    ['IDEA-LAB',      'Active',    'Innovation Lab: From Idea to Pilot',                              'Idea Lab',       12, 1, 3, 'PSA Learning System',  3, 'A hands-on sprint taking a service improvement idea to a testable pilot.', 8, 16, 0],

    // IT and Digital
    ['DATA-LIT',      'Active',    'Data Literacy for Decision Makers',                               'Data Literacy',  9,  4, 6, 'PSA Learning System',  3, 'Reading dashboards critically and asking the right questions of your data.', 0, 0, 0],
    ['CYBER-AWARE',   'Active',    'Cybersecurity Awareness',                                         'Cyber Aware',    9,  1, 6, 'PSA Learning System',  3, 'Recognizing phishing, protecting credentials, and reporting incidents.', 0, 0, 0],
    ['MS-TEAMS-ADV',  'Active',    'Collaborating with Microsoft Teams',                              'Teams Adv',      9,  1, 5, 'PSA Learning System',  3, 'Channels, files, and meeting practices that keep hybrid teams aligned.', 15, 80, 0],
    ['AI-RESP',       'Requested', 'Responsible Use of AI in Government',                             'Responsible AI', 9,  1, 5, 'PSA Learning System',  3, 'Guardrails, privacy considerations, and appropriate use cases for AI tools at work.', 20, 100, 0],

    // Information Management
    ['PRIV-101',      'Active',    'Privacy and FOIPPA Fundamentals',                                 'FOIPPA 101',     11, 1, 6, 'PSA Learning System',  1, 'Collection, use, and disclosure rules under FOIPPA for everyday work.', 0, 0, 0],
    ['RECORDS-101',   'Active',    'Managing Government Records',                                     'Records 101',    11, 1, 6, 'PSA Learning System',  1, 'What to keep, where to file it, and when it can be destroyed.', 0, 0, 0],
    ['IM-201',        'Active',    'IM 201: Information Management for Supervisors',                  'IM 201',         11, 4, 6, 'PSA Learning System',  1, 'Supervisor responsibilities for information assets, holds, and offboarding.', 0, 0, 0],

    // Indigenous Learning
    ['INDIG-CULT',    'Active',    'Indigenous Cultural Safety Foundations',                          'Cultural Safety',10, 1, 6, 'PSA Learning System',  2, 'Foundational learning on colonial history and culturally safe public service.', 0, 0, 0],
    ['UNDRIP-101',    'Active',    'UNDRIP and the Declaration Act',                                  'UNDRIP 101',     10, 1, 5, 'PSA Learning System',  2, 'What the Declaration Act means for programs, policy, and daily practice.', 15, 60, 0],
    ['RECON-ACTION',  'Active',    'Reconciliation in Action',                                        'Recon Action',   10, 4, 1, 'PSA Learning System',  2, 'Moving from awareness to concrete reconciliation commitments in your team.', 10, 24, 0],
    ['TERRITORY-ACK', 'Inactive',  'Meaningful Territory Acknowledgements',                           'Territory Ack',  10, 1, 5, 'PSA Learning System',  2, 'Retired: content folded into Indigenous Cultural Safety Foundations.', 10, 50, 0],

    // Equity, Diversity and Inclusion
    ['GBA-PLUS',      'Active',    'GBA+ Foundations',                                                'GBA+',           3,  1, 6, 'PSA Learning System',  4, 'Applying gender-based analysis plus to policies, programs, and services.', 0, 0, 0],
    ['ACCESS-SERV',   'Active',    'Accessible Service Delivery',                                     'Accessible Serv',3,  1, 5, 'PSA Learning System',  4, 'Serving people with disabilities well, in person and online.', 12, 50, 0],
    ['TRANS-INCL',    'Active',    'Trans-Inclusive Workplaces',                                      'Trans Inclusion',3,  1, 5, 'PSA Learning System',  4, 'Practical inclusion for trans and non-binary colleagues and clients.', 12, 50, 0],

    // Health, Safety and Well-Being
    ['MENTAL-FIRST',  'Active',    'Mental Health First Aid',                                         'MH First Aid',   6,  1, 3, 'PSA Learning System',  7, 'Recognizing and responding to colleagues experiencing mental health crises.', 8, 20, 0],
    ['ERGO-BASICS',   'Active',    'Office Ergonomics Basics',                                        'Ergonomics',     6,  1, 6, 'PSA Learning System',  7, 'Setting up desks, chairs, and screens to prevent strain injuries.', 0, 0, 0],
    ['SAFETY-COMM',   'Active',    'Joint Health and Safety Committees',                              'JHSC',           6,  1, 5, 'PSA Learning System',  7, 'Legislated duties and effective practice for committee members.', 10, 40, 0],
    ['RESILIENCE',    'Active',    'Building Personal Resilience',                                    'Resilience',     6,  1, 5, 'PSA Learning System',  1, 'Sustainable strategies for energy, focus, and recovery under pressure.', 15, 60, 0],

    // Human Resources Management
    ['LR-FOUND',      'Active',    'Labour Relations Foundations',                                    'LR Foundations', 8,  4, 3, 'PSA Learning System',  6, 'Grievances, discipline, and the supervisor role in labour relations.', 10, 24, 0],
    ['COLLECTIVE-AG', 'Active',    'Understanding the Collective Agreement',                          'Collective Agr', 8,  4, 6, 'PSA Learning System',  6, 'Key articles supervisors apply weekly: hours, leave, and scheduling.', 0, 0, 0],
    ['PERF-CONV',     'Active',    'Performance Conversations',                                       'Perf Conv',      8,  4, 5, 'PSA Learning System',  6, 'Giving clear, fair, and documented performance feedback.', 12, 40, 0],
    ['HIRING-101',    'Active',    'Hiring in the BC Public Service',                                 'Hiring 101',     8,  4, 6, 'PSA Learning System',  1, 'Merit-based hiring from posting to offer, including panel duties.', 0, 0, 0],

    // Communication and Facilitation
    ['CX-FRONTLINE',  'Active',    'Front-Line Service Excellence',                                   'Frontline CX',   2,  1, 3, 'PSA Learning System',  8, 'De-escalation, empathy, and accuracy for counter and phone service.', 10, 25, 0],
    ['DIFFICULT-CONV','Active',    'Navigating Difficult Interactions',                               'Difficult Conv', 2,  1, 5, 'PSA Learning System',  8, 'Staying grounded and productive when conversations get heated.', 12, 50, 0],
    ['PLAIN-LANG',    'Active',    'Plain Language Writing',                                          'Plain Language', 2,  1, 6, 'PSA Learning System',  1, 'Writing letters, web content, and forms people understand the first time.', 0, 0, 0],
    ['PRESENT-SKILLS','Active',    'Presenting with Confidence',                                      'Presenting',     2,  1, 3, 'PSA Learning System',  1, 'Structuring and delivering presentations that land, in person and online.', 8, 16, 0],

    // Leadership
    ['LEAD-NOW',      'Active',    'Leading Now: Foundations for New Supervisors',                    'Leading Now',    13, 4, 1, 'PSA Learning System',  1, 'The first-90-days toolkit for brand-new BCPS supervisors.', 10, 24, 0],
    ['EXEC-PRESENCE', 'Active',    'Executive Presence and Influence',                                'Exec Presence',  13, 2, 3, 'PSA Learning System',  1, 'Communicating vision and influencing outcomes at the executive table.', 6, 14, 0],
    ['MENTOR-SHIP',   'Requested', 'Mentorship in Practice',                                          'Mentorship',     13, 1, 5, 'PSA Learning System',  1, 'Structures and skills for effective mentoring relationships.', 15, 60, 0],
    ['STRAT-THINK',   'Active',    'Strategic Thinking for Senior Leaders',                           'Strategic Think',13, 6, 1, 'PSA Learning System',  1, 'Scanning, prioritizing, and positioning your division for what comes next.', 8, 18, 0],

    // Ethics and Being a PS Employee
    ['CONFLICT-INT',  'Active',    'Conflict of Interest Essentials',                                 'COI Essentials', 4,  1, 6, 'PSA Learning System',  1, 'Identifying, declaring, and managing conflicts of interest.', 0, 0, 0],
    ['ONBOARD-BUDDY', 'Active',    'Onboarding Buddies: Supporting New Hires',                        'Onboard Buddy',  1,  1, 5, 'PSA Learning System',  1, 'Being an effective first point of contact for a new colleague.', 10, 40, 0],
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
$db->exec("UPDATE courses SET requested_by_person_id = (SELECT id FROM people WHERE IDIR = 'tkessler' COLLATE NOCASE) WHERE course_id = 'AI-RESP'");
$db->exec("UPDATE courses SET requested_by_person_id = (SELECT id FROM people WHERE IDIR = 'pnguyen' COLLATE NOCASE) WHERE course_id = 'MENTOR-SHIP'");

// Registration platforms taxonomy (prod imports these from platforms.json;
// the schema only seeds the built-in 'No registration' row). Names must match
// what courses.platform stores — the dashboard joins on the name.
$db->exec("INSERT INTO platforms (id, name, slug, display_order) VALUES
    ('psa-learning-system',  'PSA Learning System',  'psa-learning-system',  10),
    ('psa-learning-curator', 'PSA Learning Curator', 'psa-learning-curator', 20),
    ('learninghub',          'LearningHUB',          'learninghub',          30)");
// Non-CLB partner courses register and publish through the LearningHUB.
$db->exec("UPDATE courses SET platform = 'LearningHUB', hub_published = 1 WHERE learninghub_partner_id != 1 AND status = 'Active'");
// The open-access course is public and needs no enrolment at all.
$db->exec("UPDATE courses SET platform = 'No registration' WHERE course_id = 'OA-TEST'");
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
    ['BN-WRITE',     'Course Steward',       'ewinters',  '2025-01-15'],
    ['BN-WRITE',     'Developer',            'dtheriault','2025-01-15'],
    ['CABINET-SUB',  'Course Steward',       'ewinters',  '2025-02-01'],
    ['POLICY-201',   'Course Steward',       'cdelgado',  '2025-02-10'],
    ['POLICY-201',   'Developer',            'jmoreau',   '2025-02-10'],
    ['FIN-CORE',     'Course Steward',       'gosei',     '2025-03-01'],
    ['FIN-BUDGET',   'Course Steward',       'gosei',     '2025-03-01'],
    ['EXPENSE-101',  'Course Steward',       'rsingh',    '2025-03-15'],
    ['PROC-101',     'Course Steward',       'aturner',   '2025-04-01'],
    ['PROC-101',     'Developer',            'rpatel',    '2025-04-01'],
    ['CONTRACT-MGMT','Course Steward',       'aturner',   '2025-04-01'],
    ['PM-100',       'Course Steward',       'bfischer',  '2025-01-20'],
    ['PM-100',       'Developer',            'dtheriault','2025-01-20'],
    ['PM-300',       'Course Steward',       'bfischer',  '2025-01-20'],
    ['AGILE-INTRO',  'Course Steward',       'tkessler',  '2025-05-01'],
    ['AGILE-INTRO',  'Developer',            'jmoreau',   '2025-05-01'],
    ['CHANGE-MGMT',  'Course Steward',       'mokafor',   '2025-05-10'],
    ['SERVICE-DESIGN','Course Steward',      'gosei',     '2025-06-01'],
    ['SERVICE-DESIGN','Developer',           'rpatel',    '2025-06-01'],
    ['IDEA-LAB',     'Course Steward',       'wtakahashi','2025-06-15'],
    ['DATA-LIT',     'Course Steward',       'ldube',     '2025-02-20'],
    ['DATA-LIT',     'Developer',            'jmoreau',   '2025-02-20'],
    ['CYBER-AWARE',  'Course Steward',       'tkessler',  '2025-01-10'],
    ['MS-TEAMS-ADV', 'Course Steward',       'tkessler',  '2025-07-01'],
    ['PRIV-101',     'Course Steward',       'hmarshall', '2025-01-05'],
    ['PRIV-101',     'Developer',            'rpatel',    '2025-01-05'],
    ['RECORDS-101',  'Course Steward',       'hmarshall', '2025-01-05'],
    ['IM-201',       'Course Steward',       'tnielsen',  '2025-08-01'],
    ['INDIG-CULT',   'Course Steward',       'snavarro',  '2025-02-01'],
    ['INDIG-CULT',   'Developer',            'dtheriault','2025-02-01'],
    ['UNDRIP-101',   'Course Steward',       'snavarro',  '2025-02-01'],
    ['RECON-ACTION', 'Course Steward',       'mokafor',   '2025-09-01'],
    ['GBA-PLUS',     'Course Steward',       'agraham',   '2025-03-10'],
    ['GBA-PLUS',     'Developer',            'jmoreau',   '2025-03-10'],
    ['ACCESS-SERV',  'Course Steward',       'agraham',   '2025-03-10'],
    ['TRANS-INCL',   'Course Steward',       'mredmond',  '2025-04-15'],
    ['MENTAL-FIRST', 'Course Steward',       'rsingh',    '2025-05-20'],
    ['MENTAL-FIRST', 'Developer',            'bfischer',  '2025-05-20'],
    ['ERGO-BASICS',  'Course Steward',       'rsingh',    '2025-05-20'],
    ['SAFETY-COMM',  'Course Steward',       'snavarro',  '2025-06-10'],
    ['RESILIENCE',   'Course Steward',       'kfairley',  '2025-07-15'],
    ['LR-FOUND',     'Course Steward',       'obenoit',   '2025-01-25'],
    ['LR-FOUND',     'Developer',            'dtheriault','2025-01-25'],
    ['COLLECTIVE-AG','Course Steward',       'obenoit',   '2025-01-25'],
    ['PERF-CONV',    'Course Steward',       'pnguyen',   '2025-08-10'],
    ['HIRING-101',   'Course Steward',       'pnguyen',   '2025-08-10'],
    ['CX-FRONTLINE', 'Course Steward',       'mredmond',  '2025-02-15'],
    ['CX-FRONTLINE', 'Developer',            'rpatel',    '2025-02-15'],
    ['DIFFICULT-CONV','Course Steward',      'mredmond',  '2025-02-15'],
    ['PLAIN-LANG',   'Course Steward',       'agraham',   '2025-09-05'],
    ['PRESENT-SKILLS','Course Steward',      'dtheriault','2025-09-05'],
    ['LEAD-NOW',     'Course Steward',       'wtakahashi','2025-01-30'],
    ['LEAD-NOW',     'Developer',            'dtheriault','2025-01-30'],
    ['EXEC-PRESENCE','Course Steward',       'lchandra',  '2025-03-20'],
    ['STRAT-THINK',  'Course Steward',       'lchandra',  '2025-03-20'],
    ['CONFLICT-INT', 'Course Steward',       'tnielsen',  '2025-04-25'],
    ['ONBOARD-BUDDY','Course Steward',       'rsingh',    '2025-10-01'],
    ['ONBOARD-BUDDY','Developer',            'gosei',     '2025-10-01'],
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
// Course classification: completion model, hosting platforms, technologies.
// Every Active course gets all four axes filled (topic/audience/delivery are
// set on the course rows above); Requested courses stay 'undefined' since
// they have not been built yet.
// -------------------------------------------------------------------------
// Facilitated deliveries (Blended, Classroom, Webinar) complete by attendance.
$db->exec("UPDATE courses SET completion_model = 'cohort' WHERE status = 'Active' AND delivery_method_id IN (1, 3, 5)");
// Self-paced eLearning defaults to simple self-certification...
$db->exec("UPDATE courses SET completion_model = 'simple' WHERE status = 'Active' AND delivery_method_id = 6");
// ...except courses with assessment requirements (quiz/SCORM/H5P).
$advancedCourses = "'DEI-ESS','IM-117','ETHICS-101','CYBER-AWARE','PRIV-101','FIN-CORE','CONFLICT-INT','COLLECTIVE-AG','RECORDS-101'";
$db->exec("UPDATE courses SET completion_model = 'advanced' WHERE course_id IN ($advancedCourses)");
// Public reference content: curated pathways and the open-access course.
$db->exec("UPDATE courses SET completion_model = 'resource' WHERE course_id IN ('AR-PATHWAY', 'OA-TEST')");

$hostingAssignments = [
    'moodle'       => ['DEI-ESS', 'IM-117', 'ETHICS-101', 'CYBER-AWARE', 'PRIV-101', 'RECORDS-101', 'IM-201', 'FIN-CORE',
                       'EXPENSE-101', 'CONFLICT-INT', 'COLLECTIVE-AG', 'INDIG-CULT', 'GBA-PLUS', 'HIRING-101',
                       'ERGO-BASICS', 'PM-100', 'PROC-101', 'DATA-LIT', 'BN-WRITE', 'PLAIN-LANG'],
    'website'      => ['DIGITAL-101', 'AR-PATHWAY', 'WELCOME-BCPS', 'FCON', 'ISW', 'LEAN-TEAM', 'LEAN-ORG', 'PM-200',
                       'DEI-FOUND', 'HOIL-COHORT', 'EI-HEALTH', 'RETIRE-TRANS', 'PECSF-101', 'COACH-INTRO',
                       'RESPECTFUL-WP', 'SERVICE-DESIGN', 'CHANGE-MGMT', 'RECON-ACTION', 'POLICY-201', 'LEAD-NOW',
                       'STRAT-THINK', 'CABINET-SUB', 'CONTRACT-MGMT', 'PM-300', 'MENTAL-FIRST', 'LR-FOUND',
                       'CX-FRONTLINE', 'PRESENT-SKILLS', 'EXEC-PRESENCE', 'IDEA-LAB', 'FIN-BUDGET', 'UNDRIP-101',
                       'ACCESS-SERV', 'TRANS-INCL', 'SAFETY-COMM', 'RESILIENCE', 'PERF-CONV', 'DIFFICULT-CONV',
                       'MS-TEAMS-ADV', 'ONBOARD-BUDDY'],
    'github-pages' => ['OA-TEST', 'AGILE-INTRO', 'IDEA-LAB', 'DATA-LIT', 'SERVICE-DESIGN'],
];
$insertHosting = $db->prepare("
    INSERT OR IGNORE INTO courses_hosting_platforms (course_id, hosting_platform_id)
    SELECT c.course_id, hp.id FROM courses c, hosting_platforms hp WHERE c.course_id = ? AND hp.slug = ?
");
foreach ($hostingAssignments as $slug => $courseIds) {
    foreach ($courseIds as $cid) {
        $insertHosting->execute([$cid, $slug]);
    }
}

$technologyAssignments = [
    'h5p'       => ['DEI-ESS', 'INDIG-CULT', 'GBA-PLUS', 'ONBOARD-BUDDY', 'WELCOME-BCPS', 'DIGITAL-101'],
    'storyline' => ['IM-117', 'PRIV-101', 'FIN-CORE', 'COLLECTIVE-AG'],
    'rise'      => ['CYBER-AWARE', 'ETHICS-101', 'ERGO-BASICS', 'PLAIN-LANG', 'EXPENSE-101', 'HIRING-101', 'BN-WRITE'],
    'scorm'     => ['IM-117', 'RECORDS-101', 'CONFLICT-INT', 'PM-100', 'PROC-101', 'IM-201'],
    'custom-js' => ['DIGITAL-101', 'DATA-LIT', 'OA-TEST', 'AR-PATHWAY'],
];
$insertTech = $db->prepare("
    INSERT OR IGNORE INTO courses_course_technologies (course_id, course_technology_id)
    SELECT c.course_id, ct.id FROM courses c, course_technologies ct WHERE c.course_id = ? AND ct.slug = ?
");
foreach ($technologyAssignments as $slug => $courseIds) {
    foreach ($courseIds as $cid) {
        $insertTech->execute([$cid, $slug]);
    }
}
echo "  Classified courses: completion models, hosting platforms, technologies\n";

// -------------------------------------------------------------------------
// Learning outcomes — shared taxonomy attached to flagship courses
// -------------------------------------------------------------------------
$learningOutcomes = [
    'FCON'         => ['Hold conversations that surface real issues', 'Give feedback that strengthens working relationships', 'Confront tough topics without damaging trust'],
    'DEI-FOUND'    => ['Model inclusive leadership behaviours', 'Identify systemic barriers in programs and services'],
    'PM-200'       => ['Build a realistic project schedule', 'Manage project risks proactively', 'Report project status decision-makers can act on'],
    'LEAD-NOW'     => ['Run effective one-on-ones', 'Set clear expectations with a new team', 'Delegate work at the right level'],
    'PRIV-101'     => ['Apply FOIPPA collection and disclosure rules', 'Recognize and report privacy breaches'],
    'CX-FRONTLINE' => ['De-escalate tense service interactions', 'Resolve requests accurately on first contact'],
    'MENTAL-FIRST' => ['Recognize signs of mental health crisis', 'Connect colleagues to appropriate supports'],
    'BN-WRITE'     => ['Write briefing notes that lead with the decision', 'Support recommendations with defensible evidence'],
    'DATA-LIT'     => ['Read dashboards critically', 'Ask the right questions of your data'],
];
$insertOutcome = $db->prepare("INSERT OR IGNORE INTO learning_outcomes (name) VALUES (?)");
$linkOutcome = $db->prepare("
    INSERT OR IGNORE INTO courses_learning_outcomes (course_id, learning_outcome_id, display_order)
    SELECT ?, id, ? FROM learning_outcomes WHERE name = ?
");
$outcomeCount = 0;
foreach ($learningOutcomes as $cid => $outcomes) {
    foreach ($outcomes as $i => $outcome) {
        $insertOutcome->execute([$outcome]);
        $linkOutcome->execute([$cid, $i * 10, $outcome]);
        $outcomeCount++;
    }
}
echo "  Created $outcomeCount learning outcomes across " . count($learningOutcomes) . " courses\n";

// -------------------------------------------------------------------------
// Course relationships — prerequisites (directional) and series (symmetric,
// stored pairwise in both directions)
// -------------------------------------------------------------------------
$prereqId = (int)$db->query("SELECT id FROM relationship_types WHERE slug = 'prerequisite'")->fetchColumn();
$seriesId = (int)$db->query("SELECT id FROM relationship_types WHERE slug = 'series'")->fetchColumn();
$insertRelated = $db->prepare("INSERT OR IGNORE INTO courses_related_courses (course_id, related_course_id, relationship_type_id) VALUES (?, ?, ?)");
// (course, its prerequisite)
foreach ([['PM-200', 'PM-100'], ['PM-300', 'PM-200'], ['LEAN-ORG', 'LEAN-TEAM'], ['IM-201', 'IM-117'], ['EXEC-PRESENCE', 'LEAD-NOW']] as $pair) {
    $insertRelated->execute([$pair[0], $pair[1], $prereqId]);
}
// Series pairs, both directions
foreach ([['PM-100', 'PM-200'], ['PM-100', 'PM-300'], ['PM-200', 'PM-300'], ['LEAN-TEAM', 'LEAN-ORG'], ['DEI-ESS', 'DEI-FOUND']] as $pair) {
    $insertRelated->execute([$pair[0], $pair[1], $seriesId]);
    $insertRelated->execute([$pair[1], $pair[0], $seriesId]);
}
echo "  Created course relationships (prerequisites + series)\n";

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

    // Upcoming (next ~10 weeks)
    ['CLS-011', 'Active',    'MENTAL-FIRST',  'Mental Health First Aid',                        date('Y-m-d', strtotime('+3 days')),  date('Y-m-d', strtotime('+4 days')),  1, 'Victoria Conference Centre',  'Victoria',      8, 20, 17, 'rsantos'],
    ['CLS-012', 'Active',    'CABINET-SUB',   'Cabinet and Treasury Board Submissions',         date('Y-m-d', strtotime('+5 days')),  date('Y-m-d', strtotime('+5 days')),  8, 'Selkirk Waterfront Boardroom','Victoria',      8, 20, 14, 'dchow'],
    ['CLS-013', 'Active',    'PERF-CONV',     'Performance Conversations',                      date('Y-m-d', strtotime('+7 days')),  date('Y-m-d', strtotime('+7 days')),  null, null, null,                                  12, 40, 31, 'rsantos'],
    ['CLS-014', 'Active',    'CX-FRONTLINE',  'Front-Line Service Excellence',                  date('Y-m-d', strtotime('+9 days')),  date('Y-m-d', strtotime('+9 days')),  7, 'Surrey Provincial Office',    'Surrey',       10, 25, 19, 'kboyko'],
    ['CLS-015', 'Active',    'UNDRIP-101',    'UNDRIP and the Declaration Act',                 date('Y-m-d', strtotime('+11 days')), date('Y-m-d', strtotime('+11 days')), null, null, null,                                  15, 60, 42, 'lcooper'],
    ['CLS-016', 'Active',    'LEAD-NOW',      'Leading Now: Foundations for New Supervisors',   date('Y-m-d', strtotime('+16 days')), date('Y-m-d', strtotime('+17 days')), 2, 'Vancouver Learning Centre',   'Vancouver',    10, 24, 20, 'mhoskins fmartin'],
    ['CLS-017', 'Active',    'DIFFICULT-CONV','Navigating Difficult Interactions',              date('Y-m-d', strtotime('+18 days')), date('Y-m-d', strtotime('+18 days')), null, null, null,                                  12, 50, 35, 'abrown'],
    ['CLS-018', 'Active',    'PM-300',        'PM 300: Leading Complex Projects',               date('Y-m-d', strtotime('+23 days')), date('Y-m-d', strtotime('+24 days')), 6, 'Kelowna Training Centre',     'Kelowna',      10, 20, 12, 'lcooper'],
    ['CLS-019', 'Active',    'SAFETY-COMM',   'Joint Health and Safety Committees',             date('Y-m-d', strtotime('+26 days')), date('Y-m-d', strtotime('+26 days')), null, null, null,                                  10, 40, 22, 'kboyko'],
    ['CLS-020', 'Active',    'PRESENT-SKILLS','Presenting with Confidence',                     date('Y-m-d', strtotime('+31 days')), date('Y-m-d', strtotime('+31 days')), 5, 'Prince George Learning Hub',  'Prince George', 8, 16,  9, 'dchow'],
    ['CLS-021', 'Active',    'FIN-BUDGET',    'Budgeting and Forecasting Fundamentals',         date('Y-m-d', strtotime('+35 days')), date('Y-m-d', strtotime('+35 days')), null, null, null,                                  12, 40, 18, 'rsantos'],
    ['CLS-022', 'Active',    'MS-TEAMS-ADV',  'Collaborating with Microsoft Teams',             date('Y-m-d', strtotime('+38 days')), date('Y-m-d', strtotime('+38 days')), null, null, null,                                  15, 80, 64, 'abrown'],
    ['CLS-023', 'Active',    'EXEC-PRESENCE', 'Executive Presence and Influence',               date('Y-m-d', strtotime('+42 days')), date('Y-m-d', strtotime('+43 days')), 1, 'Victoria Conference Centre',  'Victoria',      6, 14, 11, 'fmartin'],
    ['CLS-024', 'Active',    'RECON-ACTION',  'Reconciliation in Action',                       date('Y-m-d', strtotime('+49 days')), date('Y-m-d', strtotime('+49 days')), 2, 'Vancouver Learning Centre',   'Vancouver',    10, 24, 16, 'rsantos'],
    ['CLS-025', 'Active',    'IDEA-LAB',      'Innovation Lab: From Idea to Pilot',             date('Y-m-d', strtotime('+56 days')), date('Y-m-d', strtotime('+57 days')), 8, 'Selkirk Waterfront Boardroom','Victoria',      8, 16,  6, 'dchow gosei'],
    ['CLS-026', 'Pending',   'AGILE-INTRO',   'Agile Ways of Working',                          date('Y-m-d', strtotime('+63 days')), date('Y-m-d', strtotime('+63 days')), null, null, null,                                  12, 60,  0, ''],
    ['CLS-027', 'Cancelled', 'VENDOR-REL',    'Working with Vendors',                           date('Y-m-d', strtotime('+20 days')), date('Y-m-d', strtotime('+20 days')), null, null, null,                                  10, 40,  3, 'kboyko'],

    // Past 12 months (feeds the dashboard facilitation leaderboards and chart)
    ['CLS-028', 'Closed',    'LEAD-NOW',      'Leading Now: Foundations for New Supervisors',   date('Y-m-d', strtotime('-14 days')), date('Y-m-d', strtotime('-13 days')), 1, 'Victoria Conference Centre',  'Victoria',     10, 24, 23, 'mhoskins'],
    ['CLS-029', 'Closed',    'CX-FRONTLINE',  'Front-Line Service Excellence',                  date('Y-m-d', strtotime('-21 days')), date('Y-m-d', strtotime('-21 days')), 7, 'Surrey Provincial Office',    'Surrey',       10, 25, 24, 'kboyko'],
    ['CLS-030', 'Closed',    'MENTAL-FIRST',  'Mental Health First Aid',                        date('Y-m-d', strtotime('-28 days')), date('Y-m-d', strtotime('-27 days')), 2, 'Vancouver Learning Centre',   'Vancouver',     8, 20, 20, 'rsantos'],
    ['CLS-031', 'Closed',    'PERF-CONV',     'Performance Conversations',                      date('Y-m-d', strtotime('-35 days')), date('Y-m-d', strtotime('-35 days')), null, null, null,                                  12, 40, 38, 'rsantos'],
    ['CLS-032', 'Closed',    'UNDRIP-101',    'UNDRIP and the Declaration Act',                 date('Y-m-d', strtotime('-45 days')), date('Y-m-d', strtotime('-45 days')), null, null, null,                                  15, 60, 55, 'lcooper'],
    ['CLS-033', 'Closed',    'FCON',          'Fierce Conversations',                           date('Y-m-d', strtotime('-60 days')), date('Y-m-d', strtotime('-60 days')), 3, 'Kamloops Training Room',      'Kamloops',     10, 25, 21, 'mhoskins'],
    ['CLS-034', 'Closed',    'DIFFICULT-CONV','Navigating Difficult Interactions',              date('Y-m-d', strtotime('-75 days')), date('Y-m-d', strtotime('-75 days')), null, null, null,                                  12, 50, 47, 'abrown'],
    ['CLS-035', 'Closed',    'ISW',           'Instructional Skills Workshop',                  date('Y-m-d', strtotime('-100 days')), date('Y-m-d', strtotime('-97 days')), 2, 'Vancouver Learning Centre',  'Vancouver',     8, 16, 15, 'mhoskins abrown'],
    ['CLS-036', 'Closed',    'PM-300',        'PM 300: Leading Complex Projects',               date('Y-m-d', strtotime('-120 days')), date('Y-m-d', strtotime('-119 days')), 1, 'Victoria Conference Centre','Victoria',     10, 20, 18, 'lcooper'],
    ['CLS-037', 'Closed',    'EXEC-PRESENCE', 'Executive Presence and Influence',               date('Y-m-d', strtotime('-140 days')), date('Y-m-d', strtotime('-139 days')), 8, 'Selkirk Waterfront Boardroom','Victoria',    6, 14, 13, 'fmartin'],
    ['CLS-038', 'Closed',    'CONTRACT-MGMT', 'Contract Management Essentials',                 date('Y-m-d', strtotime('-160 days')), date('Y-m-d', strtotime('-160 days')), 6, 'Kelowna Training Centre',  'Kelowna',      10, 24, 22, 'dchow'],
    ['CLS-039', 'Closed',    'LEAN-TEAM',     'Lean Daily Management - My Team',                date('Y-m-d', strtotime('-180 days')), date('Y-m-d', strtotime('-180 days')), 3, 'Kamloops Training Room',   'Kamloops',     10, 20, 19, 'abrown'],
    ['CLS-040', 'Closed',    'RESPECTFUL-WP', 'Building Respectful Workplaces',                 date('Y-m-d', strtotime('-200 days')), date('Y-m-d', strtotime('-200 days')), null, null, null,                                 15, 35, 33, 'mhoskins'],
    ['CLS-041', 'Closed',    'CABINET-SUB',   'Cabinet and Treasury Board Submissions',         date('Y-m-d', strtotime('-220 days')), date('Y-m-d', strtotime('-220 days')), 8, 'Selkirk Waterfront Boardroom','Victoria',    8, 20, 18, 'dchow'],
    ['CLS-042', 'Closed',    'WELCOME-BCPS',  'Welcome to the BC Public Service Webinar',       date('Y-m-d', strtotime('-240 days')), date('Y-m-d', strtotime('-240 days')), null, null, null,                                 20, 100, 88, 'abrown kboyko'],
    ['CLS-043', 'Closed',    'PM-200',        'PM 200: Applied Project Management',             date('Y-m-d', strtotime('-260 days')), date('Y-m-d', strtotime('-259 days')), 2, 'Vancouver Learning Centre','Vancouver',    12, 24, 21, 'lcooper'],
    ['CLS-044', 'Closed',    'SERVICE-DESIGN','Service Design Fundamentals',                    date('Y-m-d', strtotime('-280 days')), date('Y-m-d', strtotime('-279 days')), 1, 'Victoria Conference Centre','Victoria',    10, 24, 17, 'gosei'],
    ['CLS-045', 'Closed',    'FCON',          'Fierce Conversations',                           date('Y-m-d', strtotime('-300 days')), date('Y-m-d', strtotime('-300 days')), 5, 'Prince George Learning Hub','Prince George',10, 25, 16, 'mhoskins'],
    ['CLS-046', 'Closed',    'MENTAL-FIRST',  'Mental Health First Aid',                        date('Y-m-d', strtotime('-320 days')), date('Y-m-d', strtotime('-319 days')), 4, 'Nanaimo Provincial Building','Nanaimo',      8, 20, 18, 'rsantos'],
    ['CLS-047', 'Closed',    'ISW',           'Instructional Skills Workshop',                  date('Y-m-d', strtotime('-340 days')), date('Y-m-d', strtotime('-337 days')), 1, 'Victoria Conference Centre','Victoria',      8, 16, 14, 'mhoskins lcooper'],
    // Older than 12 months (falls outside the leaderboard window by design)
    ['CLS-048', 'Closed',    'PM-200',        'PM 200: Applied Project Management',             date('Y-m-d', strtotime('-400 days')), date('Y-m-d', strtotime('-399 days')), 2, 'Vancouver Learning Centre','Vancouver',    12, 24, 20, 'lcooper'],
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

$moreChanges = [
    // [changeid, courseid, category, description, scope, progress, created_by, days_ago, assign_to, urgent]
    ['CHG-TEST-004', 'PRIV-101',      'Content Update',                 'Refresh module 2 to cover the 2026 FOIPPA amendments, including the new breach notification thresholds.', 'Major',    'In Progress',      'hmarshall', 14, 'jmoreau',  1],
    ['CHG-TEST-005', 'CYBER-AWARE',   'Content Update',                 'Add a section on QR-code phishing; several recent incidents involved this vector.',                      'Moderate', 'Not Started',      'tkessler',  10, null,       0],
    ['CHG-TEST-006', 'WELCOME-BCPS',  'Course Info Change',             'Update the audience description to mention the new hybrid-work onboarding stream.',                      'Minor',    'Ready to Publish', 'agraham',   21, 'mredmond', 0],
    ['CHG-TEST-007', 'PM-100',        'Course Delivery Method Update',  'Convert from pure eLearning to blended: add a monthly live Q&A session with a project coach.',           'Unknown',  'In Review',        'bfischer',  30, 'dtheriault', 0],
    ['CHG-TEST-008', 'VENDOR-REL',    'Open Course',                    'Requests keep coming in for vendor relationship content; propose reactivating with refreshed materials.', 'Moderate', 'Not Started',      'aturner',    5, null,       0],
    ['CHG-TEST-009', 'PECSF-101',     'Close Course',                   'Campaign training now delivered by regional coordinators; retire the central course.',                    'Minor',    'In Review',        'snavarro',  45, 'hmarshall', 0],
    ['CHG-TEST-010', 'ERGO-BASICS',   'Content Update',                 'Replace the desk-setup video: current one references equipment no longer on standing offer.',            'Minor',    'Closed',           'rsingh',    90, 'rpatel',   0],
];
$insertChange = $db->prepare("
    INSERT INTO courses_changes (changeid, courseid, category, description, scope, progress, created_by_id, date_created, assign_to_id, urgent)
    VALUES (?, ?, ?, ?, ?, ?,
        (SELECT id FROM people WHERE idir = ? COLLATE NOCASE), ?,
        (SELECT id FROM people WHERE idir = ? COLLATE NOCASE), ?)
");
foreach ($moreChanges as $chg) {
    $insertChange->execute([$chg[0], $chg[1], $chg[2], $chg[3], $chg[4], $chg[5], $chg[6], $now - 86400 * $chg[7], $chg[8], $chg[9]]);
}

// Comments and timeline
$db->exec("INSERT INTO courses_changes_comments (changeid, comment, created_by_id, created_at) VALUES ('CHG-TEST-001', 'Initial review completed. Waiting for SME feedback on the updated guidelines.', (SELECT id FROM people WHERE idir = 'agraham'), $now)");
$db->exec("INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by_id, changed_at) VALUES ('CHG-TEST-001', 'progress', 'Not Started', 'In Progress', (SELECT id FROM people WHERE idir = 'mredmond'), $now)");
$db->exec("INSERT INTO courses_changes_comments (changeid, comment, created_by_id, created_at) VALUES ('CHG-TEST-004', 'Legal services confirmed the amendment interpretation; drafting can start.', (SELECT id FROM people WHERE idir = 'hmarshall'), " . ($now - 86400 * 7) . ")");
$db->exec("INSERT INTO courses_changes_comments (changeid, comment, created_by_id, created_at) VALUES ('CHG-TEST-004', 'Storyboard for the new module section is in review.', (SELECT id FROM people WHERE idir = 'jmoreau'), " . ($now - 86400 * 2) . ")");
$db->exec("INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by_id, changed_at) VALUES ('CHG-TEST-004', 'progress', 'Not Started', 'In Progress', (SELECT id FROM people WHERE idir = 'jmoreau'), " . ($now - 86400 * 7) . ")");
$db->exec("INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by_id, changed_at) VALUES ('CHG-TEST-010', 'progress', 'In Progress', 'Closed', (SELECT id FROM people WHERE idir = 'rpatel'), " . ($now - 86400 * 30) . ")");
echo "  Created change request categories and " . (3 + count($moreChanges)) . " sample requests\n";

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

// Two more courses with scheduling configs and term-4 sessions so the term
// grid, frequencies page, and course scheduling tabs have variety.
$weeklyId = (int)$db->query("SELECT id FROM scheduling_frequencies WHERE slug='weekly'")->fetchColumn();
$biweeklyId = (int)$db->query("SELECT id FROM scheduling_frequencies WHERE slug='biweekly'")->fetchColumn();
$moreCscStmt = $db->prepare("
    INSERT INTO course_scheduling_config
        (course_id, frequency_id, webinar_platform, tech_support, facilitator_signup, updated_at)
    VALUES (?, ?, ?, ?, ?, datetime('now','localtime'))
");
$moreCscStmt->execute(['LEAN-TEAM', $weeklyId, 'Teams', 'Tech support for the first session of each series.', 'Assigned by the Lean program office.']);
$moreCscStmt->execute(['WELCOME-BCPS', $biweeklyId, 'Zoom', 'Always: sessions regularly exceed 80 participants.', 'Rotating roster maintained by the onboarding team.']);
$schedMore = $db->prepare("
    INSERT INTO scheduling_classes
        (id, term_id, course_id, start_date, start_time, end_time, time_slot,
         delivery_method, platform, min_enroll, max_enroll, series_id, created_by)
    VALUES (?, 4, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'mhoskins')
");
$schedMore->execute([5, 'LEAN-TEAM',    '2026-05-20', '10:00', '12:00', 1, 'Webinar', 'Teams', 10, 20, 'SER-TEST-002']);
$schedMore->execute([6, 'LEAN-TEAM',    '2026-05-27', '10:00', '12:00', 1, 'Webinar', 'Teams', 10, 20, 'SER-TEST-002']);
$schedMore->execute([7, 'WELCOME-BCPS', '2026-06-04', '09:00', '11:00', 1, 'Webinar', 'Zoom', 20, 100, null]);
$schedMore->execute([8, 'WELCOME-BCPS', '2026-06-18', '09:00', '11:00', 1, 'Webinar', 'Zoom', 20, 100, null]);
$schedMore->execute([9, 'WELCOME-BCPS', '2026-07-02', '09:00', '11:00', 1, 'Webinar', 'Zoom', 20, 100, null]);
echo "  Created 9 scheduling classes (2 series + standalones) across 3 configured courses\n";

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
// Activity feed (#581)
// =========================================================================
// The audit triggers stamp rows with SQLite's datetime('now', 'localtime'),
// which follows the OS zone: UTC on the CI runners, hours ahead of the PHP
// (America/Vancouver) "now" that ends the feed's window. Left alone, CI would
// audit an empty feed and a laptop a full one. Every seeded row is restamped
// from PHP's clock instead.
//
// The seed's own rows become an import 30 days ago: outside the default
// 14-day window, inside ?days=90, where its long posts and the pagination get
// audited. The recent activity is real writes made as seeded people (and one
// ELM sync), so its rows have exactly the shape the triggers produce.
echo "\nSeeding activity feed...\n";
$seedRowsUpTo = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();
$db->prepare('UPDATE audit_log SET created_at = ? WHERE id <= ?')
    ->execute([date('Y-m-d H:i:s', $now - 30 * 86400), $seedRowsUpTo]);

// Runs $writes as $actor, then dates the audit rows they made $ago seconds
// before now, one second apart in the order they were written.
$asActor = function (string $actor, int $ago, callable $writes) use ($db, $now, &$auditActor, &$auditIp): void {
    $from = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();
    $auditActor = $actor;
    $auditIp = str_contains($actor, 'sync') ? 'cli' : '127.0.0.1';
    $writes($db);
    $auditActor = 'cli';
    $auditIp = 'cli';
    $db->prepare("UPDATE audit_log SET created_at = strftime('%Y-%m-%d %H:%M:%S', ?, '+' || (id - ?) || ' seconds') WHERE id > ?")
        ->execute([date('Y-m-d H:i:s', $now - $ago), $from, $from]);
};
$personId = fn (string $idir): string => "(SELECT id FROM people WHERE IDIR = '$idir' COLLATE NOCASE)";
$hour = 3600;
$day = 86400;

// An automated post, with the sync icon.
$asActor('elm-enrolment-sync', 40 * 60, function (PDO $db): void {
    $db->exec("UPDATE classes SET enrolled = enrolled + 1 WHERE class_id IN ('CLS-011', 'CLS-012', 'CLS-014', 'CLS-020')");
});
// One person, one course: a note plus a link-table row, which the audit log
// files under entity_type 'courses'.
$asActor('mhoskins', 2 * $hour, function (PDO $db) use ($personId, $now, $hour): void {
    $db->prepare("INSERT INTO courses_notes (course_id, note, created_by_id, created_at) VALUES ('FCON', ?, {$personId('mhoskins')}, ?)")
        ->execute(['Facilitator guide updated for the spring intake; slides follow next week.', date('Y-m-d H:i:s', $now - 2 * $hour)]);
    $db->exec("INSERT INTO courses_hosting_platforms (course_id, hosting_platform_id) VALUES ('FCON', 3)");
});
// Several records of one kind in one session: a grouped post with details.
$asActor('dtheriault', 26 * $hour, function (PDO $db): void {
    $db->exec("UPDATE classes SET max_enroll = max_enroll + 4 WHERE class_id IN ('CLS-013', 'CLS-016', 'CLS-020')");
});
$asActor('tkessler', 3 * $day, function (PDO $db) use ($personId): void {
    $db->exec("UPDATE courses_changes SET assign_to_id = {$personId('rpatel')}, progress = 'In Progress' WHERE changeid = 'CHG-TEST-002'");
});
$asActor('kboyko', 5 * $day, function (PDO $db) use ($personId, $now, $day): void {
    $at = $now - 5 * $day;
    $db->prepare("INSERT INTO classes_notes (id, class_id, date, noted_by_person_id, note) VALUES (?, 'CLS-014', ?, {$personId('kboyko')}, ?)")
        ->execute(['kboyko-' . date('Ymd-His', $at), date('Y-m-d H:i:s', $at), 'Room booked for the full day; catering confirmed.']);
});
// A deleted record has no page to link to, so its name renders as plain text.
$asActor('jmoreau', 6 * $day, function (PDO $db): void {
    $db->exec("DELETE FROM classes_people WHERE class_id = 'CLS-027'");
    $db->exec("DELETE FROM classes WHERE class_id = 'CLS-027'");
});
$asActor('obenoit', 9 * $day, function (PDO $db): void {
    $db->exec("DELETE FROM courses_learning_outcomes WHERE rowid = (SELECT MIN(rowid) FROM courses_learning_outcomes WHERE course_id = 'CX-FRONTLINE')");
});
$activityRows = (int)$db->query('SELECT COUNT(*) FROM audit_log WHERE id > ' . $seedRowsUpTo)->fetchColumn();
echo "  Restamped $seedRowsUpTo seed audit rows to 30 days ago; added $activityRows rows of recent activity\n";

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

// A second batch with per-row dates so the modified/accessed year summary
// tables show a realistic spread instead of a single year.
$datedFiles = [
    // [full_path, directory, name, ext, size, created, modified, accessed, root_folder, junk, dead_tech]
    ['E:\\Learning\\pm-essentials\\index.html',           'E:\\Learning\\pm-essentials',        'index.html',        '.html', 14000,    '2021-03-10 09:00:00', '2023-05-12 11:00:00', '2026-05-01 08:00:00', 'pm-essentials',      0, 0],
    ['E:\\Learning\\pm-essentials\\workbook.docx',        'E:\\Learning\\pm-essentials',        'workbook.docx',     '.docx', 480000,   '2021-03-10 09:00:00', '2024-01-18 10:15:00', '2026-04-20 13:00:00', 'pm-essentials',      0, 0],
    ['E:\\Learning\\pm-essentials\\slides.pptx',          'E:\\Learning\\pm-essentials',        'slides.pptx',       '.pptx', 3100000,  '2021-03-10 09:00:00', '2025-02-04 15:30:00', '2026-03-11 10:00:00', 'pm-essentials',      0, 0],
    ['E:\\Learning\\privacy-foippa\\module1.html',        'E:\\Learning\\privacy-foippa',       'module1.html',      '.html', 26000,    '2019-08-22 14:00:00', '2022-11-30 09:45:00', '2025-12-02 14:00:00', 'privacy-foippa',     0, 0],
    ['E:\\Learning\\privacy-foippa\\module2.html',        'E:\\Learning\\privacy-foippa',       'module2.html',      '.html', 24000,    '2019-08-22 14:00:00', '2022-11-30 09:45:00', '2025-12-02 14:05:00', 'privacy-foippa',     0, 0],
    ['E:\\Learning\\privacy-foippa\\quiz.js',             'E:\\Learning\\privacy-foippa',       'quiz.js',           '.js',   9000,     '2019-08-22 14:00:00', '2021-06-14 16:20:00', '2024-08-19 11:00:00', 'privacy-foippa',     0, 0],
    ['E:\\Learning\\cyber-awareness\\scorm\\imsmanifest.xml', 'E:\\Learning\\cyber-awareness\\scorm', 'imsmanifest.xml', '.xml', 5200,  '2024-02-01 08:30:00', '2025-09-15 10:00:00', '2026-06-25 09:30:00', 'cyber-awareness',    0, 0],
    ['E:\\Learning\\cyber-awareness\\scorm\\story.html',  'E:\\Learning\\cyber-awareness\\scorm','story.html',       '.html', 41000,    '2024-02-01 08:30:00', '2025-09-15 10:00:00', '2026-06-25 09:31:00', 'cyber-awareness',    0, 0],
    ['E:\\Learning\\cyber-awareness\\scorm\\data.zip',    'E:\\Learning\\cyber-awareness\\scorm','data.zip',         '.zip',  18500000, '2024-02-01 08:30:00', '2025-09-15 10:00:00', '2026-06-25 09:32:00', 'cyber-awareness',    0, 0],
    ['E:\\Learning\\leading-now\\facilitator-guide.pdf',  'E:\\Learning\\leading-now',          'facilitator-guide.pdf', '.pdf', 2200000, '2022-05-09 10:00:00', '2026-01-22 14:00:00', '2026-07-01 08:45:00', 'leading-now',     0, 0],
    ['E:\\Learning\\leading-now\\participant-guide.pdf',  'E:\\Learning\\leading-now',          'participant-guide.pdf', '.pdf', 1900000, '2022-05-09 10:00:00', '2026-01-22 14:05:00', '2026-07-01 08:46:00', 'leading-now',     0, 0],
    ['E:\\Learning\\leading-now\\intro-video.mp4',        'E:\\Learning\\leading-now',          'intro-video.mp4',   '.mp4',  95000000, '2022-05-09 10:00:00', '2022-05-09 10:00:00', '2023-02-14 09:00:00', 'leading-now',        0, 0],
    ['E:\\Learning\\gba-plus\\course.html',               'E:\\Learning\\gba-plus',             'course.html',       '.html', 31000,    '2020-10-05 13:00:00', '2024-06-30 11:30:00', '2026-02-18 15:00:00', 'gba-plus',           0, 0],
    ['E:\\Learning\\gba-plus\\styles.css',                'E:\\Learning\\gba-plus',             'styles.css',        '.css',  6800,     '2020-10-05 13:00:00', '2024-06-30 11:30:00', '2026-02-18 15:00:00', 'gba-plus',           0, 0],
    ['E:\\Learning\\legacy-orientation\\intro.swf',       'E:\\Learning\\legacy-orientation',   'intro.swf',         '.swf',  5400000,  '2009-04-16 09:00:00', '2011-08-23 14:00:00', '2017-03-30 10:00:00', 'legacy-orientation', 0, 1],
    ['E:\\Learning\\legacy-orientation\\menu.swf',        'E:\\Learning\\legacy-orientation',   'menu.swf',          '.swf',  2100000,  '2009-04-16 09:00:00', '2011-08-23 14:00:00', '2017-03-30 10:01:00', 'legacy-orientation', 0, 1],
    ['E:\\Learning\\legacy-orientation\\player.exe',      'E:\\Learning\\legacy-orientation',   'player.exe',        '.exe',  8900000,  '2009-04-16 09:00:00', '2009-04-16 09:00:00', '2015-11-02 08:00:00', 'legacy-orientation', 0, 1],
    ['E:\\Learning\\legacy-orientation\\Thumbs.db',       'E:\\Learning\\legacy-orientation',   'Thumbs.db',         '.db',   12000,    '2009-04-16 09:00:00', '2012-01-05 09:00:00', '2012-01-05 09:00:00', 'legacy-orientation', 1, 0],
    ['E:\\Learning\\records-mgmt\\course.html',           'E:\\Learning\\records-mgmt',         'course.html',       '.html', 29000,    '2018-01-29 11:00:00', '2020-04-17 13:20:00', '2024-10-08 14:00:00', 'records-mgmt',       0, 0],
    ['E:\\Learning\\records-mgmt\\schedule-poster.pdf',   'E:\\Learning\\records-mgmt',         'schedule-poster.pdf', '.pdf', 850000,  '2018-01-29 11:00:00', '2018-01-29 11:00:00', '2019-06-12 10:00:00', 'records-mgmt',       0, 0],
    ['E:\\Learning\\records-mgmt\\.DS_Store',             'E:\\Learning\\records-mgmt',         '.DS_Store',         '',      6148,     '2018-01-29 11:00:00', '2018-01-29 11:00:00', '2018-01-29 11:00:00', 'records-mgmt',       1, 0],
    ['E:\\Learning\\frontline-cx\\scenarios.pptx',        'E:\\Learning\\frontline-cx',         'scenarios.pptx',    '.pptx', 4200000,  '2023-09-11 10:00:00', '2026-03-05 09:15:00', '2026-06-30 16:00:00', 'frontline-cx',       0, 0],
    ['E:\\Learning\\frontline-cx\\role-play-cards.pdf',   'E:\\Learning\\frontline-cx',         'role-play-cards.pdf', '.pdf', 620000,  '2023-09-11 10:00:00', '2026-03-05 09:15:00', '2026-06-30 16:01:00', 'frontline-cx',       0, 0],
    ['E:\\Learning\\indigenous-cultural-safety\\module1.html', 'E:\\Learning\\indigenous-cultural-safety', 'module1.html', '.html', 33000, '2021-11-15 09:00:00', '2025-06-20 10:40:00', '2026-07-02 11:00:00', 'indigenous-cultural-safety', 0, 0],
    ['E:\\Learning\\indigenous-cultural-safety\\audio-welcome.mp3', 'E:\\Learning\\indigenous-cultural-safety', 'audio-welcome.mp3', '.mp3', 3800000, '2021-11-15 09:00:00', '2021-11-15 09:00:00', '2026-07-02 11:01:00', 'indigenous-cultural-safety', 0, 0],
];
$insertDatedFile = $liDb->prepare("INSERT INTO files (full_path, directory, name, extension, size_bytes, created_at, modified_at, accessed_at, root_folder, is_junk, is_dead_tech) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
foreach ($datedFiles as $f) {
    $insertDatedFile->execute($f);
}
$sampleFiles = array_merge($sampleFiles, $datedFiles);

$liDb->exec("INSERT INTO summary_by_extension (extension, file_count, total_size_bytes, source)
    SELECT COALESCE(NULLIF(extension, ''), '(none)'), COUNT(*), SUM(size_bytes), COALESCE(source, 'learning') FROM files GROUP BY extension, source");
$liDb->exec("INSERT INTO summary_by_folder (root_folder, file_count, total_size_bytes, source)
    SELECT root_folder, COUNT(*), SUM(size_bytes), COALESCE(source, 'learning') FROM files GROUP BY root_folder, source");
$liDb->exec("INSERT INTO summary_by_modified_year (modified_year, file_count, total_size_bytes, source)
    SELECT substr(modified_at, 1, 4), COUNT(*), SUM(size_bytes), COALESCE(source, 'learning') FROM files GROUP BY substr(modified_at, 1, 4), source");
$liDb->exec("INSERT INTO summary_by_accessed_year (accessed_year, file_count, total_size_bytes)
    SELECT substr(accessed_at, 1, 4), COUNT(*), SUM(size_bytes) FROM files GROUP BY substr(accessed_at, 1, 4)");
$liDb->exec("INSERT INTO scan_runs (started_at, completed_at, scan_type, files_scanned, files_added, total_files, total_size_bytes, status)
    SELECT '2026-03-24 22:00:00', '2026-03-24 22:01:00', 'csv_import', COUNT(*), COUNT(*), COUNT(*), SUM(size_bytes), 'completed' FROM files");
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
        ('morgan.hoskins@gov.bc.ca', 1, 'active', 'seed', datetime('now', 'localtime'), datetime('now', 'localtime'), NULL, NULL),
        ('derek.chow@gov.bc.ca', 1, 'active', 'form', datetime('now', '-90 days', 'localtime'), datetime('now', '-90 days', 'localtime'), datetime('now', 'localtime'), NULL),
        ('rosa.santos@gov.bc.ca', 1, 'active', 'form', datetime('now', '-200 days', 'localtime'), datetime('now', '-200 days', 'localtime'), datetime('now', 'localtime'), NULL),
        ('katya.boyko@gov.bc.ca', 1, 'active', 'form', datetime('now', '-30 days', 'localtime'), datetime('now', '-30 days', 'localtime'), NULL, NULL),
        ('trent.forbes@gov.bc.ca', 1, 'unsubscribed', 'audit', datetime('now', '-400 days', 'localtime'), datetime('now', '-10 days', 'localtime'), datetime('now', '-10 days', 'localtime'), 'not_found'),
        ('grace.osei@gov.bc.ca', 1, 'active', 'form', datetime('now', '-60 days', 'localtime'), datetime('now', '-60 days', 'localtime'), datetime('now', 'localtime'), NULL)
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
echo "  Created newsletter DB with 1 newsletter, 7 subscribers, and 1 template\n";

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
        (1, 'sub-002', 'conf-002', 'CLS-001', 'FCON', datetime('now', '-2 days', 'localtime'), '{\"rating\":4}', datetime('now', 'localtime')),
        (1, 'sub-003', 'conf-003', 'CLS-005', 'FCON', datetime('now', '-6 days', 'localtime'), '{\"rating\":4}', datetime('now', 'localtime')),
        (1, 'sub-004', 'conf-004', 'CLS-005', 'FCON', datetime('now', '-6 days', 'localtime'), '{\"rating\":5}', datetime('now', 'localtime')),
        (1, 'sub-005', 'conf-005', 'CLS-005', 'FCON', datetime('now', '-5 days', 'localtime'), '{\"rating\":3}', datetime('now', 'localtime')),
        (1, 'sub-006', 'conf-006', 'CLS-033', 'FCON', datetime('now', '-55 days', 'localtime'), '{\"rating\":5}', datetime('now', 'localtime')),
        (1, 'sub-007', 'conf-007', 'CLS-033', 'FCON', datetime('now', '-54 days', 'localtime'), '{\"rating\":4}', datetime('now', 'localtime')),
        (1, 'sub-008', 'conf-008', 'CLS-045', 'FCON', datetime('now', '-295 days', 'localtime'), '{\"rating\":5}', datetime('now', 'localtime'))
");
$surveysDb->exec("
    INSERT INTO sync_runs (survey_id, sync_type, started_at, completed_at, responses_added, responses_total, status, triggered_by)
    VALUES (1, 'manual', datetime('now', '-1 day', 'localtime'), datetime('now', '-1 day', 'localtime'), 8, 8, 'success', 'lighthouse-user')
");
echo "  Created surveys DB with 1 survey and 8 responses\n";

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
echo "  - " . count($courses) . " courses (all four classification axes filled for active courses)\n";
echo "  - " . count($classes) . " classes (upcoming + 12 months of past sessions)\n";
echo "  - " . count($teamAssignments) . " course team assignments (with history)\n";
echo "  - " . (3 + count($moreChanges)) . " change requests with comments and timeline\n";
echo "  - " . count($functions) . " functions with " . count($fnAssignments) . " assignments\n";
echo "  - Content inventory DB with " . count($sampleFiles) . " sample files\n";
echo "  - Newsletter DB with 1 newsletter and 7 subscribers\n";
echo "  - Surveys DB with 1 survey and 8 responses\n";
