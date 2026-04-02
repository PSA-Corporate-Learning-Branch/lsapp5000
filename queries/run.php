<?php

/**
 * Run Saved Query
 * Execute a saved query with optional parameters and display results.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/includes/query_helpers.php';

requireAuth(true);

$base = APP_BASE_PATH;

$id = (int)($_GET['id'] ?? 0);
if (!$id) {
    header('Location: ' . $base . '/queries/');
    exit;
}

$query = $db->prepare("SELECT * FROM saved_queries WHERE id = ?");
$query->execute([$id]);
$query = $query->fetch();

if (!$query) {
    header('Location: ' . $base . '/queries/');
    exit;
}

$flash = $_SESSION['sq_flash'] ?? null;
unset($_SESSION['sq_flash']);

$paramDefs = json_decode($query['parameters_json'] ?? '[]', true) ?: [];
$hasParams = !empty($paramDefs);

// Collect parameter values from GET
$paramValues = [];
$paramsProvided = true;
foreach ($paramDefs as $def) {
    $val = $_GET['p_' . $def['name']] ?? null;
    if ($val === null || $val === '') {
        if ($def['default'] !== '') {
            $val = $def['default'];
        } else {
            $paramsProvided = false;
        }
    }
    $paramValues[$def['name']] = $val ?? '';
}

// Execute query if all params are provided (or no params needed)
$results = null;
$columns = [];
$rowCount = 0;
$error = null;
$executionTime = null;
$displayLimit = 1000;

if (!$hasParams || $paramsProvided) {
    try {
        $roDb = getReadOnlyDb();
        $start = microtime(true);
        $stmt = executeQuery($roDb, $query['sql_text'], $paramValues, $displayLimit + 1);
        $results = $stmt->fetchAll();
        $executionTime = round((microtime(true) - $start) * 1000, 1);
        $rowCount = count($results);

        if ($rowCount > 0) {
            $columns = array_keys($results[0]);
        }

        // Truncate display to limit
        $truncated = $rowCount > $displayLimit;
        if ($truncated) {
            $results = array_slice($results, 0, $displayLimit);
        }
    } catch (PDOException $e) {
        $error = $e->getMessage();
    }
}

// Build CSV export URL
$csvParams = ['id' => $id];
foreach ($paramValues as $k => $v) {
    $csvParams['p_' . $k] = $v;
}
$csvUrl = $base . '/queries/export_csv.php?' . http_build_query($csvParams);
$xlsxUrl = $base . '/queries/export_xlsx.php?' . http_build_query($csvParams);

$page_title = 'Run: ' . $query['name'];
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <div class="row justify-content-center">
        <div class="col-lg-12">

            <?php if ($flash) : ?>
                <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>" role="alert">
                    <?= htmlspecialchars($flash['message']) ?>
                </div>
            <?php endif; ?>

            <nav aria-label="Breadcrumb">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="<?= $base ?>/queries/">Saved Queries</a></li>
                    <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($query['name']) ?></li>
                </ol>
            </nav>

            <div class="bg-body-secondary-subtle p-4 rounded mb-4">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <h1 class="mb-1"><?= htmlspecialchars($query['name']) ?></h1>
                        <?php if ($query['description']) : ?>
                            <p class="text-body-secondary mb-1"><?= htmlspecialchars($query['description']) ?></p>
                        <?php endif; ?>
                        <p class="text-body-secondary small mb-0">
                            Created by <?= htmlspecialchars($query['created_by']) ?>
                            on <?= date('M j, Y', strtotime($query['created_at'])) ?>
                            <?php if ($query['updated_by']) : ?>
                                &middot; Updated by <?= htmlspecialchars($query['updated_by']) ?>
                            <?php endif; ?>
                        </p>
                    </div>
                    <div class="d-flex gap-2">
                        <a href="<?= $base ?>/queries/edit.php?id=<?= htmlspecialchars((string)$id) ?>" class="btn btn-outline-secondary btn-sm"> <?php // nosemgrep ?>
                            <i class="bi bi-pencil me-1" aria-hidden="true"></i> Edit
                        </a>
                        <?php if ($results !== null && $rowCount > 0) : ?>
                            <a href="<?= htmlspecialchars($csvUrl) ?>" class="btn btn-outline-secondary btn-sm">
                                <i class="bi bi-filetype-csv me-1" aria-hidden="true"></i> CSV
                            </a>
                            <a href="<?= htmlspecialchars($xlsxUrl) ?>" class="btn btn-outline-success btn-sm">
                                <i class="bi bi-file-earmark-spreadsheet me-1" aria-hidden="true"></i> Excel
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- SQL Preview -->
            <details class="mb-4">
                <summary class="text-body-secondary small">View SQL</summary>
                <pre class="bg-body-tertiary p-3 rounded mt-2 small"><code><?= htmlspecialchars($query['sql_text']) ?></code></pre>
            </details>

            <!-- Parameter Form -->
            <?php if ($hasParams) : ?>
            <form method="get" class="card mb-4">
                <input type="hidden" name="id" value="<?= htmlspecialchars((string)$id) ?>">
                <div class="card-header">
                    <h2 class="h6 mb-0">Parameters</h2>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <?php foreach ($paramDefs as $def) :
                            $currentVal = $paramValues[$def['name']] ?? $def['default'];
                            ?>
                        <div class="col-md-4">
                            <label for="p_<?= htmlspecialchars($def['name']) ?>" class="form-label fw-semibold">
                                <?= htmlspecialchars($def['label']) ?>
                            </label>
                            <?php if ($def['type'] === 'select' && $def['options']) :
                                $options = array_filter(array_map('trim', explode("\n", $def['options'])));
                                ?>
                            <select class="form-select" id="p_<?= htmlspecialchars($def['name']) ?>" name="p_<?= htmlspecialchars($def['name']) ?>">
                                <option value="">— Select —</option>
                                <?php foreach ($options as $opt) : ?>
                                <option value="<?= htmlspecialchars($opt) ?>" <?= $currentVal === $opt ? 'selected' : '' ?>><?= htmlspecialchars($opt) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php elseif ($def['type'] === 'date') : ?>
                            <input type="date" class="form-control" id="p_<?= htmlspecialchars($def['name']) ?>"
                                   name="p_<?= htmlspecialchars($def['name']) ?>" value="<?= htmlspecialchars($currentVal) ?>">
                            <?php else : ?>
                            <input type="text" class="form-control" id="p_<?= htmlspecialchars($def['name']) ?>"
                                   name="p_<?= htmlspecialchars($def['name']) ?>" value="<?= htmlspecialchars($currentVal) ?>"
                                   placeholder="<?= htmlspecialchars($def['default'] ?: $def['name']) ?>">
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="card-footer">
                    <button type="submit" class="btn btn-primary btn-sm">
                        <i class="bi bi-play-fill me-1" aria-hidden="true"></i> Run Query
                    </button>
                </div>
            </form>
            <?php endif; ?>

            <!-- Error -->
            <?php if ($error) : ?>
                <div class="alert alert-danger" role="alert">
                    <strong>Query error:</strong> <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>

            <!-- Results -->
            <?php if ($results !== null && $error === null) : ?>
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span>
                        <?= htmlspecialchars(number_format($rowCount)) ?> row<?= $rowCount !== 1 ? 's' : '' ?>
                        <?php if ($truncated ?? false) : ?>
                            <span class="text-warning-emphasis">(showing first <?= number_format($displayLimit) ?>)</span>
                        <?php endif; ?>
                        <?php if ($executionTime !== null) : ?>
                            &middot; <?= $executionTime ?> ms
                        <?php endif; ?>
                    </span>
                    <?php if ($rowCount > 0) : ?>
                        <a href="<?= htmlspecialchars($csvUrl) ?>" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-filetype-csv me-1" aria-hidden="true"></i> CSV
                        </a>
                        <a href="<?= htmlspecialchars($xlsxUrl) ?>" class="btn btn-outline-success btn-sm">
                            <i class="bi bi-file-earmark-spreadsheet me-1" aria-hidden="true"></i> Excel
                        </a>
                    <?php endif; ?>
                </div>
                <div class="card-body p-0">
                    <?php if ($rowCount === 0) : ?>
                        <div class="text-center text-body-secondary py-4">No results.</div>
                    <?php else : ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <?php foreach ($columns as $col) : ?>
                                    <th class="ps-3"><?= htmlspecialchars($col) ?></th>
                                    <?php endforeach; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($results as $row) : ?>
                                <tr>
                                    <?php foreach ($row as $value) : ?>
                                    <td class="ps-3"><?= htmlspecialchars($value ?? '') ?></td>
                                    <?php endforeach; ?>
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

<?php include __DIR__ . '/../includes/footer.php'; ?>
