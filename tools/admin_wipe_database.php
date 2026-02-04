<?php

/**
 * Web Interface for Database Wipe
 * Provides a safe web interface to completely wipe the database
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

// Require super user authentication for database wipe
requireAuth(true);

$page_title = 'Wipe Database';
$message = '';
$messageType = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    // Verify CSRF token
    requireCSRFToken();
    if ($_POST['action'] === 'wipe' && isset($_POST['confirmation']) && $_POST['confirmation'] === 'WIPE') {
        try {
            // Include the wipe function
            require_once __DIR__ . '/wipe_database.php';

            $result = wipeDatabaseTables($db);

            if ($result['success']) {
                $message = "✅ Database wiped successfully!\n\n";
                $message .= "Tables processed: {$result['tables_wiped']}\n";
                $message .= "Rows deleted: {$result['rows_deleted']}\n";
                $message .= "Database is now empty and ready for fresh data.";
                $messageType = 'success';
            } else {
                $message = "❌ Database wipe failed: " . $result['message'];
                $messageType = 'danger';
            }
        } catch (Exception $e) {
            $message = "❌ Error during database wipe: " . $e->getMessage();
            $messageType = 'danger';
        }
    } else {
        $message = "❌ Invalid confirmation. Please type 'WIPE' exactly to confirm.";
        $messageType = 'danger';
    }
}

// Get current database stats
$tableStats = [];
$totalRows = 0;

try {
    $tablesQuery = "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'";
    $stmt = $db->query($tablesQuery);
    $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);

    foreach ($tables as $table) {
        try {
            $countStmt = $db->query("SELECT COUNT(*) FROM `$table`");
            $count = $countStmt->fetchColumn();
            $tableStats[$table] = $count;
            $totalRows += $count;
        } catch (PDOException $e) {
            $tableStats[$table] = 'Error';
        }
    }
} catch (Exception $e) {
    $message = "Error reading database: " . $e->getMessage();
    $messageType = 'danger';
}

include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row justify-content-center">
        <div class="col-md-8">
            <!-- Header -->
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2">🗑️ Database Wipe</h1>
                <p class="text-body-secondary mb-0">Completely wipe all database tables for a clean slate</p>
            </div>

            <!-- Messages -->
            <?php if ($message) : ?>
            <div class="alert alert-<?= $messageType ?> alert-dismissible fade show" role="alert">
                <pre class="mb-0" style="white-space: pre-wrap;"><?= htmlspecialchars($message) ?></pre>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>

            <!-- Current Database Status -->
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="mb-0">📊 Current Database Status</h5>
                </div>
                <div class="card-body">
                    <?php if (empty($tableStats)) : ?>
                        <p class="text-muted">No tables found in database.</p>
                    <?php else : ?>
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <div class="text-center p-3 bg-primary bg-opacity-10 rounded">
                                    <h4 class="text-primary mb-1"><?= count($tableStats) ?></h4>
                                    <small class="text-body-secondary">Tables</small>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="text-center p-3 bg-info bg-opacity-10 rounded">
                                    <h4 class="text-info mb-1"><?= number_format($totalRows) ?></h4>
                                    <small class="text-body-secondary">Total Rows</small>
                                </div>
                            </div>
                        </div>

                        <div class="table-responsive">
                            <table class="table table-sm">
                                <thead>
                                    <tr>
                                        <th>Table Name</th>
                                        <th class="text-end">Row Count</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($tableStats as $table => $count) : ?>
                                    <tr>
                                        <td><code><?= htmlspecialchars($table) ?></code></td>
                                        <td class="text-end">
                                            <?php if ($count === 'Error') : ?>
                                                <span class="text-danger">Error</span>
                                            <?php else : ?>
                                                <?= number_format($count) ?>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Wipe Database Form -->
            <?php if ($totalRows > 0) : ?>
            <div class="card border-danger">
                <div class="card-header bg-danger bg-opacity-10">
                    <h5 class="mb-0 text-danger">⚠️ Danger Zone</h5>
                </div>
                <div class="card-body">
                    <form method="post">
                        <input type="hidden" name="action" value="wipe">
                        <?= csrfField() ?>

                        <div class="alert alert-danger">
                            <h6 class="alert-heading">⚠️ WARNING</h6>
                            <p class="mb-2">This action will <strong>permanently delete ALL data</strong> from the database:</p>
                            <ul class="mb-2">
                                <li><?= count($tableStats) ?> tables will be emptied</li>
                                <li><?= number_format($totalRows) ?> rows will be deleted</li>
                                <li>This action cannot be undone</li>
                            </ul>
                            <p class="mb-0">Only table structures will be preserved.</p>
                        </div>

                        <div class="mb-3">
                            <label for="confirmation" class="form-label">
                                <strong>Type 'WIPE' to confirm this action:</strong>
                            </label>
                            <input type="text" class="form-control" id="confirmation" name="confirmation"
                                   placeholder="Type WIPE here" required autocomplete="off">
                            <div class="form-text">You must type exactly 'WIPE' (in capitals) to proceed.</div>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-danger">
                                🗑️ Wipe Database
                            </button>
                            <a href="index.php" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
            <?php else : ?>
            <div class="card border-success">
                <div class="card-header bg-success bg-opacity-10">
                    <h5 class="mb-0 text-success">✅ Database is Empty</h5>
                </div>
                <div class="card-body">
                    <p class="mb-3">The database is already empty and ready for fresh data.</p>
                    <a href="import_csv_data.php" class="btn btn-primary">📁 Import Data</a>
                    <a href="index.php" class="btn btn-outline-secondary">← Back to Dashboard</a>
                </div>
            </div>
            <?php endif; ?>

            <!-- Instructions -->
            <div class="card mt-4">
                <div class="card-header">
                    <h5 class="mb-0">📝 What This Does</h5>
                </div>
                <div class="card-body">
                    <ul class="mb-0">
                        <li><strong>Deletes all data</strong> from every table in the database</li>
                        <li><strong>Preserves table structures</strong> - all tables, columns, and relationships remain</li>
                        <li><strong>Resets auto-increment counters</strong> back to 1</li>
                        <li><strong>Vacuums the database</strong> to reclaim disk space</li>
                        <li><strong>Maintains foreign key constraints</strong> and indexes</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
// Enhance the confirmation input
document.getElementById('confirmation').addEventListener('input', function(e) {
    const button = document.querySelector('button[type="submit"]');
    if (e.target.value === 'WIPE') {
        button.disabled = false;
        e.target.classList.remove('is-invalid');
        e.target.classList.add('is-valid');
    } else {
        button.disabled = true;
        e.target.classList.remove('is-valid');
        if (e.target.value.length > 0) {
            e.target.classList.add('is-invalid');
        }
    }
});

// Initially disable the button
document.querySelector('button[type="submit"]').disabled = true;
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>