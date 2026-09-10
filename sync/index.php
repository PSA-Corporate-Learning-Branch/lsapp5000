<?php

/**
 * Synchronization Interface
 * Two modes: Course Sync (LearningHUB catalog) and Enrolment Sync (ELM class numbers)
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/includes/elm_json_reader.php';

requireAuth(1);

$base = APP_BASE_PATH;
$page_title = 'Synchronize';
$message = '';
$messageType = '';

// Active tab — default to 'courses'
$activeTab = $_GET['tab'] ?? 'courses';
if (!in_array($activeTab, ['courses', 'enrolment'], true)) {
    $activeTab = 'courses';
}

// Check for redirect parameters. The full stage output travels via flash so
// a failure in any stage (including Stage 3 publish) is visible after the
// redirect; the generic message is the fallback if the flash was consumed.
if (isset($_GET['processed']) && $_GET['processed'] == '1') {
    $messageType = $_GET['result'] ?? 'success';
    $allowedTypes = ['success', 'danger', 'warning', 'info', 'primary', 'secondary'];
    $messageType = in_array($messageType, $allowedTypes, true) ? $messageType : 'info';
    $flash = getFlash();
    if ($flash !== null) {
        $message = $flash['message'];
    } elseif ($messageType === 'success') {
        $message = "Synchronization completed successfully! Check the log files below for details.";
    } else {
        $message = "Synchronization completed with errors. Check the log files below for details.";
    }
}

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    ensureDirectoryExists(SYNC_DIR);
    // Hold the lock across upload, subprocess imports, and publish.
    $syncLock = fopen(SYNC_DIR . 'sync-ui.lock', 'c');
    if ($syncLock === false || !flock($syncLock, LOCK_EX | LOCK_NB)) {
        http_response_code(409);
        exit('Another sync is running. Please try again after it finishes.');
    }
    register_shutdown_function(static function () use ($syncLock): void {
        flock($syncLock, LOCK_UN);
        fclose($syncLock);
    });
    $action = $_POST['action'] ?? '';

    // ── Course Sync actions ────────────────────────────────────────────
    if ($action === 'upload') {
        $uploadResult = handleCourseFileUpload();
        if (strpos($uploadResult, 'Error') === false) {
            $workflowResult = runCompleteWorkflow();
            // Stage failures are reported as "Error: ..." by the run helpers —
            // match on that (a '✗' check here used to mask every failure).
            $result = strpos($workflowResult, 'Error') === false ? 'success' : 'danger';
            setFlash($workflowResult, $result);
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
    } elseif ($action === 'publish') {
        $message = runFeedPublish();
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
            $result = strpos($syncResult, 'Error') === false ? 'success' : 'danger';
            setFlash($syncResult, $result);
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
[$catalogPath, $keywordsPath] = elmCatalogPaths(SYNC_DIR);
$keywordsExists = file_exists($keywordsPath);
$catalogExists = file_exists($catalogPath);
$intermediateExists = file_exists(SYNC_DIR . 'intermediate_courses.json');

$keywordsSize = $keywordsExists ? formatBytes(filesize($keywordsPath)) : 'N/A';
$catalogSize = $catalogExists ? formatBytes(filesize($catalogPath)) : 'N/A';
$intermediateSize = $intermediateExists ? formatBytes(filesize(SYNC_DIR . 'intermediate_courses.json')) : 'N/A';

$keywordsDate = $keywordsExists ? date('Y-m-d H:i:s', filemtime($keywordsPath)) : 'N/A';
$catalogDate = $catalogExists ? date('Y-m-d H:i:s', filemtime($catalogPath)) : 'N/A';
$intermediateDate = $intermediateExists ? date('Y-m-d H:i:s', filemtime(SYNC_DIR . 'intermediate_courses.json')) : 'N/A';

// ── File status: Enrolment Sync ────────────────────────────────────────
$enrolmentJsonPath = SYNC_DIR . 'GBC_CURRENT_COURSE_INFO.json';
$enrolmentExists = file_exists($enrolmentJsonPath);
$enrolmentSize = $enrolmentExists ? formatBytes(filesize($enrolmentJsonPath)) : 'N/A';
$enrolmentDate = $enrolmentExists ? date('Y-m-d H:i:s', filemtime($enrolmentJsonPath)) : 'N/A';

// ── Recent sync runs ──────────────────────────────────────────────────
$syncType = $activeTab === 'enrolment' ? 'enrolment' : 'course';
$recentRunsStmt = $db->prepare("
    SELECT sync_id, sync_type, started_at, completed_at, status,
           new_courses, updated_courses, reactivated_courses, removed_from_hub,
           classes_parsed, classes_updated
    FROM sync_runs
    WHERE sync_type = ?
    ORDER BY started_at DESC
    LIMIT 5
");
$recentRunsStmt->execute([$syncType]);
$recentRuns = $recentRunsStmt->fetchAll(PDO::FETCH_ASSOC);

include __DIR__ . '/../includes/header.php';
?>

<style>
.collapse-horizontal {
    transition: none !important;
}
#mainContent {
    transition: none !important;
}
@media (max-width: 768px) {
    #filterSidebar {
        position: fixed;
        top: 0;
        left: 0;
        height: 100vh;
        z-index: 1050;
        width: 300px !important;
    }
    #mainContent {
        margin-left: 0 !important;
        width: 100% !important;
    }
}
</style>

<div class="container-fluid">
    <div class="row">
        <!-- Collapsible Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4 collapse collapse-horizontal show" id="filterSidebar" style="min-height: 100vh;">

            <!-- Sync Type Navigation -->
            <h2 class="h5 mb-3">Sync Type</h2>
            <div class="list-group mb-4">
                <a href="?tab=courses" class="list-group-item list-group-item-action <?= $activeTab === 'courses' ? 'active' : '' ?>">
                    Course Catalog Sync
                </a>
                <a href="?tab=enrolment" class="list-group-item list-group-item-action <?= $activeTab === 'enrolment' ? 'active' : '' ?>">
                    Enrolment Number Sync
                </a>
                <a href="history.php?tab=courses" class="list-group-item list-group-item-action">
                    <i class="bi bi-clock-history me-1" aria-hidden="true"></i> Course Sync History
                </a>
                <a href="history.php?tab=enrolment" class="list-group-item list-group-item-action">
                    <i class="bi bi-clock-history me-1" aria-hidden="true"></i> Enrolment Sync History
                </a>
            </div>

            <!-- File Status -->
            <h2 class="h5 mb-3">File Status</h2>

            <?php if ($activeTab === 'courses') : ?>
            <div class="table-responsive mb-4" tabindex="0" aria-label="Course sync file status">
                <table class="table table-sm mb-0">
                    <tbody>
                        <tr>
                            <td class="small">Keywords JSON</td>
                            <td>
                                <?php if ($keywordsExists) : ?>
                                    <span class="badge bg-success-subtle text-success-emphasis">Ready</span>
                                <?php else : ?>
                                    <span class="badge bg-danger-subtle text-danger-emphasis">Missing</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <td colspan="2" class="small text-body-secondary pt-0"><?= $keywordsSize ?> &middot; <?= $keywordsDate ?></td>
                        </tr>
                        <tr>
                            <td class="small">Catalog JSON</td>
                            <td>
                                <?php if ($catalogExists) : ?>
                                    <span class="badge bg-success-subtle text-success-emphasis">Ready</span>
                                <?php else : ?>
                                    <span class="badge bg-danger-subtle text-danger-emphasis">Missing</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <td colspan="2" class="small text-body-secondary pt-0"><?= $catalogSize ?> &middot; <?= $catalogDate ?></td>
                        </tr>
                        <tr>
                            <td class="small">Intermediate JSON</td>
                            <td>
                                <?php if ($intermediateExists) : ?>
                                    <span class="badge bg-info-subtle text-info-emphasis">Generated</span>
                                <?php else : ?>
                                    <span class="badge bg-secondary-subtle text-body-emphasis">Pending</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <td colspan="2" class="small text-body-secondary pt-0"><?= $intermediateSize ?> &middot; <?= $intermediateDate ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <?php else : ?>
            <div class="table-responsive mb-4" tabindex="0" aria-label="Enrolment sync file status">
                <table class="table table-sm mb-0">
                    <tbody>
                        <tr>
                            <td class="small">GBC_CURRENT_COURSE_INFO.json</td>
                            <td>
                                <?php if ($enrolmentExists) : ?>
                                    <span class="badge bg-success-subtle text-success-emphasis">Ready</span>
                                <?php else : ?>
                                    <span class="badge bg-secondary-subtle text-body-emphasis">Not uploaded</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <td colspan="2" class="small text-body-secondary pt-0"><?= $enrolmentSize ?> &middot; <?= $enrolmentDate ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>

            <!-- Recent Sync Runs -->
            <?php if (!empty($recentRuns)) : ?>
            <h2 class="h5 mb-3">Recent Runs</h2>
                <?php foreach ($recentRuns as $run) : ?>
            <div class="mb-2 small">
                    <?php
                    $runStatusClass = match ($run['status']) {
                        'completed' => 'bg-success-subtle text-success-emphasis',
                        'error' => 'bg-danger-subtle text-danger-emphasis',
                        'running' => 'bg-warning-subtle text-warning-emphasis',
                        default => 'bg-secondary-subtle text-body-emphasis'
                    };
    ?>
                <span class="badge <?= $runStatusClass ?>"><?= htmlspecialchars(ucfirst($run['status'])) ?></span>
                <span class="text-body-secondary"><?= htmlspecialchars($run['started_at']) ?></span>
                    <?php if (($run['sync_type'] ?? 'course') === 'enrolment') :
                        $parsed = (int)($run['classes_parsed'] ?? 0);
                        $updated = (int)($run['classes_updated'] ?? 0);
                        ?>
                    <br><span class="text-body-secondary ms-4"><?= $parsed ?> parsed, <?= $updated ?> updated</span>
                    <?php else :
                        $changes = ($run['new_courses'] ?? 0) + ($run['updated_courses'] ?? 0)
                             + ($run['reactivated_courses'] ?? 0) + ($run['removed_from_hub'] ?? 0);
                        if ($changes > 0) : ?>
                    <br><span class="text-body-secondary ms-4"><?= $changes ?> change<?= $changes !== 1 ? 's' : '' ?></span>
                        <?php endif;
                    endif; ?>
            </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <!-- Main Content -->
        <div class="col p-4" id="mainContent">
            <!-- Header -->
            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                <div class="d-flex align-items-center justify-content-between">
                    <div class="d-flex align-items-center">
                        <!-- Sidebar Toggle -->
                        <button class="btn btn-outline-secondary me-3" type="button"
                                data-bs-toggle="collapse" data-bs-target="#filterSidebar"
                                aria-expanded="true" aria-controls="filterSidebar"
                                aria-label="Toggle sidebar">
                            <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                        </button>
                        <div>
                            <h1 class="mb-2">Synchronize<?= docInfoIcon('docs/guides/data-sync.md', 'About data sync') ?></h1>
                            <p class="text-body-secondary mb-0">
                                <?php if ($activeTab === 'courses') : ?>
                                    Upload LearningHUB catalog exports and sync courses to the database
                                <?php else : ?>
                                    Upload ELM enrolment exports and update class numbers
                                <?php endif; ?>
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Messages -->
            <?php if ($message) : ?>
            <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible fade show mt-3" role="alert">
                <?= nl2br(htmlspecialchars($message)) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>

            <?php if ($activeTab === 'courses') : ?>
            <!-- ═══════════════════════════════════════════════════════════ -->
            <!-- COURSE CATALOG SYNC                                        -->
            <!-- ═══════════════════════════════════════════════════════════ -->

            <!-- Step 1: Download from ELM -->
            <div class="card mt-3">
                <div class="card-header">
                    <h2 class="h5 mb-0">Step 1: Download from ELM</h2>
                </div>
                <div class="card-body">
                    <p class="mb-3">Run both queries on ELM and save the results as JSON files.</p>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <div class="card bg-body-tertiary h-100">
                                <div class="card-body">
                                    <h3 class="h6">Catalog Query</h3>
                                    <p class="small text-body-secondary mb-2">Course data including status, partner, platform, and LearningHUB fields.</p>
                                    <a href="https://learning.gov.bc.ca/PSIGW/RESTListeningConnector/GBCLMPRD/ExecuteQuery.v1/PUBLIC/GBC_LEARNINGHUB_SYNC2/JSON/NONFILE?isconnectedquery=n&amp;maxrows=20000&amp;json_resp=true"
                                       target="_blank" rel="noopener"
                                       class="btn btn-success">
                                        Run GBC_LEARNINGHUB_SYNC2
                                    </a>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="card bg-body-tertiary h-100">
                                <div class="card-body">
                                    <h3 class="h6">Keywords Query</h3>
                                    <p class="small text-body-secondary mb-2">Search keywords associated with each course.</p>
                                    <a href="https://learning.gov.bc.ca/PSIGW/RESTListeningConnector/GBCLMPRD/ExecuteQuery.v1/PUBLIC/GBC_ATWORK_CATALOG_KEYWORDS/JSON/NONFILE?isconnectedquery=n&amp;maxrows=20000&amp;json_resp=true"
                                       target="_blank" rel="noopener"
                                       class="btn btn-success">
                                        Run GBC_ATWORK_CATALOG_KEYWORDS
                                    </a>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="alert alert-warning small mb-0 mt-3 p-2">
                        Save the JSON response from each link as the named file below.
                    </div>
                </div>
            </div>

            <!-- Step 2: Upload & Process -->
            <div class="card mt-3">
                <div class="card-header">
                    <h2 class="h5 mb-0">Step 2: Upload &amp; Process</h2>
                </div>
                <div class="card-body">
                    <form method="post" enctype="multipart/form-data">
                        <input type="hidden" name="action" value="upload">
                        <?= csrfField() ?>

                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="catalog_file" class="form-label">Catalog File</label>
                                <input type="file" class="form-control" id="catalog_file" name="catalog_file"
                                       accept=".json" required>
                                <div class="form-text">GBC_LEARNINGHUB_SYNC2.json</div>
                            </div>
                            <div class="col-md-6">
                                <label for="keywords_file" class="form-label">Keywords File</label>
                                <input type="file" class="form-control" id="keywords_file" name="keywords_file"
                                       accept=".json" required>
                                <div class="form-text">GBC_ATWORK_CATALOG_KEYWORDS.json</div>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary">
                            Upload &amp; Process
                        </button>
                    </form>

                    <hr>

                    <h3 class="h6">What happens when you click Upload &amp; Process</h3>
                    <p class="small text-body-secondary mb-2">The complete workflow runs three stages automatically:</p>

                    <dl class="small mb-0">
                        <dt>Stage 1: Merge &amp; Filter</dt>
                        <dd class="text-body-secondary mb-2">
                            The two JSON files are combined into a single intermediate file. Keywords are grouped by course code,
                            with partner codes extracted and mapped to partner names. Only courses available to all government
                            learners are kept. Duplicate course entries are collapsed into one row per course, and delivery methods
                            are normalized to standard values (Classroom, eLearning, Webinar, Blended, Curated Pathway).
                        </dd>

                        <dt>Stage 2: Sync to Database</dt>
                        <dd class="text-body-secondary mb-2">
                            Each course in the intermediate file is matched against the database by its Item Code (ELM's Course Code), falling back to the ELM Course ID when the Item Code doesn't match.
                            Existing courses are updated if any fields have changed (name, description, method, keywords, topic, audience, partner).
                            New courses are inserted. Courses that were in the database but are no longer in the feed are removed
                            from the LearningHUB listing (unless flagged as persistent). Reactivated, new, updated, and removed
                            courses are all logged to a sync log file and recorded in the audit trail.
                        </dd>

                        <dt>Stage 3: Publish JSON Feeds<?= docInfoIcon('docs/guides/data-sync.md', 'About data sync') ?></dt>
                        <dd class="text-body-secondary">
                            Three JSON files are generated for the LearningHUB website: a course catalog feed with full metadata
                            (description, delivery method, keywords, topic, audience, registration links, development partners),
                            an active partners list, and a development partners list. These are written to the publish directory
                            for the LearningHUB to consume.
                        </dd>
                    </dl>
                </div>
            </div>

            <!-- Published Feeds -->
            <div class="card mt-3">
                <div class="card-header">
                    <h2 class="h5 mb-0">Published Feeds</h2>
                </div>
                <div class="card-body p-0">
                    <?php
                    $publishedFeeds = [
                        'bcps-corporate-learning-courses.json' => 'Course catalog',
                        'bcps-corporate-learning-partners.json' => 'Learning partners',
                        'bcps-development-partners.json' => 'Development partners',
                    ];
                    ?>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0 align-middle">
                            <thead class="table-dark-subtle">
                                <tr>
                                    <th scope="col">Feed</th>
                                    <th scope="col">Last Published</th>
                                    <th scope="col">Size</th>
                                    <th scope="col">Live URL</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($publishedFeeds as $feedFile => $feedLabel) : ?>
                                    <?php $feedPath = PUBLISH_DIR . $feedFile; ?>
                                <tr>
                                    <td><?= htmlspecialchars($feedLabel) ?><br>
                                        <code class="small text-body-secondary"><?= htmlspecialchars($feedFile) ?></code></td>
                                    <?php if (file_exists($feedPath)) : ?>
                                    <td><?= date('M j, Y H:i', (int) filemtime($feedPath)) ?></td>
                                    <td><?= formatBytes((int) filesize($feedPath)) ?></td>
                                    <?php else : ?>
                                    <td colspan="2"><span class="badge bg-secondary-subtle text-body-emphasis">Not yet published</span></td>
                                    <?php endif; ?>
                                    <td>
                                        <a href="<?= htmlspecialchars(FEED_PUBLIC_BASE . $feedFile) ?>" target="_blank" rel="noopener">
                                            View live feed <i class="bi bi-box-arrow-up-right small" aria-hidden="true"></i>
                                        </a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="form-text px-3 py-2 mb-0">
                        Written to <code><?= htmlspecialchars(PUBLISH_DIR) ?></code> by Stage 3; the live URLs serve that
                        directory. If a feed date looks stale after a sync, run <strong>Publish Feeds</strong> under Manual Processing.
                    </div>
                </div>
            </div>

            <!-- Manual Processing Workflow (collapsed) -->
            <div class="card mt-3">
                <div class="card-header p-0">
                    <button class="btn text-decoration-none w-100 text-start p-3 d-flex justify-content-between align-items-center"
                            type="button" data-bs-toggle="collapse" data-bs-target="#manualProcessing"
                            aria-expanded="false" aria-controls="manualProcessing">
                        <span>
                            <span class="h5 mb-0">Manual Processing</span>
                            <br><small class="text-body-secondary">Re-run individual stages without re-uploading files</small>
                        </span>
                        <i class="bi bi-chevron-down" aria-hidden="true"></i>
                    </button>
                </div>
                <div class="collapse" id="manualProcessing">
                    <div class="card-body">
                    <div class="row">
                        <div class="col-md-3">
                            <div class="card bg-body-tertiary-subtle h-100">
                                <div class="card-body text-center">
                                    <h3 class="h6 card-title">Stage 1: Process JSON</h3>
                                    <p class="card-text small">
                                        Merge keywords and catalog, create intermediate JSON
                                    </p>
                                    <form method="post" class="d-inline">
                                        <input type="hidden" name="action" value="process">
                                        <?= csrfField() ?>
                                        <button type="submit" class="btn btn-primary"
                                                <?= !($keywordsExists && $catalogExists) ? 'disabled' : '' ?>>
                                            Run Stage 1
                                        </button>
                                    </form>
                                    <?php if (!($keywordsExists && $catalogExists)) : ?>
                                        <div class="mt-2">
                                            <small class="text-body-secondary">Upload JSON files first</small>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="card bg-body-tertiary-subtle h-100">
                                <div class="card-body text-center">
                                    <h3 class="h6 card-title">Stage 2: Sync Database</h3>
                                    <p class="card-text small">
                                        Update course database with new and modified courses
                                    </p>
                                    <form method="post" class="d-inline">
                                        <input type="hidden" name="action" value="sync">
                                        <?= csrfField() ?>
                                        <button type="submit" class="btn btn-success"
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

                        <div class="col-md-3">
                            <div class="card bg-body-tertiary-subtle h-100">
                                <div class="card-body text-center">
                                    <h3 class="h6 card-title">Stage 3: Publish Feeds</h3>
                                    <p class="card-text small">
                                        Generate JSON feeds for LearningHUB website
                                    </p>
                                    <form method="post" class="d-inline">
                                        <input type="hidden" name="action" value="publish">
                                        <?= csrfField() ?>
                                        <button type="submit" class="btn btn-outline-primary">
                                            Publish Feeds
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="card bg-body-tertiary-subtle h-100">
                                <div class="card-body text-center">
                                    <h3 class="h6 card-title">Complete Workflow</h3>
                                    <p class="card-text small">
                                        Run all stages sequentially in one operation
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
                                            <small class="text-body-secondary">Upload JSON files first</small>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                </div>
            </div>

            <!-- Course Sync Log Files -->
            <div class="card bg-body-tertiary-subtle mt-3">
                <div class="card-header">
                    <h2 class="h5 mb-0">Recent Log Files</h2>
                </div>
                <div class="card-body p-0">
                    <?php
                    $logFiles = glob(SYNC_LOGS_DIR . 'sync_log_*.txt');
                    rsort($logFiles);
                    $logFiles = array_slice($logFiles, 0, 10);

                    if (empty($logFiles)) : ?>
                        <p class="text-body-secondary text-center py-4 mb-0">No log files found.</p>
                    <?php else : ?>
                        <div class="table-responsive">
                            <table class="table table-hover mb-0 table-striped align-middle">
                                <thead class="table-dark-subtle">
                                    <tr>
                                        <th scope="col">Log File</th>
                                        <th scope="col">Date</th>
                                        <th scope="col">Size</th>
                                        <th scope="col">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($logFiles as $logFile) : ?>
                                        <?php
                                        $filename = basename($logFile);
                                        $filesize = formatBytes(filesize($logFile));
                                        $filemtime = date('M j, Y H:i', filemtime($logFile));
                                        ?>
                                    <tr>
                                        <td><code class="text-body-emphasis"><?= htmlspecialchars($filename) ?></code></td>
                                        <td><?= $filemtime ?></td>
                                        <td><?= $filesize ?></td>
                                        <td>
                                            <a href="view_log.php?file=<?= urlencode($filename) ?>" class="btn btn-sm btn-outline-primary" target="_blank">
                                                View Log
                                            </a>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php else : ?>
            <!-- ═══════════════════════════════════════════════════════════ -->
            <!-- ENROLMENT NUMBER SYNC                                      -->
            <!-- ═══════════════════════════════════════════════════════════ -->

            <!-- Description & Upload -->
            <div class="row mt-3">
                <div class="col-lg-6">
                    <div class="card h-100">
                        <div class="card-header">
                            <h2 class="h5 mb-0">ELM Enrolment Sync</h2>
                        </div>
                        <div class="card-body">
                            <p>The Learning System produces a query called
                                <strong>GBC_CURRENT_COURSE_INFO</strong> that contains all upcoming
                                classes with enrolment numbers.</p>
                            <p>This process uploads that export as a JSON, matches each class by
                                Item Code, and updates the enrolment numbers (enrolled, reserved,
                                pending approval, waitlisted, dropped).</p>
                            <a href="https://learning.gov.bc.ca/PSIGW/RESTListeningConnector/GBCLMPRD/ExecuteQuery.v1/PUBLIC/GBC_CURRENT_COURSE_INFO/JSON/NONFILE?isconnectedquery=n&amp;maxrows=20000&amp;json_resp=true"
                               target="_blank" rel="noopener"
                               class="btn btn-success mb-2">
                                Run GBC_CURRENT_COURSE_INFO on ELM
                            </a>
                            <div class="alert alert-warning small mb-0 p-2">
                                Save the JSON response as GBC_CURRENT_COURSE_INFO.json. Dates are provided by ELM.
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="card h-100">
                        <div class="card-header">
                            <h2 class="h5 mb-0">Upload &amp; Sync</h2>
                        </div>
                        <div class="card-body">
                            <form method="post" enctype="multipart/form-data">
                                <input type="hidden" name="action" value="upload_enrolment">
                                <?= csrfField() ?>

                                <div class="mb-3">
                                    <label for="enrolment_file" class="form-label">Current Course Stats JSON</label>
                                    <input type="file" class="form-control" id="enrolment_file" name="enrolment_file"
                                           accept=".json" required>
                                    <div class="form-text">Upload GBC_CURRENT_COURSE_INFO.json</div>
                                </div>

                                <button type="submit" class="btn btn-primary">
                                    Upload &amp; Sync Enrolment Numbers
                                </button>
                            </form>

                            <?php if ($enrolmentExists) : ?>
                                <hr>
                                <form method="post">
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
            <div class="card bg-body-tertiary-subtle mt-3">
                <div class="card-header">
                    <h2 class="h5 mb-0">Recent Enrolment Sync Logs</h2>
                </div>
                <div class="card-body p-0">
                    <?php
                    $enrolmentLogs = glob(SYNC_LOGS_DIR . 'enrolment_sync_*.txt');
                    rsort($enrolmentLogs);
                    $enrolmentLogs = array_slice($enrolmentLogs, 0, 10);

                    if (empty($enrolmentLogs)) : ?>
                        <p class="text-body-secondary text-center py-4 mb-0">No enrolment sync logs found.</p>
                    <?php else : ?>
                        <div class="table-responsive">
                            <table class="table table-hover mb-0 table-striped align-middle">
                                <thead class="table-dark-subtle">
                                    <tr>
                                        <th scope="col">Log File</th>
                                        <th scope="col">Date</th>
                                        <th scope="col">Size</th>
                                        <th scope="col">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($enrolmentLogs as $logFile) : ?>
                                        <?php
                                        $filename = basename($logFile);
                                        $filesize = formatBytes(filesize($logFile));
                                        $filemtime = date('M j, Y H:i', filemtime($logFile));
                                        ?>
                                    <tr>
                                        <td><code class="text-body-emphasis"><?= htmlspecialchars($filename) ?></code></td>
                                        <td><?= $filemtime ?></td>
                                        <td><?= $filesize ?></td>
                                        <td>
                                            <a href="view_log.php?file=<?= urlencode($filename) ?>" class="btn btn-sm btn-outline-primary" target="_blank">
                                                View Log
                                            </a>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php endif; ?>
        </div>
    </div>
</div>

<script>
// Sidebar collapse state persistence
document.addEventListener('DOMContentLoaded', function() {
    var sidebar = document.getElementById('filterSidebar');
    var mainContent = document.getElementById('mainContent');
    var toggleButton = document.querySelector('[data-bs-target="#filterSidebar"]');
    var SIDEBAR_KEY = 'sync_sidebarVisible';

    function saveSidebarState(isVisible) {
        localStorage.setItem(SIDEBAR_KEY, isVisible ? 'true' : 'false');
    }

    function updateLayout(sidebarVisible) {
        if (window.innerWidth >= 768) {
            if (sidebarVisible) {
                mainContent.classList.remove('col-12');
                mainContent.classList.add('col');
            } else {
                mainContent.classList.remove('col');
                mainContent.classList.add('col-12');
            }
        }
    }

    var saved = localStorage.getItem(SIDEBAR_KEY);
    if (saved === 'false') {
        sidebar.classList.remove('show');
        updateLayout(false);
        toggleButton.setAttribute('aria-expanded', 'false');
    } else {
        updateLayout(true);
    }

    sidebar.addEventListener('shown.bs.collapse', function() {
        updateLayout(true);
        toggleButton.setAttribute('aria-expanded', 'true');
        saveSidebarState(true);
    });
    sidebar.addEventListener('hidden.bs.collapse', function() {
        updateLayout(false);
        toggleButton.setAttribute('aria-expanded', 'false');
        saveSidebarState(false);
    });
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>

<?php
// ═══════════════════════════════════════════════════════════════════════
// Helper Functions
// ═══════════════════════════════════════════════════════════════════════

/** Return a validated temporary upload path without trusting browser MIME labels. */
function elmUploadedJson(string $field): string
{
    $file = $_FILES[$field] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException("A valid $field JSON upload is required.");
    }
    $path = $file['tmp_name'] ?? '';
    if (!is_string($path) || !is_uploaded_file($path) || filesize($path) > 32 * 1024 * 1024) {
        throw new RuntimeException('JSON uploads must be valid uploaded files no larger than 32 MB.');
    }
    return $path;
}

function handleCourseFileUpload()
{
    try {
        ensureDirectoryExists(SYNC_DIR);
        storeElmCatalogBatch(SYNC_DIR, elmUploadedJson('catalog_file'), elmUploadedJson('keywords_file'));
        return 'Catalog and keywords JSON uploaded successfully';
    } catch (Throwable $e) {
        return 'Error: ' . $e->getMessage();
    }
}

function handleEnrolmentFileUpload()
{
    try {
        ensureDirectoryExists(SYNC_DIR);
        $source = elmUploadedJson('enrolment_file');
        readElmJsonExport($source, 'GBC_CURRENT_COURSE_INFO');
        $temporary = tempnam(SYNC_DIR, '.enrolment-');
        if ($temporary === false) {
            throw new RuntimeException('Could not stage enrolment JSON.');
        }
        try {
            if (!copy($source, $temporary) || !rename($temporary, SYNC_DIR . 'GBC_CURRENT_COURSE_INFO.json')) {
                throw new RuntimeException('Failed to save enrolment JSON.');
            }
        } finally {
            if (file_exists($temporary)) {
                unlink($temporary);
            }
        }
        return 'Enrolment JSON uploaded successfully';
    } catch (Throwable $e) {
        return 'Error: ' . $e->getMessage();
    }
}

function runScript(string $script): array
{
    $phpBin = PHP_BINARY;
    if (PHP_SAPI !== 'cli') {
        $dir = dirname($phpBin);
        $cliBin = $dir . DIRECTORY_SEPARATOR . 'php' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        if (file_exists($cliBin)) {
            $phpBin = $cliBin;
        }
    }
    $scriptPath = __DIR__ . DIRECTORY_SEPARATOR . $script;

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = proc_open(
        [$phpBin, $scriptPath],
        $descriptors,
        $pipes,
        __DIR__
    );

    if (!is_resource($process)) {
        return ['returnCode' => -1, 'output' => "Failed to execute $script — proc_open returned false"];
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $returnCode = proc_close($process);

    $combined = trim($stdout);
    $stderr = trim($stderr);
    if ($stderr !== '') {
        $combined .= ($combined ? "\n" : '') . $stderr;
    }

    if ($combined === '') {
        $combined = "(no output captured — the script may not have executed)";
        $returnCode = $returnCode ?: -1;
    }

    return ['returnCode' => $returnCode, 'output' => $combined];
}

function runProcessing()
{
    $result = runScript('process.php');

    if ($result['returnCode'] === 0) {
        return "Stage 1 Processing completed successfully:\n" . $result['output'];
    }

    return "Error: Stage 1 Processing failed:\n" . $result['output'];
}

function runSynchronization()
{
    $result = runScript('elm-course-sync.php');

    if ($result['returnCode'] === 0) {
        return "Stage 2 Synchronization completed successfully:\n" . $result['output'];
    }

    return "Error: Stage 2 Synchronization failed:\n" . $result['output'];
}

function runCompleteWorkflow()
{
    $messages = [];

    $messages[] = "=== Stage 1: Processing JSON Files ===";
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
        // Stage 3: Publish JSON feeds
        $messages[] = "\n=== Stage 3: Publishing JSON Feeds ===";
        $publishResult = runFeedPublish();
        $messages[] = $publishResult;

        $stage3OK = strpos($publishResult, 'Error') === false;
        if ($stage3OK) {
            $messages[] = "\nComplete workflow finished successfully!";
        } else {
            $messages[] = "\nSync succeeded but feed publish had errors. Check details above.";
        }
    } else {
        $messages[] = "\nWorkflow completed with errors. Check details above.";
    }

    return implode("\n", $messages);
}

function runEnrolmentSync()
{
    $result = runScript('elm-enrolment-sync.php');

    if ($result['returnCode'] === 0) {
        return "Enrolment sync completed successfully:\n" . $result['output'];
    }

    return "Error: Enrolment sync failed:\n" . $result['output'];
}

function runFeedPublish()
{
    $result = runScript('feed-publish.php');

    if ($result['returnCode'] === 0) {
        return "Feed publish completed successfully:\n" . $result['output'];
    }

    return "Error: Feed publish failed:\n" . $result['output'];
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
