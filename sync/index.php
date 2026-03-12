<?php

/**
 * ELM Course Synchronization Interface
 * Upload and process CSV files for course synchronization
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

// Require super user authentication for sync operations
requireAuth(true);

$page_title = 'Course Synchronization';
$message = '';
$messageType = '';

// Check for redirect parameters
if (isset($_GET['processed']) && $_GET['processed'] == '1') {
    $messageType = $_GET['result'] ?? 'success';
    // Validate messageType against allowed Bootstrap alert classes
    $allowedTypes = ['success', 'danger', 'warning', 'info', 'primary', 'secondary'];
    $messageType = in_array($messageType, $allowedTypes, true) ? $messageType : 'info';
    if ($messageType === 'success') {
        $message = "Files uploaded and synchronization completed successfully! Check the log files below for details.";
    } else {
        $message = "Synchronization completed with errors. Check the log files below for details.";
    }
}

// Handle file uploads and processing
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Verify CSRF token
    requireCSRFToken();

    if (isset($_POST['action'])) {
        $action = $_POST['action'];

        if ($action === 'upload') {
            $uploadResult = handleFileUpload();
            if (strpos($uploadResult, 'Error') === false) {
                // Files uploaded successfully, now run complete workflow
                $workflowResult = runCompleteWorkflow();
                $message = $uploadResult . "\n\n" . $workflowResult;
                $messageType = strpos($message, 'Error') === false && strpos($message, '✗') === false ? 'success' : 'danger';

                // Redirect back to dashboard after processing
                $redirectUrl = $_SERVER['PHP_SELF'] . '?processed=1&result=' . urlencode($messageType);
                header("Location: $redirectUrl");
                exit;
            } else {
                $message = $uploadResult;
                $messageType = 'danger';
            }
        } elseif ($action === 'process') {
            $message = runProcessing();
            $messageType = strpos($message, 'Error') === false ? 'success' : 'danger';
        } elseif ($action === 'sync') {
            $message = runSynchronization();
            $messageType = strpos($message, 'Error') === false ? 'success' : 'danger';
        } elseif ($action === 'complete') {
            $message = runCompleteWorkflow();
            $messageType = strpos($message, 'Error') === false ? 'success' : 'danger';
        }
    }
}

// Check file status (files now stored in SYNC_DIR from config.php)
$keywordsExists = file_exists(SYNC_DIR . 'GBC_ATWORK_CATALOG_KEYWORDS.csv');
$catalogExists = file_exists(SYNC_DIR . 'GBC_LEARNINGHUB_SYNC2.csv');
$intermediateExists = file_exists(SYNC_DIR . 'intermediate_courses.csv');

$keywordsSize = $keywordsExists ? formatBytes(filesize(SYNC_DIR . 'GBC_ATWORK_CATALOG_KEYWORDS.csv')) : 'N/A';
$catalogSize = $catalogExists ? formatBytes(filesize(SYNC_DIR . 'GBC_LEARNINGHUB_SYNC2.csv')) : 'N/A';
$intermediateSize = $intermediateExists ? formatBytes(filesize(SYNC_DIR . 'intermediate_courses.csv')) : 'N/A';

$keywordsDate = $keywordsExists ? date('Y-m-d H:i:s', filemtime(SYNC_DIR . 'GBC_ATWORK_CATALOG_KEYWORDS.csv')) : 'N/A';
$catalogDate = $catalogExists ? date('Y-m-d H:i:s', filemtime(SYNC_DIR . 'GBC_LEARNINGHUB_SYNC2.csv')) : 'N/A';
$intermediateDate = $intermediateExists ? date('Y-m-d H:i:s', filemtime(SYNC_DIR . 'intermediate_courses.csv')) : 'N/A';

include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-12">
            <!-- Header -->
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2">ELM Course Synchronization</h1>
                <p class="text-body-secondary mb-0">Upload CSV files and synchronize courses with the database</p>
            </div>

            <!-- Messages -->
            <?php if ($message) : ?>
            <div class="alert alert-<?= $messageType ?> alert-dismissible fade show" role="alert">
                <?= nl2br(htmlspecialchars($message)) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>

            <div class="row">
                <!-- File Upload Section -->
                <div class="col-lg-6">
                    <div class="card mb-4">
                        <div class="card-header">
                            <h2 class="h5 mb-0">📁 File Upload</h2>
                        </div>
                        <div class="card-body">
                            <form method="post" enctype="multipart/form-data">
                                <input type="hidden" name="action" value="upload">
                                <?= csrfField() ?>

                                <div class="mb-3">
                                    <label for="keywords_file" class="form-label">Keywords File</label>
                                    <input type="file" class="form-control" id="keywords_file" name="keywords_file"
                                           accept=".csv" required>
                                    <div class="form-text">Upload GBC_ATWORK_CATALOG_KEYWORDS.csv</div>
                                </div>

                                <div class="mb-3">
                                    <label for="catalog_file" class="form-label">Catalog File</label>
                                    <input type="file" class="form-control" id="catalog_file" name="catalog_file"
                                           accept=".csv" required>
                                    <div class="form-text">Upload GBC_LEARNINGHUB_SYNC2.csv</div>
                                </div>

                                <button type="submit" class="btn btn-primary" onclick="showProcessing(this)">
                                    📤 Upload & Process Files
                                </button>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- File Status Section -->
                <div class="col-lg-6">
                    <div class="card mb-4">
                        <div class="card-header">
                            <h2 class="h5 mb-0">📊 File Status</h2>
                        </div>
                        <div class="card-body">
                            <div class="table-responsive">
                                <table class="table table-sm">
                                    <thead>
                                        <tr>
                                            <th>File</th>
                                            <th>Status</th>
                                            <th>Size</th>
                                            <th>Modified</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td><small>Keywords CSV</small></td>
                                            <td>
                                                <?php if ($keywordsExists) : ?>
                                                    <span class="badge bg-success">✓ Ready</span>
                                                <?php else : ?>
                                                    <span class="badge bg-danger">✗ Missing</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><small><?= $keywordsSize ?></small></td>
                                            <td><small><?= $keywordsDate ?></small></td>
                                        </tr>
                                        <tr>
                                            <td><small>Catalog CSV</small></td>
                                            <td>
                                                <?php if ($catalogExists) : ?>
                                                    <span class="badge bg-success">✓ Ready</span>
                                                <?php else : ?>
                                                    <span class="badge bg-danger">✗ Missing</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><small><?= $catalogSize ?></small></td>
                                            <td><small><?= $catalogDate ?></small></td>
                                        </tr>
                                        <tr>
                                            <td><small>Intermediate CSV</small></td>
                                            <td>
                                                <?php if ($intermediateExists) : ?>
                                                    <span class="badge bg-info-subtle text-info-emphasis">📄 Generated</span>
                                                <?php else : ?>
                                                    <span class="badge bg-secondary">⏳ Pending</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><small><?= $intermediateSize ?></small></td>
                                            <td><small><?= $intermediateDate ?></small></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Processing Workflow -->
            <div class="card">
                <div class="card-header">
                    <h2 class="h5 mb-0">⚙️ Manual Processing (Optional)</h2>
                    <small class="text-body-secondary">Upload automatically runs complete workflow. Use these for manual runs only.</small>
                </div>
                <div class="card-body">
                    <div class="row">
                        <!-- Stage 1: Process -->
                        <div class="col-md-4">
                            <div class="card bg-body-tertiary h-100">
                                <div class="card-body text-center">
                                    <div class="mb-3">
                                        <span class="display-6">1️⃣</span>
                                    </div>
                                    <h3 class="h6 card-title">Stage 1: Process CSV Files</h3>
                                    <p class="card-text small">
                                        Merge keywords and catalog data, filter courses, create intermediate CSV
                                    </p>
                                    <form method="post" class="d-inline">
                                        <input type="hidden" name="action" value="process">
                                        <?= csrfField() ?>
                                        <button type="submit" class="btn btn-outline-primary"
                                                <?= !($keywordsExists && $catalogExists) ? 'disabled' : '' ?>>
                                            🔄 Run Stage 1
                                        </button>
                                    </form>
                                    <?php if (!($keywordsExists && $catalogExists)) : ?>
                                        <div class="mt-2">
                                            <small class="text-body-secondary">Upload CSV files first</small>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Stage 2: Sync -->
                        <div class="col-md-4">
                            <div class="card bg-body-tertiary h-100">
                                <div class="card-body text-center">
                                    <div class="mb-3">
                                        <span class="display-6">2️⃣</span>
                                    </div>
                                    <h3 class="h6 card-title">Stage 2: Synchronize Database</h3>
                                    <p class="card-text small">
                                        Update course database with new and modified courses
                                    </p>
                                    <form method="post" class="d-inline">
                                        <input type="hidden" name="action" value="sync">
                                        <?= csrfField() ?>
                                        <button type="submit" class="btn btn-outline-success"
                                                <?= !$intermediateExists ? 'disabled' : '' ?>>
                                            🔄 Run Stage 2
                                        </button>
                                    </form>
                                    <?php if (!$intermediateExists) : ?>
                                        <div class="mt-2">
                                            <small class="text-body-secondary">Run Stage 1 first</small>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Complete Workflow -->
                        <div class="col-md-4">
                            <div class="card bg-body-tertiary h-100">
                                <div class="card-body text-center">
                                    <div class="mb-3">
                                        <span class="display-6">⚡</span>
                                    </div>
                                    <h3 class="h6 card-title">Complete Workflow</h3>
                                    <p class="card-text small">
                                        Run both stages sequentially in one operation
                                    </p>
                                    <form method="post" class="d-inline">
                                        <input type="hidden" name="action" value="complete">
                                        <?= csrfField() ?>
                                        <button type="submit" class="btn btn-primary"
                                                <?= !($keywordsExists && $catalogExists) ? 'disabled' : '' ?>>
                                            🚀 Run Complete Sync
                                        </button>
                                    </form>
                                    <?php if (!($keywordsExists && $catalogExists)) : ?>
                                        <div class="mt-2">
                                            <small class="text-body-secondary">Upload CSV files first</small>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Log Files -->
            <div class="mt-4">
                <div class="card">
                    <div class="card-header">
                        <h2 class="h5 mb-0">📋 Recent Log Files</h2>
                    </div>
                    <div class="card-body">
                        <?php
                        $logFiles = glob(SYNC_LOGS_DIR . 'sync_log_*.txt');
                        rsort($logFiles); // Most recent first
                        $logFiles = array_slice($logFiles, 0, 5); // Show only last 5

                        if (empty($logFiles)) : ?>
                            <p class="text-body-secondary">No log files found.</p>
                        <?php else : ?>
                            <div class="list-group">
                                <?php foreach ($logFiles as $logFile) : ?>
                                    <?php
                                    $filename = basename($logFile);
                                    $filesize = formatBytes(filesize($logFile));
                                    $filemtime = date('Y-m-d H:i:s', filemtime($logFile));
                                    ?>
                                    <div class="list-group-item d-flex justify-content-between align-items-center">
                                        <div>
                                            <strong><?= htmlspecialchars($filename) ?></strong>
                                            <br><small class="text-body-secondary"><?= $filemtime ?> • <?= $filesize ?></small>
                                        </div>
                                        <a href="view_log.php?file=<?= urlencode($filename) ?>" class="btn btn-sm btn-outline-secondary" target="_blank">
                                            📄 View Log
                                        </a>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function showProcessing(button) {
    button.innerHTML = '⏳ Processing...';
    button.disabled = true;
    button.form.submit();
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>

<?php
// Helper Functions

function handleFileUpload()
{
    // Ensure sync directory exists
    ensureDirectoryExists(SYNC_DIR);

    $messages = [];

    // Handle keywords file
    if (isset($_FILES['keywords_file']) && $_FILES['keywords_file']['error'] === UPLOAD_ERR_OK) {
        $keywordsFile = SYNC_DIR . 'GBC_ATWORK_CATALOG_KEYWORDS.csv';
        if (move_uploaded_file($_FILES['keywords_file']['tmp_name'], $keywordsFile)) {
            $messages[] = "✓ Keywords file uploaded successfully";
        } else {
            $messages[] = "✗ Error uploading keywords file";
        }
    }

    // Handle catalog file
    if (isset($_FILES['catalog_file']) && $_FILES['catalog_file']['error'] === UPLOAD_ERR_OK) {
        $catalogFile = SYNC_DIR . 'GBC_LEARNINGHUB_SYNC2.csv';
        if (move_uploaded_file($_FILES['catalog_file']['tmp_name'], $catalogFile)) {
            $messages[] = "✓ Catalog file uploaded successfully";
        } else {
            $messages[] = "✗ Error uploading catalog file";
        }
    }

    if (empty($messages)) {
        return "Error: No files were uploaded";
    }

    return implode("\n", $messages);
}

function runProcessing()
{
    $output = [];
    $returnCode = 0;

    // Change to sync directory and run process.php
    $command = 'cd ' . escapeshellarg(__DIR__) . ' && php process.php 2>&1';
    exec($command, $output, $returnCode);

    if ($returnCode === 0) {
        return "✓ Stage 1 Processing completed successfully:\n" . implode("\n", $output);
    } else {
        return "✗ Stage 1 Processing failed:\n" . implode("\n", $output);
    }
}

function runSynchronization()
{
    $output = [];
    $returnCode = 0;

    // Change to sync directory and run elm-course-sync.php
    $command = 'cd ' . escapeshellarg(__DIR__) . ' && php elm-course-sync.php 2>&1';
    exec($command, $output, $returnCode);

    if ($returnCode === 0) {
        return "✓ Stage 2 Synchronization completed successfully:\n" . implode("\n", $output);
    } else {
        return "✗ Stage 2 Synchronization failed:\n" . implode("\n", $output);
    }
}

function runCompleteWorkflow()
{
    $messages = [];

    // Stage 1: Processing
    $messages[] = "=== Stage 1: Processing CSV Files ===";
    $processResult = runProcessing();
    $messages[] = $processResult;

    // Check if Stage 1 was successful
    if (strpos($processResult, '✗') !== false) {
        return implode("\n", $messages) . "\n\n❌ Workflow stopped due to Stage 1 failure.";
    }

    $messages[] = "\n=== Stage 2: Database Synchronization ===";
    $syncResult = runSynchronization();
    $messages[] = $syncResult;

    // Summary
    $stage1Success = strpos($processResult, '✓') !== false;
    $stage2Success = strpos($syncResult, '✓') !== false;

    if ($stage1Success && $stage2Success) {
        $messages[] = "\n🎉 Complete workflow finished successfully!";
    } else {
        $messages[] = "\n❌ Workflow completed with errors. Check the details above.";
    }

    return implode("\n", $messages);
}

function formatBytes($size)
{
    if ($size === 0) {
        return '0 B';
    }
    $units = ['B', 'KB', 'MB', 'GB'];
    $i = (int)floor(log($size, 1024));
    return round($size / pow(1024, $i), 2) . ' ' . $units[$i];
}
?>