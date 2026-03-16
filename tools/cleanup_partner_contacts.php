<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * One-time cleanup script to remove duplicate partner contacts
 * Keeps the most recent entry for each unique combination of partner_id, email, and name
 */

// Set Pacific timezone for all date/time operations
date_default_timezone_set('America/Vancouver');

require_once __DIR__ . '/../includes/db_connection.php';

echo "Partner Contacts Cleanup Script\n";
echo "===============================\n\n";

try {
    // First, let's see how many duplicates we have
    $duplicateCountQuery = "
        SELECT partner_id, email, name, COUNT(*) as count
        FROM partner_contacts
        GROUP BY partner_id, email, name
        HAVING COUNT(*) > 1
    ";

    $stmt = $db->query($duplicateCountQuery);
    $duplicates = $stmt->fetchAll();

    if (empty($duplicates)) {
        echo "✓ No duplicate partner contacts found!\n";
        exit(0);
    }

    echo "Found " . count($duplicates) . " sets of duplicate contacts:\n";
    $totalDuplicateRecords = 0;

    foreach ($duplicates as $duplicate) {
        $partnerName = '';
        $partnerStmt = $db->prepare("SELECT name FROM partners WHERE id = ?");
        $partnerStmt->execute([$duplicate['partner_id']]);
        $partner = $partnerStmt->fetch();
        if ($partner) {
            $partnerName = $partner['name'];
        }

        echo "  → {$duplicate['name']} ({$duplicate['email']}) at {$partnerName}: {$duplicate['count']} copies\n";
        $totalDuplicateRecords += $duplicate['count'] - 1; // -1 because we keep one
    }

    echo "\nTotal duplicate records to remove: $totalDuplicateRecords\n\n";

    // Ask for confirmation
    echo "Do you want to proceed with the cleanup? (y/N): ";
    $handle = fopen("php://stdin", "r");
    $confirmation = trim(fgets($handle));
    fclose($handle);

    if (strtolower($confirmation) !== 'y' && strtolower($confirmation) !== 'yes') {
        echo "Cleanup cancelled.\n";
        exit(0);
    }

    echo "\nStarting cleanup...\n";

    // Begin transaction
    $db->beginTransaction();

    $removedCount = 0;

    // For each set of duplicates, keep only the one with the highest rowid (most recent)
    foreach ($duplicates as $duplicate) {
        $deleteQuery = "
            DELETE FROM partner_contacts
            WHERE partner_id = ? AND email = ? AND name = ?
            AND rowid NOT IN (
                SELECT MAX(rowid)
                FROM partner_contacts
                WHERE partner_id = ? AND email = ? AND name = ?
            )
        ";

        $deleteStmt = $db->prepare($deleteQuery);
        $deleteStmt->execute([
            $duplicate['partner_id'],
            $duplicate['email'],
            $duplicate['name'],
            $duplicate['partner_id'],
            $duplicate['email'],
            $duplicate['name']
        ]);

        $deletedRows = $deleteStmt->rowCount();
        $removedCount += $deletedRows;

        echo "  ✓ Removed $deletedRows duplicates for {$duplicate['name']} ({$duplicate['email']})\n";
    }

    // Commit the transaction
    $db->commit();

    echo "\n✅ Cleanup completed successfully!\n";
    echo "Total duplicate records removed: $removedCount\n\n";

    // Show final counts
    $totalContactsStmt = $db->query("SELECT COUNT(*) as total FROM partner_contacts");
    $totalContacts = $totalContactsStmt->fetchColumn();

    $uniqueContactsStmt = $db->query("
        SELECT COUNT(*) as unique_count
        FROM (
            SELECT DISTINCT partner_id, email, name
            FROM partner_contacts
        ) as unique_contacts
    ");
    $uniqueContacts = $uniqueContactsStmt->fetchColumn();

    echo "Final status:\n";
    echo "  → Total partner contacts: $totalContacts\n";
    echo "  → Unique contacts: $uniqueContacts\n";

    if ($totalContacts == $uniqueContacts) {
        echo "  → ✅ No duplicates remaining!\n";
    } else {
        echo "  → ⚠️  There may still be some duplicates (different logic needed)\n";
    }
} catch (Exception $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    echo "❌ Error during cleanup: " . $e->getMessage() . "\n";
    exit(1);
}
