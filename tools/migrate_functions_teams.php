<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create functions_teams junction table with audit triggers.
 *
 * Run once:  php tools/migrate_functions_teams.php
 *
 * Links teams to organizational functions, allowing a team to be
 * associated with specific functional responsibilities.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$db->sqliteCreateFunction('audit_actor', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);

$exists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='functions_teams'")->fetchColumn();
if (!$exists) {
    echo "Creating functions_teams table...\n";
    $db->exec("
        CREATE TABLE functions_teams (
            function_id INTEGER NOT NULL,
            team_id TEXT NOT NULL,
            PRIMARY KEY (function_id, team_id),
            FOREIGN KEY (function_id) REFERENCES functions(id) ON DELETE CASCADE,
            FOREIGN KEY (team_id) REFERENCES teams(id)
        )
    ");

    $db->exec("
    CREATE TRIGGER audit_functions_teams_ins AFTER INSERT ON functions_teams BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('functions_teams.inserted', 'functions_teams', NEW.function_id || ':' || NEW.team_id, 'insert',
            audit_actor(), audit_ip(),
            json_object('function_id', NEW.function_id, 'team_id', NEW.team_id));
    END
    ");
    $db->exec("
    CREATE TRIGGER audit_functions_teams_del AFTER DELETE ON functions_teams BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('functions_teams.deleted', 'functions_teams', OLD.function_id || ':' || OLD.team_id, 'delete',
            audit_actor(), audit_ip(),
            json_object('function_id', OLD.function_id, 'team_id', OLD.team_id));
    END
    ");
    echo "Table and triggers created.\n";
} else {
    echo "functions_teams already exists.\n";
}

echo "\nMigration complete.\n";
