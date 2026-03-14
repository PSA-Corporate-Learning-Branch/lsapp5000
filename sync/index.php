<?php

/**
 * Synchronization Interface
 * Two tabs: Course Sync (LearningHUB catalog) and Enrolment Sync (ELM class numbers)
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth(true);

$base = APP_BASE_PATH;
$page_title = 'Synchronize';
$message = '';
$messageType = '';

// Active tab — default to 'courses'
$activeTab = $_GET['tab'] ?? 'courses';
if (!in_array($activeTab, ['courses', 'enrolment'], true)) {
    $activeTab = 'courses';
}

// Check for redirect parameters
if (isset($_GET['processed']) && $_GET['processed'] == '1') {
    $messageType = $_GET['result'] ?? 'success';
    $allowedTypes = ['success', 'danger', 'warning', 'info', 'primary', 'secondary'];
    $messageType = in_array($messageType, $allowedTypes, true) ? $messageType : 'info';
    if ($messageType === 'success') {
        $message = "Synchronization completed successfully! Check the log files below for details.";
    } else {
        $message = "Synchronization completed with errors. Check the log files below for details.";
    }
}

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    // ── Course Sync actions ────────────────────────────────────────────
    if ($action === 'upload') {
        $uploadResult = handleCourseFileUpload();
        if (strpos($uploadResult, 'Error') === false) {
            $workflowResult = runCompleteWorkflow();
            $result = strpos($workflowResult, '✗') === false ? 'success' : 'danger';
            header("Location: ?tab=courses&processed=1&result=" . urlencode($result));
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

    // ── Enrolment Sync actions ─────────────────────────────────────────
    if ($action === 'upload_enrolment') {
        $uploadResult = handleEnrolmentFileUpload();
        if (strpos($uploadResult, 'Error') === false) {
            $syncResult = runEnrolmentSync();
            $result = strpos($syncResult, '✗') === false ? 'success' : 'danger';
            header("Location: ?tab=enrolment&processed=1&result=" . urlencode($result));
            exit;
        } else {
            $message = $uploadResult;
            $messageType = 'danger';
            $activeTab = 'enrolment';
        }
    } elseif ($action === 'run_enrolment') {
        $message = runEnrolmentSync();
        $messageType = strpos($message, 'Error') === false ? 'success' : 'danger';
        $activeTab = 'enrolment';
    }
}

// ── File status: Course Sync ───────────────────────────────────────────
$keywordsExists = file_exists(SYNC_DIR . 'GBC_ATWORK_CATALOG_KEYWORDS.csv');
$catalogExists = file_exists(SYNC_DIR . 'GBC_LEARNINGHUB_SYNC2.csv');
$intermediateExists = file_exists(SYNC_DIR . 'intermediate_courses.csv');

$keywordsSize = $keywordsExists ? formatBytes(filesize(SYNC_DIR . 'GBC_ATWORK_CATALOG_KEYWORDS.csv')) : 'N/A';
$catalogSize = $catalogExists ? formatBytes(filesize(SYNC_DIR . 'GBC_LEARNINGHUB_SYNC2.csv')) : 'N/A';
$intermediateSize = $intermediateExists ? formatBytes(filesize(SYNC_DIR . 'intermediate_courses.csv')) : 'N/A';

$keywordsDate = $keywordsExists ? date('Y-m-d H:i:s', filemtime(SYNC_DIR . 'GBC_ATWORK_CATALOG_KEYWORDS.csv')) : 'N/A';
$catalogDate = $catalogExists ? date('Y-m-d H:i:s', filemtime(SYNC_DIR . 'GBC_LEARNINGHUB_SYNC2.csv')) : 'N/A';
$intermediateDate = $intermediateExists ? date('Y-m-d H:i:s', filemtime(SYNC_DIR . 'intermediate_courses.csv')) : 'N/A';

// ── File status: Enrolment Sync ────────────────────────────────────────
$enrolmentCsvPath = SYNC_DIR . 'GBC_CURRENT_COURSE_INFO.csv';
$enrolmentExists = file_exists($enrolmentCsvPath);
$enrolmentSize = $enrolmentExists ? formatBytes(filesize($enrolmentCsvPath)) : 'N/A';
$enrolmentDate = $enrolmentExists ? date('Y-m-d H:i:s', filemtime($enrolmentCsvPath)) : 'N/A';

include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-12">
            <!-- Header -->
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <h1 class="mb-2">Synchronize</h1>
                <p class="text-body-secondary mb-0">Upload CSV exports from the Learning System and synchronize with the database.</p>
            </div>

            <!-- Messages -->
            <?php if ($message) : ?>
            <div class="alert alert-<?= $messageType ?> alert-dismissible fade show" role="alert">
                <?= nl2br(htmlspecialchars($message)) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>

            <!-- Tabs -->
            <ul class="nav nav-tabs mb-4">
                <li class="nav-item">
                    <a class="nav-link <?= $activeTab === 'courses' ? 'active' : '' ?>"
                       href="?tab=courses">Course Catalog Sync</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $activeTab === 'enrolment' ? 'active' : '' ?>"
                       href="?tab=enrolment">Enrolment Number Sync</a>
                </li>
            </ul>

            <?php if ($activeTab === 'courses') : ?>
            <!-- ═══════════════════════════════════════════════════════════ -->
            <!-- COURSE CATALOG SYNC TAB                                    -->
            <!-- ═══════════════════════════════════════════════════════════ -->

            <div class="row">
                <!-- File Upload Section -->
                <div class="col-lg-6">
                    <div class="card mb-4">
                        <div class="card-header">
                            <h2 class="h5 mb-0">File Upload</h2>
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

                                <button type="submit" class="btn btn-primary">
                                    Upload &amp; Process Files
                                </button>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- File Status Section -->
                <div class="col-lg-6">
                    <div class="card mb-4">
                        <div class="card-header">
                            <h2 class="h5 mb-0">File Status</h2>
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
                                                    <span class="badge bg-success-subtle text-success-emphasis">Ready</span>
                                                <?php else : ?>
                                                    <span class="badge bg-danger-subtle text-danger-emphasis">Missing</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><small><?= $keywordsSize ?></small></td>
                                            <td><small><?= $keywordsDate ?></small></td>
                                        </tr>
                                        <tr>
                                            <td><small>Catalog CSV</small></td>
                                            <td>
                                                <?php if ($catalogExists) : ?>
                                                    <span class="badge bg-success-subtle text-success-emphasis">Ready</span>
                                                <?php else : ?>
                                                    <span class="badge bg-danger-subtle text-danger-emphasis">Missing</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><small><?= $catalogSize ?></small></td>
                                            <td><small><?= $catalogDate ?></small></td>
                                        </tr>
                                        <tr>
                                            <td><small>Intermediate CSV</small></td>
                                            <td>
                                                <?php if ($intermediateExists) : ?>
                                                    <span class="badge bg-info-subtle text-info-emphasis">Generated</span>
                                                <?php else : ?>
                                                    <span class="badge bg-secondary-subtle text-secondary-emphasis">Pending</span>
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

            <!-- Manual Processing Workflow -->
            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">Manual Processing</h2>
                    <small class="text-body-secondary">Upload automatically runs the complete workflow. Use these for manual re-runs only.</small>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-4">
                            <div class="card bg-body-tertiary h-100">
                                <div class="card-body text-center">
                                    <h3 class="h6 card-title">Stage 1: Process CSV Files</h3>
                                    <p class="card-text small">
                                        Merge keywords and catalog data, filter courses, create intermediate CSV
                                    </p>
                                    <form method="post" class="d-inline">
                                        <input type="hidden" name="action" value="process">
                                        <?= csrfField() ?>
                                        <button type="submit" class="btn btn-outline-primary"
                                                <?= !($keywordsExists && $catalogExists) ? 'disabled' : '' ?>>
                                            Run Stage 1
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

                        <div class="col-md-4">
                            <div class="card bg-body-tertiary h-100">
                                <div class="card-body text-center">
                                    <h3 class="h6 card-title">Stage 2: Synchronize Database</h3>
                                    <p class="card-text small">
                                        Update course database with new and modified courses
                                    </p>
                                    <form method="post" class="d-inline">
                                        <input type="hidden" name="action" value="sync">
                                        <?= csrfField() ?>
                                        <button type="submit" class="btn btn-outline-success"
                                                <?= !$intermediateExists ? 'disabled' : '' ?>>
                                            Run Stage 2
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

                        <div class="col-md-4">
                            <div class="card bg-body-tertiary h-100">
                                <div class="card-body text-center">
                                    <h3 class="h6 card-title">Complete Workflow</h3>
                                    <p class="card-text small">
                                        Run both stages sequentially in one operation
                                    </p>
                                    <form method="post" class="d-inline">
                                        <input type="hidden" name="action" value="complete">
                                        <?= csrfField() ?>
                                        <button type="submit" class="btn btn-primary"
                                                <?= !($keywordsExists && $catalogExists) ? 'disabled' : '' ?>>
                                            Run Complete Sync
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

            <!-- Course Sync Log Files -->
            <div class="card">
                <div class="card-header">
                    <h2 class="h5 mb-0">Recent Log Files</h2>
                </div>
                <div class="card-body">
                    <?php
                    $logFiles = glob(SYNC_LOGS_DIR . 'sync_log_*.txt');
                    rsort($logFiles);
                    $logFiles = array_slice($logFiles, 0, 5);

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
                                        <br><small class="text-body-secondary"><?= $filemtime ?> — <?= $filesize ?></small>
                                    </div>
                                    <a href="view_log.php?file=<?= urlencode($filename) ?>" class="btn btn-sm btn-outline-secondary" target="_blank">
                                        View Log
                                    </a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php else : ?>
            <!-- ═══════════════════════════════════════════════════════════ -->
            <!-- ENROLMENT NUMBER SYNC TAB                                  -->
            <!-- ═══════════════════════════════════════════════════════════ -->

            <div class="row">
                <!-- Description -->
                <div class="col-lg-6">
                    <div class="card mb-4">
                        <div class="card-header">
                            <h2 class="h5 mb-0">ELM Enrolment Sync</h2>
                        </div>
                        <div class="card-body">
                            <p>The Learning System produces a query called
                                <strong>GBC_CURRENT_COURSE_INFO</strong> that contains all upcoming
                                classes with enrolment numbers.</p>
                            <p>This process uploads that export as a CSV, matches each class by
                                Item Code, and updates the enrolment numbers (enrolled, reserved,
                                pending approval, waitlisted, dropped).</p>
                            <a href="https://learning.gov.bc.ca/psc/CHIPSPLM_1/EMPLOYEE/ELM/q/?ICAction=ICQryNameURL=PUBLIC.GBC_CURRENT_COURSE_INFO"
                               target="_blank" rel="noopener"
                               class="btn btn-success mb-2">
                                Run GBC_CURRENT_COURSE_INFO on ELM
                            </a>
                            <div class="alert alert-warning-subtle small mb-0 p-2">
                                Make sure the date format is YYYY/MM/DD. Choose "CSV Text File" and save.
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Upload -->
                <div class="col-lg-6">
                    <div class="card mb-4">
                        <div class="card-header">
                            <h2 class="h5 mb-0">Upload &amp; Sync</h2>
                        </div>
                        <div class="card-body">
                            <form method="post" enctype="multipart/form-data">
                                <input type="hidden" name="action" value="upload_enrolment">
                                <?= csrfField() ?>

                                <div class="mb-3">
                                    <label for="enrolment_file" class="form-label">Current Course Stats CSV</label>
                                    <input type="file" class="form-control" id="enrolment_file" name="enrolment_file"
                                           accept=".csv" required>
                                    <div class="form-text">Upload GBC_CURRENT_COURSE_INFO.csv</div>
                                </div>

                                <button type="submit" class="btn btn-primary">
                                    Upload &amp; Sync Enrolment Numbers
                                </button>
                            </form>

                            <hr>

                            <div class="table-responsive">
                                <table class="table table-sm mb-0">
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
                                            <td><small>GBC_CURRENT_COURSE_INFO.csv</small></td>
                                            <td>
                                                <?php if ($enrolmentExists) : ?>
                                                    <span class="badge bg-success-subtle text-success-emphasis">Ready</span>
                                                <?php else : ?>
                                                    <span class="badge bg-secondary-subtle text-secondary-emphasis">Not uploaded</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><small><?= $enrolmentSize ?></small></td>
                                            <td><small><?= $enrolmentDate ?></small></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <?php if ($enrolmentExists) : ?>
                                <form method="post" class="mt-3">
                                    <input type="hidden" name="action" value="run_enrolment">
                                    <?= csrfField() ?>
                                    <button type="submit" class="btn btn-sm btn-outline-primary">
                                        Re-run Sync on Existing File
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Enrolment Sync Log Files -->
            <div class="card">
                <div class="card-header">
                    <h2 class="h5 mb-0">Recent Enrolment Sync Logs</h2>
                </div>
                <div class="card-body">
                    <?php
                    $enrolmentLogs = glob(SYNC_LOGS_DIR . 'enrolment_sync_*.txt');
                    rsort($enrolmentLogs);
                    $enrolmentLogs = array_slice($enrolmentLogs, 0, 5);

                    if (empty($enrolmentLogs)) : ?>
                        <p class="text-body-secondary">No enrolment sync logs found.</p>
                    <?php else : ?>
                        <div class="list-group">
                            <?php foreach ($enrolmentLogs as $logFile) : ?>
                                <?php
                                $filename = basename($logFile);
                                $filesize = formatBytes(filesize($logFile));
                                $filemtime = date('Y-m-d H:i:s', filemtime($logFile));
                                ?>
                                <div class="list-group-item d-flex justify-content-between align-items-center">
                                    <div>
                                        <strong><?= htmlspecialchars($filename) ?></strong>
                                        <br><small class="text-body-secondary"><?= $filemtime ?> — <?= $filesize ?></small>
                                    </div>
                                    <a href="view_log.php?file=<?= urlencode($filename) ?>" class="btn btn-sm btn-outline-secondary" target="_blank">
                                        View Log
                                    </a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>

<?php
// ═══════════════════════════════════════════════════════════════════════
// Helper Functions
// ═══════════════════════════════════════════════════════════════════════

function handleCourseFileUpload()
{
    ensureDirectoryExists(SYNC_DIR);
    $messages = [];

    if (isset($_FILES['keywords_file']) && $_FILES['keywords_file']['error'] === UPLOAD_ERR_OK) {
        $keywordsFile = SYNC_DIR . 'GBC_ATWORK_CATALOG_KEYWORDS.csv';
        if (move_uploaded_file($_FILES['keywords_file']['tmp_name'], $keywordsFile)) {
            $messages[] = "Keywords file uploaded successfully";
        } else {
            $messages[] = "Error uploading keywords file";
        }
    }

    if (isset($_FILES['catalog_file']) && $_FILES['catalog_file']['error'] === UPLOAD_ERR_OK) {
        $catalogFile = SYNC_DIR . 'GBC_LEARNINGHUB_SYNC2.csv';
        if (move_uploaded_file($_FILES['catalog_file']['tmp_name'], $catalogFile)) {
            $messages[] = "Catalog file uploaded successfully";
        } else {
            $messages[] = "Error uploading catalog file";
        }
    }

    if (empty($messages)) {
        return "Error: No files were uploaded";
    }

    return implode("\n", $messages);
}

function handleEnrolmentFileUpload()
{
    ensureDirectoryExists(SYNC_DIR);

    if (!isset($_FILES['enrolment_file']) || $_FILES['enrolment_file']['error'] !== UPLOAD_ERR_OK) {
        return "Error: No file was uploaded";
    }

    $file = $_FILES['enrolment_file'];

    // Validate file size (1 MB limit, same as legacy)
    if ($file['size'] > 1048576) {
        return "Error: File exceeds 1 MB size limit";
    }

    // Validate file type
    $allowed = ['text/csv', 'text/plain', 'application/vnd.ms-excel'];
    if (!in_array($file['type'], $allowed, true)) {
        return "Error: File must be a CSV. You uploaded: " . $file['type'];
    }

    $dest = SYNC_DIR . 'GBC_CURRENT_COURSE_INFO.csv';
    if (move_uploaded_file($file['tmp_name'], $dest)) {
        return "Enrolment CSV uploaded successfully";
    }

    return "Error: Failed to save uploaded file";
}

function runProcessing()
{
    $output = [];
    $returnCode = 0;
    $command = 'cd ' . escapeshellarg(__DIR__) . ' && php process.php 2>&1';
    exec($command, $output, $returnCode);

    if ($returnCode === 0) {
        return "Stage 1 Processing completed successfully:\n" . implode("\n", $output);
    }

    return "Error: Stage 1 Processing failed:\n" . implode("\n", $output);
}

function runSynchronization()
{
    $output = [];
    $returnCode = 0;
    $command = 'cd ' . escapeshellarg(__DIR__) . ' && php elm-course-sync.php 2>&1';
    exec($command, $output, $returnCode);

    if ($returnCode === 0) {
        return "Stage 2 Synchronization completed successfully:\n" . implode("\n", $output);
    }

    return "Error: Stage 2 Synchronization failed:\n" . implode("\n", $output);
}

function runCompleteWorkflow()
{
    $messages = [];

    $messages[] = "=== Stage 1: Processing CSV Files ===";
    $processResult = runProcessing();
    $messages[] = $processResult;

    if (strpos($processResult, 'Error') !== false) {
        return implode("\n", $messages) . "\n\nWorkflow stopped due to Stage 1 failure.";
    }

    $messages[] = "\n=== Stage 2: Database Synchronization ===";
    $syncResult = runSynchronization();
    $messages[] = $syncResult;

    $stage1OK = strpos($processResult, 'Error') === false;
    $stage2OK = strpos($syncResult, 'Error') === false;

    if ($stage1OK && $stage2OK) {
        $messages[] = "\nComplete workflow finished successfully!";
    } else {
        $messages[] = "\nWorkflow completed with errors. Check details above.";
    }

    return implode("\n", $messages);
}

function runEnrolmentSync()
{
    $output = [];
    $returnCode = 0;
    $command = 'cd ' . escapeshellarg(__DIR__) . ' && php elm-enrolment-sync.php 2>&1';
    exec($command, $output, $returnCode);

    if ($returnCode === 0) {
        return "Enrolment sync completed successfully:\n" . implode("\n", $output);
    }

    return "Error: Enrolment sync failed:\n" . implode("\n", $output);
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
