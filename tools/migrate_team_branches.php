<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Migration: Add level3_branch column to people and teams tables,
 * and parent_team_id to teams for sub-team hierarchy.
 *
 * Run once:  php tools/migrate_team_branches.php
 *
 * Maps teams to their demographic API level3_branch values:
 *   Operations  → "Corp Learning - Ops & Tech"
 *   Employees   → "Corp Learning - All EEs"
 *   Leaders     → "Corp Learning - People Leaders"
 *   Governance  → "Corp Learning - Gov, Eval & Pl"
 *
 * Coaching and LeadershipDev are sub-teams of Leaders (parent_team_id = 'Leaders')
 * and have no direct level3_branch mapping — people in those teams show
 * "Corp Learning - People Leaders" in the API.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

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

// --- People table: add level3_branch ---
$columns = $db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (!in_array('level3_branch', $columnNames)) {
    echo "Adding level3_branch column to people...\n";
    $db->exec("ALTER TABLE people ADD COLUMN level3_branch TEXT");
} else {
    echo "people.level3_branch already exists.\n";
}

// --- Teams table: add level3_branch and parent_team_id ---
$teamCols = $db->query("PRAGMA table_info(teams)")->fetchAll(PDO::FETCH_ASSOC);
$teamColNames = array_column($teamCols, 'name');

if (!in_array('level3_branch', $teamColNames)) {
    echo "Adding level3_branch column to teams...\n";
    $db->exec("ALTER TABLE teams ADD COLUMN level3_branch TEXT");
} else {
    echo "teams.level3_branch already exists.\n";
}

if (!in_array('parent_team_id', $teamColNames)) {
    echo "Adding parent_team_id column to teams...\n";
    $db->exec("ALTER TABLE teams ADD COLUMN parent_team_id TEXT REFERENCES teams(id)");
} else {
    echo "teams.parent_team_id already exists.\n";
}

// --- Populate team mappings ---
echo "Setting level3_branch mappings on teams...\n";

$mappings = [
    'Operations' => 'Corp Learning - Ops & Tech',
    'Employees'  => 'Corp Learning - All EEs',
    'Leaders'    => 'Corp Learning - People Leaders',
    'Governance' => 'Corp Learning - Gov, Eval & Pl',
];

$stmt = $db->prepare("UPDATE teams SET level3_branch = :branch WHERE id = :id");
foreach ($mappings as $teamId => $branch) {
    $stmt->execute([':id' => $teamId, ':branch' => $branch]);
    echo "  $teamId → $branch\n";
}

// --- Set parent_team_id for sub-teams ---
echo "Setting parent_team_id for sub-teams...\n";

$subTeams = [
    'Coaching'      => 'Leaders',
    'LeadershipDev' => 'Leaders',
];

$stmt = $db->prepare("UPDATE teams SET parent_team_id = :parent WHERE id = :id");
foreach ($subTeams as $teamId => $parentId) {
    $stmt->execute([':id' => $teamId, ':parent' => $parentId]);
    echo "  $teamId → parent: $parentId\n";
}

echo "\nMigration complete.\n";
