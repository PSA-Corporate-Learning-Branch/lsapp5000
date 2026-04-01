<?php

/**
 * Import Verification Dashboard
 *
 * Web-accessible page that verifies CSV/JSON source data was correctly
 * imported into the SQLite database. Displays results in a Bootstrap-styled
 * dashboard with color-coded status indicators.
 *
 * Access: Superadmin only (role_level >= 2)
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/import_verifier.php';

requireAuth(2);

$base = APP_BASE_PATH;
$page_title = 'Import Verification';

// Run verification when requested
$results = null;
$summary = null;
$singleTable = null;
$verbose = false;
$ran = false;

if (isset($_GET['run'])) {
    $ran = true;
    $singleTable = !empty($_GET['table']) ? $_GET['table'] : null;
    $verbose = isset($_GET['verbose']);
    $results = runAllVerifications($db, $singleTable, $verbose);
    $summary = computeSummary($results);
}

// Get available tables for the filter dropdown
$mappings = getImportMappings();
$availableTables = array_map(fn($m) => $m['table'], $mappings);

require_once __DIR__ . '/includes/header.php';
?>

<main class="container-fluid px-4 py-3">
    <div class="d-flex align-items-center justify-content-between mb-3">
        <div>
            <h1 class="h3 mb-1">Import Verification</h1>
            <p class="text-body-secondary mb-0">Verify that CSV/JSON source data was correctly imported into the database.</p>
        </div>
        <div>
            <a href="<?= $base ?>/admin.php" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-arrow-left"></i> Admin
            </a>
        </div>
    </div>

    <!-- Run controls -->
    <div class="card mb-4">
        <div class="card-body">
            <form method="get" class="row g-3 align-items-end">
                <input type="hidden" name="run" value="1">
                <div class="col-auto">
                    <label for="table" class="form-label">Table (optional)</label>
                    <select name="table" id="table" class="form-select form-select-sm">
                        <option value="">All tables</option>
                        <?php foreach ($availableTables as $t): ?>
                            <option value="<?= htmlspecialchars($t) ?>" <?= $singleTable === $t ? 'selected' : '' ?>>
                                <?= htmlspecialchars($t) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto">
                    <div class="form-check mb-1">
                        <input type="checkbox" name="verbose" id="verbose" class="form-check-input" value="1" <?= $verbose ? 'checked' : '' ?>>
                        <label for="verbose" class="form-check-label">Verbose (show all mismatches)</label>
                    </div>
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-primary btn-sm">
                        <i class="bi bi-play-fill"></i> Run Verification
                    </button>
                </div>
                <div class="col-auto">
                    <span class="text-body-secondary small">
                        Data dir: <code><?= htmlspecialchars(IMPORT_DATA_DIR) ?></code>
                    </span>
                </div>
            </form>
        </div>
    </div>

    <?php if ($ran && $results !== null && $summary !== null): ?>

    <!-- Summary bar -->
    <?php
        $overallClass = match ($summary['overall']) {
            'PASS' => 'success',
            'WARN' => 'warning',
            'FAIL' => 'danger',
            default => 'secondary',
        };
        $overallIcon = match ($summary['overall']) {
            'PASS' => 'bi-check-circle-fill',
            'WARN' => 'bi-exclamation-triangle-fill',
            'FAIL' => 'bi-x-circle-fill',
            default => 'bi-question-circle',
        };
    ?>
    <div class="alert alert-<?= $overallClass ?>-subtle border-<?= $overallClass ?> d-flex align-items-center mb-4">
        <i class="bi <?= $overallIcon ?> me-2 fs-5"></i>
        <div>
            <strong>Overall: <?= $summary['overall'] ?></strong>
            &mdash;
            <?= $summary['passed'] ?> passed,
            <?= $summary['warned'] ?> warnings,
            <?= $summary['failed'] ?> failed,
            <?= $summary['skipped'] ?> skipped
            <span class="text-body-secondary ms-2">(<?= date('Y-m-d H:i:s') ?>)</span>
        </div>
    </div>

    <!-- Summary table -->
    <div class="card mb-4">
        <div class="card-header">
            <h2 class="h6 mb-0">Summary</h2>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead>
                    <tr>
                        <th>Table</th>
                        <th>Source</th>
                        <th class="text-end">Source Rows</th>
                        <th class="text-end">DB Rows</th>
                        <th class="text-end">Verified</th>
                        <th class="text-end">Mismatches</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($results as $r):
                        $rowClass = match ($r['status']) {
                            'PASS' => '',
                            'WARN' => 'table-warning',
                            'FAIL', 'ERROR' => 'table-danger',
                            'MISSING' => 'table-secondary',
                            default => '',
                        };
                        $badgeClass = match ($r['status']) {
                            'PASS' => 'text-bg-success',
                            'WARN' => 'text-bg-warning',
                            'FAIL', 'ERROR' => 'text-bg-danger',
                            'MISSING' => 'text-bg-secondary',
                            default => 'text-bg-secondary',
                        };
                        $mismatchTotal = $r['mismatchesTruncated'] ?? count($r['mismatches']);
                    ?>
                    <tr class="<?= $rowClass ?>">
                        <td>
                            <a href="#detail-<?= htmlspecialchars($r['table']) ?>"><?= htmlspecialchars($r['table']) ?></a>
                        </td>
                        <td><code class="small"><?= htmlspecialchars($r['source']) ?></code></td>
                        <td class="text-end"><?= number_format($r['uniquePKs']) ?></td>
                        <td class="text-end"><?= number_format($r['dbRows']) ?></td>
                        <td class="text-end"><?= number_format($r['fieldVerified']) ?></td>
                        <td class="text-end"><?= $mismatchTotal ?></td>
                        <td><span class="badge <?= $badgeClass ?>"><?= $r['status'] ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Detailed results per table -->
    <?php foreach ($results as $r): ?>
    <?php
        $cardBorder = match ($r['status']) {
            'PASS' => 'border-success',
            'WARN' => 'border-warning',
            'FAIL', 'ERROR' => 'border-danger',
            'MISSING' => 'border-secondary',
            default => '',
        };
        $headerBg = match ($r['status']) {
            'PASS' => 'bg-success-subtle',
            'WARN' => 'bg-warning-subtle',
            'FAIL', 'ERROR' => 'bg-danger-subtle',
            'MISSING' => 'bg-body-secondary',
            default => '',
        };
        $badgeClass = match ($r['status']) {
            'PASS' => 'text-bg-success',
            'WARN' => 'text-bg-warning',
            'FAIL', 'ERROR' => 'text-bg-danger',
            'MISSING' => 'text-bg-secondary',
            default => 'text-bg-secondary',
        };
    ?>
    <div class="card mb-3 <?= $cardBorder ?>" id="detail-<?= htmlspecialchars($r['table']) ?>">
        <div class="card-header <?= $headerBg ?> d-flex justify-content-between align-items-center">
            <h3 class="h6 mb-0">
                <?= htmlspecialchars($r['table']) ?>
                <span class="text-body-secondary fw-normal ms-2"><?= htmlspecialchars($r['source']) ?></span>
            </h3>
            <span class="badge <?= $badgeClass ?>"><?= $r['status'] ?></span>
        </div>
        <div class="card-body">
            <?php if ($r['status'] === 'MISSING'): ?>
                <p class="text-body-secondary mb-0">Source file not found: <code><?= htmlspecialchars($r['source']) ?></code></p>
            <?php elseif ($r['status'] === 'ERROR'): ?>
                <p class="text-danger mb-0"><?= htmlspecialchars($r['error']) ?></p>
            <?php else: ?>
                <div class="row g-3 mb-3">
                    <div class="col-auto">
                        <div class="border rounded p-2 px-3 text-center">
                            <div class="small text-body-secondary">Source Rows</div>
                            <div class="fw-semibold"><?= number_format($r['sourceRows']) ?></div>
                        </div>
                    </div>
                    <div class="col-auto">
                        <div class="border rounded p-2 px-3 text-center">
                            <div class="small text-body-secondary">Unique PKs</div>
                            <div class="fw-semibold"><?= number_format($r['uniquePKs']) ?></div>
                        </div>
                    </div>
                    <div class="col-auto">
                        <div class="border rounded p-2 px-3 text-center <?= $r['rowCountMatch'] ? 'border-success' : 'border-danger' ?>">
                            <div class="small text-body-secondary">DB Rows</div>
                            <div class="fw-semibold"><?= number_format($r['dbRows']) ?></div>
                        </div>
                    </div>
                    <div class="col-auto">
                        <div class="border rounded p-2 px-3 text-center">
                            <div class="small text-body-secondary">Columns</div>
                            <div class="fw-semibold"><?= $r['columnsMapped'] ?>/<?= $r['columnsTotal'] ?></div>
                        </div>
                    </div>
                    <div class="col-auto">
                        <div class="border rounded p-2 px-3 text-center">
                            <div class="small text-body-secondary">Verified</div>
                            <div class="fw-semibold"><?= number_format($r['fieldVerified']) ?>/<?= number_format($r['fieldChecks']) ?></div>
                        </div>
                    </div>
                    <?php if (isset($r['relatedTable']) && $r['relatedTable']): ?>
                    <div class="col-auto">
                        <div class="border rounded p-2 px-3 text-center <?= $r['relatedMatch'] ? 'border-success' : 'border-danger' ?>">
                            <div class="small text-body-secondary"><?= htmlspecialchars($r['relatedTable']) ?></div>
                            <div class="fw-semibold"><?= $r['relatedSourceRows'] ?> / <?= $r['relatedDbRows'] ?></div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($r['columnsDropped'])): ?>
                <p class="small text-body-secondary mb-2">
                    <strong>Unmapped columns:</strong> <?= htmlspecialchars(implode(', ', $r['columnsDropped'])) ?>
                </p>
                <?php endif; ?>

                <?php
                    $mismatchTotal = $r['mismatchesTruncated'] ?? count($r['mismatches']);
                ?>

                <?php if ($mismatchTotal > 0): ?>
                <h4 class="h6 mt-3">Mismatches (<?= $mismatchTotal ?>)</h4>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered small mb-2">
                        <thead>
                            <tr>
                                <th>Primary Key</th>
                                <th>Column</th>
                                <th>Source Value</th>
                                <th>DB Value</th>
                                <th>Note</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($r['mismatches'] as $m): ?>
                            <tr class="<?= !empty($m['note']) ? 'table-warning' : 'table-danger' ?>">
                                <td><code><?= htmlspecialchars($m['pk']) ?></code></td>
                                <td><?= htmlspecialchars($m['column']) ?></td>
                                <td><code><?= $m['csv'] === null ? '<em>NULL</em>' : htmlspecialchars(mb_substr((string)$m['csv'], 0, 80)) ?></code></td>
                                <td><code><?= $m['db'] === null ? '<em>NULL</em>' : htmlspecialchars(mb_substr((string)$m['db'], 0, 80)) ?></code></td>
                                <td><?= !empty($m['note']) ? '<span class="text-warning-emphasis">' . htmlspecialchars($m['note']) . '</span>' : '' ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php if (isset($r['mismatchesTruncated']) && $r['mismatchesTruncated'] > count($r['mismatches'])): ?>
                    <p class="small text-body-secondary">
                        Showing <?= count($r['mismatches']) ?> of <?= $r['mismatchesTruncated'] ?>. Enable verbose mode to see all.
                    </p>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if (!empty($r['duplicates'])): ?>
                <?php $dupTotal = $r['duplicatesTruncated'] ?? count($r['duplicates']); ?>
                <h4 class="h6 mt-3">Duplicate PKs (<?= $dupTotal ?>)</h4>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered small mb-2">
                        <thead>
                            <tr>
                                <th>PK Value</th>
                                <th>First Seen (row)</th>
                                <th>Duplicate (row)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($r['duplicates'] as $d): ?>
                            <tr>
                                <td><code><?= htmlspecialchars($d['pk']) ?></code></td>
                                <td><?= $d['firstRow'] ?></td>
                                <td><?= $d['dupRow'] ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php if (isset($r['duplicatesTruncated']) && $r['duplicatesTruncated'] > count($r['duplicates'])): ?>
                    <p class="small text-body-secondary">
                        Showing <?= count($r['duplicates']) ?> of <?= $r['duplicatesTruncated'] ?>. Enable verbose mode to see all.
                    </p>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if (!empty($r['fkIssues'])): ?>
                <h4 class="h6 mt-3">Foreign Key Issues</h4>
                <ul class="list-unstyled small mb-0">
                    <?php foreach ($r['fkIssues'] as $fk): ?>
                    <li class="text-danger">
                        <i class="bi bi-exclamation-triangle"></i>
                        <strong><?= htmlspecialchars($fk['column']) ?></strong>
                        &rarr; <?= htmlspecialchars($fk['refTable']) ?>.<?= htmlspecialchars($fk['refCol']) ?>:
                        <?= $fk['count'] ?> orphaned row<?= $fk['count'] !== 1 ? 's' : '' ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>

    <?php elseif (!$ran): ?>
    <div class="card">
        <div class="card-body text-center py-5 text-body-secondary">
            <i class="bi bi-database-check fs-1 d-block mb-3"></i>
            <p>Click <strong>Run Verification</strong> to compare source data files against the database.</p>
            <p class="small">This checks row counts, column coverage, primary key integrity, field values, and foreign key references for all imported CSV and JSON files.</p>
        </div>
    </div>
    <?php endif; ?>

</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
