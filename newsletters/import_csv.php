<?php

/**
 * CSV Import for Newsletter Subscribers
 *
 * Imports email addresses from a CSV file with smart column detection.
 * Automatically finds the email column regardless of position by scanning
 * header names for common patterns (email, email address, e-mail, etc.).
 * Handles duplicates, reactivates unsubscribed emails, and validates input.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

requireAuth(1);

$base = APP_BASE_PATH;
$nlDb = getNewsletterDb();

$newsletterId = (int)($_GET['newsletter_id'] ?? 0);
if (!$newsletterId) {
    header('Location: ' . $base . '/newsletters/');
    exit;
}

$stmt = $nlDb->prepare("SELECT * FROM newsletters WHERE id = ?");
$stmt->execute([$newsletterId]);
$newsletter = $stmt->fetch();

if (!$newsletter) {
    header('Location: ' . $base . '/newsletters/');
    exit;
}

$message = '';
$messageType = '';
$importStats = null;

/**
 * Find the email column index from a header row.
 *
 * Normalizes each header (lowercase, strip spaces/punctuation) and checks
 * against common patterns. Returns the column index, or -1 if not found.
 */
function findEmailColumn(array $headers): int
{
    $patterns = [
        'email',
        'emailaddress',
        'email_address',
        'e-mail',
        'emailaddr',
        'mail',
        'subscriber',
        'subscriberemail',
    ];

    foreach ($headers as $index => $header) {
        // Strip BOM, lowercase, remove spaces and common punctuation
        $normalized = strtolower(trim($header));
        $normalized = str_replace("\xEF\xBB\xBF", '', $normalized);
        $normalized = preg_replace('/[\s\-_\.]+/', '', $normalized);

        if (in_array($normalized, $patterns, true)) {
            return $index;
        }
    }

    return -1;
}

/**
 * Try to auto-detect the email column by scanning data rows.
 * Falls back to finding the first column that contains valid emails.
 */
function detectEmailColumnFromData(array $row): int
{
    foreach ($row as $index => $value) {
        $value = trim($value);
        if ($value && filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return $index;
        }
    }
    return -1;
}

// Handle CSV upload
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['csv_file'])) {
    requireCSRFToken();

    try {
        $file = $_FILES['csv_file'];

        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new Exception('File upload failed. Please try again.');
        }
        if ($file['size'] > 5 * 1024 * 1024) {
            throw new Exception('File is too large. Maximum size is 5 MB.');
        }
        if ($file['size'] === 0) {
            throw new Exception('File is empty.');
        }

        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if ($extension !== 'csv') {
            throw new Exception('Only .csv files are allowed.');
        }

        // Check for binary/executable content
        $header = file_get_contents($file['tmp_name'], false, null, 0, 4096);
        if (str_contains($header, "\0")) {
            throw new Exception('File appears to be binary, not CSV.');
        }
        if (preg_match('/<\?php|<script|<\?=|<%|#!/i', $header)) {
            throw new Exception('File contains forbidden content.');
        }

        $handle = fopen($file['tmp_name'], 'r');
        if (!$handle) {
            throw new Exception('Could not open CSV file.');
        }

        // Read the first row to detect columns
        $firstRow = fgetcsv($handle, 0, ',', '"', '');
        if (!$firstRow || empty(array_filter($firstRow))) {
            throw new Exception('CSV file appears to be empty.');
        }

        // Try to find the email column from headers
        $emailCol = findEmailColumn($firstRow);
        $isHeaderRow = ($emailCol >= 0);

        if (!$isHeaderRow) {
            // No header match — try detecting from data
            $emailCol = detectEmailColumnFromData($firstRow);
            if ($emailCol < 0) {
                throw new Exception('Could not find an email column. Ensure the CSV has a header row with a column named "Email", "Email Address", or similar.');
            }
            // Rewind to process this row as data
            rewind($handle);
            fgetcsv($handle, 0, ',', '"', ''); // re-read first row below
            rewind($handle);
        }

        $stats = [
            'total' => 0,
            'added' => 0,
            'reactivated' => 0,
            'skipped' => 0,
            'skipped_unsubscribed' => 0,
            'invalid' => 0,
            'errors' => [],
        ];

        $now = date('Y-m-d H:i:s');
        $rowNumber = 0;
        $seen = []; // Deduplicate within the file

        $checkStmt = $nlDb->prepare("SELECT status FROM subscriptions WHERE email = ? AND newsletter_id = ?");
        $insertStmt = $nlDb->prepare("INSERT INTO subscriptions (email, status, source, newsletter_id, confirmed_at, created_at, updated_at) VALUES (?, 'active', 'csv', ?, ?, ?, ?)");
        $updateStmt = $nlDb->prepare("UPDATE subscriptions SET status = 'active', confirmed_at = ?, reconfirm_stage = 0, reconfirm_token = NULL, reconfirm_token_created_at = NULL, updated_at = ?, source = 'csv' WHERE email = ? AND newsletter_id = ?");
        $historyStmt = $nlDb->prepare("INSERT INTO subscription_history (email, newsletter_id, action, timestamp, submission_id, raw_data) VALUES (?, ?, 'subscribe', ?, 'csv-import', ?)");

        $nlDb->beginTransaction();

        while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            $rowNumber++;

            $email = isset($row[$emailCol]) ? strtolower(trim($row[$emailCol])) : '';

            if (empty($email)) {
                $stats['skipped']++;
                continue;
            }

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $stats['invalid']++;
                if (count($stats['errors']) < 10) {
                    $stats['errors'][] = "Row $rowNumber: Invalid email '" . htmlspecialchars(substr($email, 0, 50)) . "'";
                }
                continue;
            }

            // Deduplicate within file
            if (isset($seen[$email])) {
                $stats['skipped']++;
                continue;
            }
            $seen[$email] = true;

            $stats['total']++;

            $checkStmt->execute([$email, $newsletterId]);
            $existing = $checkStmt->fetch();

            if ($existing) {
                if ($existing['status'] === 'unsubscribed') {
                    $stats['skipped_unsubscribed']++;
                } elseif ($existing['status'] !== 'active') {
                    $updateStmt->execute([$now, $now, $email, $newsletterId]);
                    $historyStmt->execute([$email, $newsletterId, $now, json_encode(['source' => 'csv', 'reactivated' => true])]);
                    $stats['reactivated']++;
                } else {
                    $stats['skipped']++;
                }
            } else {
                $insertStmt->execute([$email, $newsletterId, $now, $now, $now]);
                $historyStmt->execute([$email, $newsletterId, $now, json_encode(['source' => 'csv'])]);
                $stats['added']++;
            }
        }

        $nlDb->commit();
        fclose($handle);

        $importStats = $stats;
        $message = 'Import complete.';
        $messageType = 'success';
    } catch (Exception $e) {
        if ($nlDb->inTransaction()) {
            $nlDb->rollBack();
        }
        $message = $e->getMessage();
        $messageType = 'danger';
    }
}

$page_title = 'Import Subscribers — ' . htmlspecialchars($newsletter['name']);
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/newsletters/">Newsletters</a></li>
            <li class="breadcrumb-item"><a href="<?= $base ?>/newsletters/newsletter_dashboard.php?newsletter_id=<?= htmlspecialchars((string)(int)$newsletterId) ?>"><?= htmlspecialchars($newsletter['name']) ?></a></li>
            <li class="breadcrumb-item active">Import CSV</li>
        </ol>
    </nav>

    <h1 class="h4 mb-4">Import Subscribers from CSV</h1>

    <?php if ($message) : ?>
        <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible" role="alert">
            <?= htmlspecialchars($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if ($importStats) : ?>
        <div class="card mb-4">
            <div class="card-header"><h2 class="h5 mb-0">Import Results</h2></div>
            <div class="card-body">
                <div class="row g-3 mb-3">
                    <div class="col-md-3">
                        <div class="card bg-body-tertiary-subtle"><div class="card-body text-center">
                            <p class="h3 mb-0"><?= $importStats['total'] ?></p><p class="small text-body-secondary mb-0">Processed</p>
                        </div></div>
                    </div>
                    <div class="col-md-3">
                        <div class="card bg-success-subtle"><div class="card-body text-center">
                            <p class="h3 mb-0"><?= $importStats['added'] ?></p><p class="small text-body-secondary mb-0">New</p>
                        </div></div>
                    </div>
                    <div class="col-md-3">
                        <div class="card bg-info-subtle"><div class="card-body text-center">
                            <p class="h3 mb-0"><?= $importStats['reactivated'] ?></p><p class="small text-body-secondary mb-0">Reactivated</p>
                        </div></div>
                    </div>
                    <div class="col-md-3">
                        <div class="card bg-warning-subtle"><div class="card-body text-center">
                            <p class="h3 mb-0"><?= $importStats['skipped'] + $importStats['invalid'] + $importStats['skipped_unsubscribed'] ?></p><p class="small text-body-secondary mb-0">Skipped / Invalid</p>
                        </div></div>
                    </div>
                    <?php if ($importStats['skipped_unsubscribed'] > 0) : ?>
                    <div class="col-12 mt-2">
                        <div class="alert alert-info-subtle border-info-subtle small mb-0">
                            <strong><?= $importStats['skipped_unsubscribed'] ?></strong> previously unsubscribed email(s) were skipped to respect their opt-out preference.
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($importStats['errors'])) : ?>
                    <div class="alert alert-warning-subtle border-warning-subtle">
                        <strong>Errors (first 10):</strong>
                        <ul class="mb-0 small">
                            <?php foreach ($importStats['errors'] as $err) : ?>
                                <li><?= htmlspecialchars($err) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <div class="row">
        <div class="col-md-8">
            <div class="card">
                <div class="card-header"><h2 class="h5 mb-0">Upload CSV File</h2></div>
                <div class="card-body">
                    <form method="post" enctype="multipart/form-data">
                        <?= csrfField() ?>
                        <div class="mb-3">
                            <label for="csv_file" class="form-label">CSV File</label>
                            <input type="file" class="form-control" id="csv_file" name="csv_file" accept=".csv" required>
                            <div class="form-text">Maximum file size: 5 MB. The email column is detected automatically.</div>
                        </div>
                        <button type="submit" class="btn btn-primary"><i class="bi bi-upload"></i> Upload and Import</button>
                        <a href="<?= $base ?>/newsletters/newsletter_dashboard.php?newsletter_id=<?= htmlspecialchars((string)(int)$newsletterId) ?>" class="btn btn-outline-secondary">Cancel</a>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card bg-info-subtle">
                <div class="card-body">
                    <h2 class="h6">CSV Format</h2>
                    <p class="small">Your CSV file should have a column with email addresses. The column is detected automatically by scanning for headers like:</p>
                    <ul class="small">
                        <li><code>Email</code>, <code>Email Address</code>, <code>E-mail</code></li>
                        <li><code>Mail</code>, <code>Subscriber</code>, <code>email_address</code></li>
                    </ul>
                    <p class="small">The email column can be in any position. Other columns are ignored.</p>

                    <p class="small mb-2"><strong>Example:</strong></p>
                    <pre class="small bg-body-tertiary p-2 rounded mb-0">Name,Email Address,Department
Jane Smith,jane@example.com,HR
Bob Jones,bob@example.com,IT</pre>

                    <hr>
                    <p class="small mb-0"><strong>Behaviour:</strong> Duplicates are skipped. Previously unsubscribed emails are preserved (not reactivated). Duplicates within the file are also handled.</p>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
