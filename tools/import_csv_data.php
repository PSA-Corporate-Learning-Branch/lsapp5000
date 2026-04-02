<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * CSV and JSON to SQLite Import Script
 * Imports CSV and JSON data into the course management database
 * NOTE: For problematic CSV files with encoding issues, use clean_and_import.php instead
 */

// Load application configuration
require_once __DIR__ . '/../includes/config.php';

// Set Pacific timezone for all date/time operations
date_default_timezone_set('America/Vancouver');

// Database configuration (from config.php)
$dbFile = DATABASE_PATH;

// Data directory for source files (from config.php)
$dataDir = IMPORT_DATA_DIR;

// CSV files to import (in order to respect foreign key constraints)
$csvFiles = [
    'people.csv' => 'people',
    'venues.csv' => 'venues',
    'courses.csv' => 'courses',
    'classes.csv' => 'classes',
    'changes-class.csv' => 'classes_changes',
    'notes.csv' => 'classes_notes',
    'course-people.csv' => 'courses_people',
    'development-partners.csv' => 'development_partners',
    'courses-devpartners.csv' => 'courses_development_partners'
];

// Column name mappings for CSV files that have different column names
$columnMappings = [
    'courses_people' => [
        'course-people' => 'courses_people'
    ]
];

// JSON files to import (before courses to satisfy foreign key)
$jsonFiles = [
    'partners.json' => 'partners',
    'platforms.json' => 'platforms'
];

try {
    // Connect to SQLite database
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

    // Temporarily disable foreign keys for import
    $db->exec("PRAGMA foreign_keys = OFF");

    echo "Connected to database: $dbFile\n\n";

    // Import JSON files first (partners and platforms)
    echo "=== Importing JSON files ===\n\n";

    foreach ($jsonFiles as $jsonFile => $tableName) {
        $filePath = $dataDir . $jsonFile;
        echo "Importing $jsonFile into $tableName table...\n";

        if (!file_exists($filePath)) {
            echo "Warning: File $filePath not found, skipping...\n\n";
            continue;
        }

        // Read and decode JSON file
        $jsonContent = file_get_contents($filePath);
        $data = json_decode($jsonContent, true);

        if ($data === null) {
            throw new Exception("Failed to decode JSON from: $filePath");
        }

        // Clear existing data in table
        $db->exec("DELETE FROM $tableName");

        // Also clear related tables for partners
        if ($tableName === 'partners') {
            $db->exec("DELETE FROM partner_contacts");
        }

        if ($tableName === 'partners') {
            // Import partners data
            $stmt = $db->prepare("INSERT INTO partners (id, name, slug, description, link, employee_facing_contact, status)
                                 VALUES (:id, :name, :slug, :description, :link, :employee_facing_contact, :status)");

            $contactStmt = $db->prepare("INSERT INTO partner_contacts (partner_id, idir, email, name, title, role, added_at)
                                        VALUES (:partner_id, :idir, :email, :name, :title, :role, :added_at)");

            $rowCount = 0;
            $contactsAdded = 0;

            foreach ($data as $partner) {
                // Insert partner
                $stmt->execute([
                    ':id' => $partner['id'],
                    ':name' => $partner['name'],
                    ':slug' => $partner['slug'],
                    ':description' => $partner['description'] ?? null,
                    ':link' => $partner['link'] ?? null,
                    ':employee_facing_contact' => $partner['employee_facing_contact'] ?? null,
                    ':status' => $partner['status'] ?? 'active'
                ]);
                $rowCount++;

                // Insert current contacts
                if (isset($partner['contacts']) && is_array($partner['contacts'])) {
                    foreach ($partner['contacts'] as $contact) {
                        $contactStmt->execute([
                            ':partner_id' => $partner['id'],
                            ':idir' => $contact['idir'] ?? null,
                            ':email' => $contact['email'] ?? null,
                            ':name' => $contact['name'] ?? null,
                            ':title' => $contact['title'] ?? null,
                            ':role' => $contact['role'] ?? null,
                            ':added_at' => $contact['added_at'] ?? null
                        ]);
                        $contactsAdded++;
                    }
                }
            }
            echo "✓ Imported $rowCount partners with $contactsAdded contacts\n";
        } elseif ($tableName === 'platforms') {
            // Import platforms data
            $stmt = $db->prepare("INSERT INTO platforms (id, name, description, link) 
                                 VALUES (:id, :name, :description, :link)");

            $rowCount = 0;
            foreach ($data as $platform) {
                $stmt->execute([
                    ':id' => $platform['id'],
                    ':name' => $platform['name'],
                    ':description' => $platform['description'] ?? null,
                    ':link' => $platform['link'] ?? null
                ]);
                $rowCount++;
            }
            echo "✓ Imported $rowCount platforms\n";
        }

        echo "\n";
    }

    // Import course change guidance categories
    echo "=== Importing Course Change Guidance ===\n\n";

    $guidanceFile = $dataDir . 'course-change-guidance.json';
    if (file_exists($guidanceFile)) {
        $guidanceContent = file_get_contents($guidanceFile);
        $guidanceData = json_decode($guidanceContent, true);

        if ($guidanceData === null) {
            echo "Warning: Failed to decode JSON from $guidanceFile, skipping...\n\n";
        } else {
            // Clear existing categories
            $db->exec("DELETE FROM courses_changes_categories");

            $guidanceStmt = $db->prepare("INSERT INTO courses_changes_categories (category, guidance, sort_order, active) VALUES (?, ?, ?, 1)");
            $guidanceCount = 0;

            foreach ($guidanceData as $index => $item) {
                $category = trim($item['category'] ?? '');
                $guidance = $item['guidance'] ?? '';

                // Normalize line endings for consistent Markdown rendering
                $guidance = str_replace("\r\n", "\n", $guidance);
                $guidance = str_replace("\r", "\n", $guidance);

                if (!empty($category)) {
                    $guidanceStmt->execute([$category, $guidance, $index + 1]);
                    $guidanceCount++;
                }
            }

            echo "✓ Imported $guidanceCount guidance categories\n\n";
        }
    } else {
        echo "Warning: File $guidanceFile not found, skipping...\n\n";
    }

    // Import functions and function-team associations
    echo "=== Importing Functions ===\n\n";

    $functionsFile = $dataDir . 'functions.json';
    if (file_exists($functionsFile)) {
        $functionsData = json_decode(file_get_contents($functionsFile), true);
        if ($functionsData) {
            $db->exec("DELETE FROM functions_teams");
            $db->exec("DELETE FROM functions_people");
            $db->exec("DELETE FROM functions");

            $fnStmt = $db->prepare("INSERT INTO functions (id, category, name, description) VALUES (:id, :category, :name, :description)");
            $fnCount = 0;
            foreach ($functionsData as $fn) {
                $fnStmt->execute([
                    ':id' => $fn['id'],
                    ':category' => $fn['category'],
                    ':name' => $fn['name'],
                    ':description' => $fn['description'] ?? null,
                ]);
                $fnCount++;
            }
            echo "✓ Imported $fnCount functions\n";

            // Import function-team associations
            $ftFile = $dataDir . 'functions_teams.json';
            if (file_exists($ftFile)) {
                $ftData = json_decode(file_get_contents($ftFile), true);
                if ($ftData) {
                    $ftStmt = $db->prepare("INSERT OR IGNORE INTO functions_teams (function_id, team_id) VALUES (:function_id, :team_id)");
                    $ftCount = 0;
                    foreach ($ftData as $ft) {
                        $ftStmt->execute([
                            ':function_id' => $ft['function_id'],
                            ':team_id' => $ft['team_id'],
                        ]);
                        $ftCount++;
                    }
                    echo "✓ Imported $ftCount function-team associations\n";
                }
            }
        } else {
            echo "Warning: Failed to decode $functionsFile\n";
        }
    } else {
        echo "No functions.json found, skipping...\n";
    }
    echo "\n";

    // Import CSV files
    echo "=== Importing CSV files ===\n\n";

    foreach ($csvFiles as $csvFile => $tableName) {
        $filePath = $dataDir . $csvFile;
        echo "Importing $csvFile into $tableName table...\n";

        if (!file_exists($filePath)) {
            echo "Warning: File $filePath not found, skipping...\n\n";
            continue;
        }

        // Open CSV file
        $handle = fopen($filePath, 'r');
        if (!$handle) {
            throw new Exception("Cannot open file: $filePath");
        }

        // Read header row
        $headers = fgetcsv($handle, 0, ',', '"', '\\');
        if (!$headers) {
            throw new Exception("Cannot read headers from: $filePath");
        }

        // Clean headers (remove BOM if present)
        $headers[0] = str_replace("\xEF\xBB\xBF", '', $headers[0]);
        $headers = array_map('trim', $headers);

        // Get table columns from database
        $result = $db->query("PRAGMA table_info($tableName)");
        $tableColumns = [];
        while ($row = $result->fetch()) {
            $tableColumns[] = $row['name'];
        }

        // Known column name mappings (CSV name => schema name)
        $columnAliases = [
            'Union' => 'UnionStatus',
        ];

        // Map CSV headers to table columns
        $columnMap = [];
        $unmappedHeaders = [];
        foreach ($headers as $index => $header) {
            // Check aliases first
            $mappedHeader = $columnAliases[$header] ?? $header;

            // Try exact match first
            if (in_array($mappedHeader, $tableColumns)) {
                $columnMap[$index] = $mappedHeader;
            } else {
                // Try case-insensitive match
                $found = false;
                foreach ($tableColumns as $col) {
                    if (strcasecmp($mappedHeader, $col) === 0) {
                        $columnMap[$index] = $col;
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    $unmappedHeaders[] = $header;
                }
            }
        }

        if (!empty($unmappedHeaders)) {
            echo "  Warning: Unmapped CSV columns: " . implode(', ', $unmappedHeaders) . "\n";
        }

        if (empty($columnMap)) {
            echo "Warning: No matching columns found for $csvFile, skipping...\n\n";
            fclose($handle);
            continue;
        }

        // Build insert query (using INSERT OR REPLACE for idempotency)
        $columns = array_values($columnMap);
        $placeholders = array_map(function ($col) {
            return ":$col";
        }, $columns);
        $sql = "INSERT OR REPLACE INTO $tableName (" . implode(', ', $columns) . ") VALUES (" . implode(', ', $placeholders) . ")";
        $stmt = $db->prepare($sql);

        echo "  Using INSERT OR REPLACE for idempotent import...\n";

        // Import rows
        $rowCount = 0;
        $errorCount = 0;
        while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            try {
                $params = [];
                foreach ($columnMap as $csvIndex => $dbColumn) {
                    $value = isset($row[$csvIndex]) ? $row[$csvIndex] : null;

                    // Handle empty strings as NULL for numeric columns
                    if ($value === '' && in_array($dbColumn, ['CourseID', 'ClassID', 'VenueID', 'MinEnroll', 'MaxEnroll', 'Enrolled', 'ReservedSeats', 'PendingApproval', 'Waitlisted', 'Dropped', 'Boxes', 'Weight', 'Votes', 'LearningHubPartner'])) {
                        $value = null;
                    }

                    // Convert LearningHubPartner to integer if it's numeric
                    if ($dbColumn === 'LearningHubPartner' && $value !== null && $value !== '') {
                        $value = is_numeric($value) ? intval($value) : null;
                    }

                    $params[":$dbColumn"] = $value;
                }

                $stmt->execute($params);
                $rowCount++;

                if ($rowCount % 100 === 0) {
                    echo "  Processed $rowCount rows...\n";
                }
            } catch (PDOException $e) {
                $errorCount++;
                if ($errorCount <= 5) {
                    echo "  Error on row " . ($rowCount + $errorCount) . ": " . $e->getMessage() . "\n";
                }
            }
        }

        fclose($handle);

        echo "✓ Imported $rowCount rows into $tableName";
        if ($errorCount > 0) {
            echo " ($errorCount errors)";
        }
        echo "\n\n";
    }

    // Import legacy resource reviews (JSON files)
    echo "=== Importing Resource Reviews ===\n\n";

    $reviewDir = $dataDir . 'reviews';
    if (is_dir($reviewDir)) {
        $reviewFiles = glob($reviewDir . '/*.json');
        if (!empty($reviewFiles)) {
            // Inline the essential import logic (reuse migrate script functions)
            require_once __DIR__ . '/migrate_resource_reviews.php';
            // The migration script handles table creation and import.
            // If it's already been imported above, the INSERT OR IGNORE will skip duplicates.
        } else {
            echo "No review JSON files found in $reviewDir.\n\n";
        }
    } else {
        echo "No legacy-data/reviews/ directory found, skipping.\n\n";
    }

    // Import course change requests from JSON files
    $changeRequestDir = $dataDir . 'course-change-requests';
    if (is_dir($changeRequestDir)) {
        echo "=== Importing Course Change Requests ===\n\n";
        require_once __DIR__ . '/import_change_requests.php';
        $changeResults = importChangeRequests($db);
        echo "✓ Imported {$changeResults['imported']} change requests";
        echo " ({$changeResults['timeline_entries']} timeline entries, {$changeResults['files_recorded']} files)\n\n";
    }

    // Re-enable foreign keys
    $db->exec("PRAGMA foreign_keys = ON");

    // Display summary
    echo "=== Import Summary ===\n";
    $tables = array_merge(array_values($jsonFiles), array_values($csvFiles));
    $tables[] = 'resource_reviews';
    foreach ($tables as $table) {
        $exists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='$table'")->fetchColumn();
        if ($exists) {
            $count = $db->query("SELECT COUNT(*) FROM $table")->fetchColumn();
            echo sprintf("%-25s: %d records\n", $table, $count);
        }
    }

    echo "\n✓ Import completed successfully!\n";
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
    exit(1);
}
