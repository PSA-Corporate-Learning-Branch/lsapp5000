<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * One-shot import: Associate functions with teams based on legacy app screenshots.
 *
 * Run once:  php tools/import_team_functions.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

// Register audit functions
$db->sqliteCreateFunction('audit_actor', fn () => 'cli:import_team_functions', 0);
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

// ──────────────────────────────────────────────
// Step 1: Create missing functions
// ──────────────────────────────────────────────

$newFunctions = [
    ['Strategy and Planning', 'Promotion & Engagement'],
    ['Corporate Learning Evaluation and Assessment', 'Evaluation'],
    ['Learning Development and Delivery', 'Strategy Development & Implementation'],
    ['Learner Journey Management', 'ELM Admin Onboarding'],
    ['Technology Support', 'LMS Support'],
    ['Coaching Services Operations', 'Coaching'],
];

$insertFn = $db->prepare("INSERT INTO functions (category, name) VALUES (?, ?)");
$checkFn = $db->prepare("SELECT id FROM functions WHERE name = ?");

$created = 0;
foreach ($newFunctions as [$category, $name]) {
    $checkFn->execute([$name]);
    if ($checkFn->fetchColumn()) {
        echo "  EXISTS: $name\n";
        continue;
    }
    $insertFn->execute([$category, $name]);
    echo "  CREATED: $name (category: $category)\n";
    $created++;
}
echo "Created $created new functions.\n\n";

// ──────────────────────────────────────────────
// Step 2: Build function name → ID lookup
// ──────────────────────────────────────────────

$allFunctions = $db->query("SELECT id, name FROM functions")->fetchAll();
$fnByName = [];
foreach ($allFunctions as $fn) {
    $fnByName[$fn['name']] = (int)$fn['id'];
}

// Helper: resolve a function name from the screenshot to a DB function ID
// Handles slight naming differences between screenshots and DB
function resolveFn(string $screenshotName, array $fnByName): ?int
{
    // Direct match
    if (isset($fnByName[$screenshotName])) {
        return $fnByName[$screenshotName];
    }

    // Known mappings (screenshot name → DB name)
    $aliases = [
        'Planning & Priorities' => 'Planning and Priorities',
        'Curriculum Management' => 'Cirriculum Management',
        'System Setup, Maintenance & Governance Tools' => 'System Setup, Maintenance, and Governance',
        'Course & Content Library management' => 'Course and Content Library Management',
        'Development & Authoring of System Applications' => 'Development and Authoring of System Apps',
        'Funding, Resource & Financial Management' => 'Funding, Resource, and Financial Management',
        'HR & People Development' => 'HR and People Development',
        'ELM Admin on-boarding' => 'ELM Admin Onboarding',
    ];

    if (isset($aliases[$screenshotName]) && isset($fnByName[$aliases[$screenshotName]])) {
        return $fnByName[$aliases[$screenshotName]];
    }

    return null;
}

// ──────────────────────────────────────────────
// Step 3: Define team → function associations from screenshots
// ──────────────────────────────────────────────

$teamAssociations = [
    'Governance' => [
        'Planning & Priorities',
        'Governance',
        'Consultation Services',
        'Promotion & Engagement',
        'Curriculum Management',
        'Evaluation',
        'Corporate Learning Analytics',
        'Corporate Learning Reporting',
        'Corporate Learning Measurement Framework',
    ],
    'Operations' => [
        'Learning Technology Plan',
        'System Setup, Maintenance & Governance Tools',
        'LMS Support',
        'Course & Content Library management',
        'Development & Authoring of System Applications',
        'Funding, Resource & Financial Management',
        'HR & People Development',
        'Vendor Management',
        'Service Agreements',
        'Policy Oversight',
    ],
    'Employees' => [
        'Strategy Development & Implementation',
        'Learner Experience Management',
        'Learning Development',
        'Course Facilitation',
        'Project Management',
        'Resource Build',
        'Consultation Services',
        'Learner Support',
        'Scheduling',
        'ELM Admin on-boarding',
    ],
    'Leaders' => [
        'Learner Experience Management',
        'Learning Development',
        'Strategy Development & Implementation',
        'Course Facilitation',
        'Project Management',
        'Resource Build',
        'Consultation Services',
        'Governance',
    ],
    'Coaching' => [
        'Coaching',
    ],
    'LeadershipDev' => [
        'Strategy Development & Implementation',
        'Learner Experience Management',
        'Learning Development',
        'Project Management',
        'Course Facilitation',
        'Resource Build',
        'Consultation Services',
        'Governance',
    ],
];

// ──────────────────────────────────────────────
// Step 4: Insert associations
// ──────────────────────────────────────────────

$insertAssoc = $db->prepare("INSERT OR IGNORE INTO functions_teams (function_id, team_id) VALUES (?, ?)");

$associated = 0;
$skipped = 0;
$errors = [];

foreach ($teamAssociations as $teamId => $functionNames) {
    echo "Team: $teamId\n";
    foreach ($functionNames as $fnName) {
        $fnId = resolveFn($fnName, $fnByName);
        if ($fnId === null) {
            $errors[] = "  UNRESOLVED: '$fnName' for team $teamId";
            echo "  ERROR: Could not resolve '$fnName'\n";
            continue;
        }
        $insertAssoc->execute([$fnId, $teamId]);
        if ($insertAssoc->rowCount() > 0) {
            echo "  ADDED: $fnName (id=$fnId)\n";
            $associated++;
        } else {
            echo "  SKIP: $fnName (already associated)\n";
            $skipped++;
        }
    }
}

echo "\nDone: $associated associations created, $skipped already existed.\n";
if (!empty($errors)) {
    echo "\nERRORS:\n" . implode("\n", $errors) . "\n";
}
