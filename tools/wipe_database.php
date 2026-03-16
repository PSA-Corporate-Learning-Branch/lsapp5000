<?php

/**
 * Database Wipe Script
 * Completely wipes all database tables for a clean slate
 * WARNING: This will delete ALL data in the database!
 */

// Set Pacific timezone for all date/time operations
date_default_timezone_set('America/Vancouver');

require_once __DIR__ . '/../includes/db_connection.php';

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Forbidden: CLI access only.\n";
        exit;
    }

    echo "Database Wipe Script\n";
    echo "===================\n\n";

    try {
        // Get all table names from the database
        $tablesQuery = "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'";
        $stmt = $db->query($tablesQuery);
        $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (empty($tables)) {
            echo "✓ No tables found in the database.\n";
            exit(0);
        }

        echo "Found " . count($tables) . " tables:\n";
        foreach ($tables as $table) {
            echo "  → $table\n";
        }

        // Get row counts for each table
        echo "\nCurrent data counts:\n";
        $totalRows = 0;
        foreach ($tables as $table) {
            try {
                $countStmt = $db->query("SELECT COUNT(*) FROM `$table`");
                $count = $countStmt->fetchColumn();
                $totalRows += $count;
                echo "  → $table: $count rows\n";
            } catch (PDOException $e) {
                echo "  → $table: Error counting rows\n";
            }
        }

        echo "\nTotal rows across all tables: $totalRows\n\n";

        if ($totalRows === 0) {
            echo "✓ Database is already empty.\n";
            exit(0);
        }

        // Ask for confirmation
        echo "⚠️  WARNING: This will DELETE ALL DATA in the database!\n";
        echo "This action cannot be undone.\n\n";
        echo "Are you sure you want to proceed? Type 'WIPE' to confirm: ";

        $handle = fopen("php://stdin", "r");
        $confirmation = trim(fgets($handle));
        fclose($handle);

        if ($confirmation !== 'WIPE') {
            echo "Operation cancelled.\n";
            exit(0);
        }

        echo "\nStarting database wipe...\n";

        // Disable foreign key constraints during the wipe
        $db->exec("PRAGMA foreign_keys = OFF");

        // Begin transaction
        $db->beginTransaction();

        $deletedRows = 0;
        $deletedTables = 0;

        // Delete all data from each table
        foreach ($tables as $table) {
            try {
                // Get row count before deletion
                $countStmt = $db->query("SELECT COUNT(*) FROM `$table`");
                $beforeCount = $countStmt->fetchColumn();

                // Delete all rows
                $deleteStmt = $db->prepare("DELETE FROM `$table`");
                $deleteStmt->execute();
                $rowsDeleted = $deleteStmt->rowCount();

                echo "  ✓ Wiped table '$table': $rowsDeleted rows deleted\n";
                $deletedRows += $beforeCount;
                $deletedTables++;
            } catch (PDOException $e) {
                echo "  ❌ Error wiping table '$table': " . $e->getMessage() . "\n";
            }
        }

        // Reset AUTO_INCREMENT sequences by dropping and recreating tables
        echo "\nResetting table structures...\n";

        // Get table creation statements
        $createStatements = [];
        foreach ($tables as $table) {
            try {
                $stmt = $db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='$table'");
                $createSql = $stmt->fetchColumn();
                if ($createSql) {
                    $createStatements[$table] = $createSql;
                }
            } catch (PDOException $e) {
                echo "  ⚠️  Could not get creation statement for table '$table'\n";
            }
        }

        // Drop all tables
        foreach ($tables as $table) {
            try {
                $db->exec("DROP TABLE IF EXISTS `$table`");
                echo "  → Dropped table '$table'\n";
            } catch (PDOException $e) {
                echo "  ❌ Error dropping table '$table': " . $e->getMessage() . "\n";
            }
        }

        // Recreate tables
        foreach ($createStatements as $table => $createSql) {
            try {
                $db->exec($createSql);
                echo "  → Recreated table '$table'\n";
            } catch (PDOException $e) {
                echo "  ❌ Error recreating table '$table': " . $e->getMessage() . "\n";
            }
        }

        // Vacuum the database to reclaim space
        echo "\nVacuuming database to reclaim space...\n";
        $db->exec("VACUUM");

        // Re-enable foreign key constraints
        $db->exec("PRAGMA foreign_keys = ON");

        // Commit transaction
        $db->commit();

        echo "\n✅ Database wipe completed successfully!\n";
        echo "Summary:\n";
        echo "  → Tables processed: $deletedTables\n";
        echo "  → Total rows deleted: $deletedRows\n";
        echo "  → Database has been reset to empty state\n";
        echo "  → All table structures preserved\n";
        echo "  → Database file has been vacuumed\n\n";

        echo "The database is now ready for fresh data import.\n";
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        echo "❌ Error during database wipe: " . $e->getMessage() . "\n";
        exit(1);
    }
}

/**
 * Function version for programmatic use
 */
function wipeDatabaseTables($db, $confirmationCallback = null)
{
    // Get all table names
    $tablesQuery = "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'";
    $stmt = $db->query($tablesQuery);
    $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (empty($tables)) {
        return ['success' => true, 'message' => 'No tables found', 'tables_wiped' => 0, 'rows_deleted' => 0];
    }

    // Get total row count
    $totalRows = 0;
    foreach ($tables as $table) {
        try {
            $countStmt = $db->query("SELECT COUNT(*) FROM `$table`");
            $totalRows += $countStmt->fetchColumn();
        } catch (PDOException $e) {
            // Skip tables that can't be counted
        }
    }

    // Call confirmation callback if provided
    if ($confirmationCallback && !$confirmationCallback($tables, $totalRows)) {
        return ['success' => false, 'message' => 'Operation cancelled by user'];
    }

    try {
        // Disable foreign keys and begin transaction
        $db->exec("PRAGMA foreign_keys = OFF");
        $db->beginTransaction();

        $deletedRows = 0;
        $deletedTables = 0;

        // Delete all data from each table
        foreach ($tables as $table) {
            $countStmt = $db->query("SELECT COUNT(*) FROM `$table`");
            $beforeCount = $countStmt->fetchColumn();

            $deleteStmt = $db->prepare("DELETE FROM `$table`");
            $deleteStmt->execute();

            $deletedRows += $beforeCount;
            $deletedTables++;
        }

        // Vacuum and restore foreign keys
        $db->exec("VACUUM");
        $db->exec("PRAGMA foreign_keys = ON");
        $db->commit();

        return [
            'success' => true,
            'message' => 'Database wiped successfully',
            'tables_wiped' => $deletedTables,
            'rows_deleted' => $deletedRows
        ];
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
