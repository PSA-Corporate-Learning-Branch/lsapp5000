<?php

/**
 * Create Saved Query
 * Standard layout with schema browser sidebar and query editor.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/includes/query_helpers.php';

requireAuth(true);

$base = APP_BASE_PATH;

// Flash message and form data from failed validation
$flash = $_SESSION['sq_flash'] ?? null;
unset($_SESSION['sq_flash']);
$form = $_SESSION['sq_form'] ?? [];
unset($_SESSION['sq_form']);

$name = $form['name'] ?? '';
$description = $form['description'] ?? '';
$sqlText = $form['sql_text'] ?? '';

// Handle snippet insertion (no-JS query builder)
$insertAction = $_GET['insert'] ?? '';
if ($insertAction && isset($_GET['sql_text'])) {
    $sqlText = $_GET['sql_text'];
    $name = $_GET['name'] ?? '';
    $description = $_GET['description'] ?? '';

    $snipTable = preg_replace('/[^a-zA-Z0-9_]/', '', $_GET['table'] ?? '');
    $snipCol = preg_replace('/[^a-zA-Z0-9_]/', '', $_GET['col'] ?? '');

    $snippet = match ($insertAction) {
        'select_all' => "SELECT * FROM $snipTable\n",
        'column' => $snipCol,
        default => '',
    };

    if ($snippet) {
        $sqlText = rtrim($sqlText) . ($sqlText ? "\n" : '') . $snippet;
    }
}

// Detect parameters if SQL is present
$paramNames = $sqlText ? extractParameters($sqlText) : [];
$paramDefs = buildParameterDefinitions($paramNames);

// Restore param config from form data if available
foreach ($paramDefs as &$def) {
    $pName = $def['name'];
    if (isset($form['param_label_' . $pName])) {
        $def['label'] = $form['param_label_' . $pName];
        $def['type'] = $form['param_type_' . $pName] ?? 'text';
        $def['default'] = $form['param_default_' . $pName] ?? '';
        $def['options'] = $form['param_options_' . $pName] ?? '';
    }
}
unset($def);

// Load schema for the browser
$schema = getDatabaseSchema($db);

// Build snippet URL preserving current form state
$snippetUrlFn = function (string $action, array $extra = []) use ($base, $sqlText, $name, $description): string {
    $params = array_merge([
        'insert' => $action,
        'sql_text' => $sqlText,
        'name' => $name,
        'description' => $description,
    ], $extra);
    return $base . '/queries/create.php?' . http_build_query($params);
};

$page_title = 'New Query';
include __DIR__ . '/../includes/header.php';
?>

<style>
.schema-browser { max-height: calc(100vh - 200px); overflow-y: auto; }
.schema-browser details summary { cursor: pointer; padding: 0.25rem 0; }
.schema-browser .col-list { font-size: 0.8rem; }
.schema-browser .col-list td { padding: 0.15rem 0.5rem; }
.schema-browser .col-type { color: var(--bs-secondary-color); font-style: italic; }
.schema-browser .col-pk { font-weight: bold; }
.snippet-link { font-size: 0.75rem; text-decoration: none; }
</style>

<div class="container-fluid">
    <div class="row">
        <!-- Schema Browser Sidebar -->
        <div class="col-md-3 bg-body-tertiary-subtle border-end p-4" style="min-height: 100vh;">
            <?php include __DIR__ . '/includes/schema_browser.php'; ?>
        </div>

        <!-- Main Content -->
        <div class="col p-4">
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <nav aria-label="Breadcrumb">
                    <ol class="breadcrumb mb-1">
                        <li class="breadcrumb-item"><a href="<?= $base ?>/queries/">Saved Queries</a></li>
                        <li class="breadcrumb-item active" aria-current="page">New Query</li>
                    </ol>
                </nav>
                <h1 class="mb-0">New Query</h1>
            </div>

            <?php if ($flash) : ?>
                <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>" role="alert">
                    <?= htmlspecialchars($flash['message']) ?>
                </div>
            <?php endif; ?>

            <form method="post" action="<?= $base ?>/queries/controller.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create">

                <div class="row mb-3">
                    <div class="col-md-6">
                        <label for="name" class="form-label fw-semibold">Name</label>
                        <input type="text" class="form-control" id="name" name="name" required
                               value="<?= htmlspecialchars($name) ?>" placeholder="e.g., Active People by Team">
                    </div>
                    <div class="col-md-6">
                        <label for="description" class="form-label fw-semibold">Description</label>
                        <input type="text" class="form-control" id="description" name="description"
                               value="<?= htmlspecialchars($description) ?>" placeholder="What does this query return?">
                    </div>
                </div>

                <div class="mb-3">
                    <label for="sql_text" class="form-label fw-semibold">SQL Query</label>
                    <p class="form-text mb-2">
                        SELECT queries only. Use <code>{param_name}</code> for parameters.
                        Click table and column names in the schema browser to insert snippets.
                    </p>
                    <textarea class="form-control font-monospace" id="sql_text" name="sql_text" rows="15" required
                              placeholder="SELECT Name, Email, Role&#10;FROM people&#10;WHERE Status = {status}"><?= htmlspecialchars($sqlText) ?></textarea>
                </div>

                <?php if (!empty($paramDefs)) : ?>
                <div class="card mb-3">
                    <div class="card-header">
                        <h2 class="h6 mb-0">Parameters (<?= count($paramDefs) ?>)</h2>
                    </div>
                    <div class="card-body">
                        <p class="form-text mb-3">Configure how each parameter appears when running the query.</p>
                        <?php foreach ($paramDefs as $def) : ?>
                        <div class="row mb-3 align-items-end">
                            <div class="col-md-2">
                                <label class="form-label small fw-semibold"><code>{<?= htmlspecialchars($def['name']) ?>}</code></label>
                            </div>
                            <div class="col-md-3">
                                <label for="param_label_<?= htmlspecialchars($def['name']) ?>" class="form-label small">Label</label>
                                <input type="text" class="form-control form-control-sm"
                                       id="param_label_<?= htmlspecialchars($def['name']) ?>"
                                       name="param_label_<?= htmlspecialchars($def['name']) ?>"
                                       value="<?= htmlspecialchars($def['label']) ?>">
                            </div>
                            <div class="col-md-2">
                                <label for="param_type_<?= htmlspecialchars($def['name']) ?>" class="form-label small">Type</label>
                                <select class="form-select form-select-sm"
                                        id="param_type_<?= htmlspecialchars($def['name']) ?>"
                                        name="param_type_<?= htmlspecialchars($def['name']) ?>">
                                    <option value="text" <?= $def['type'] === 'text' ? 'selected' : '' ?>>Text</option>
                                    <option value="select" <?= $def['type'] === 'select' ? 'selected' : '' ?>>Dropdown</option>
                                    <option value="date" <?= $def['type'] === 'date' ? 'selected' : '' ?>>Date</option>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label for="param_default_<?= htmlspecialchars($def['name']) ?>" class="form-label small">Default</label>
                                <input type="text" class="form-control form-control-sm"
                                       id="param_default_<?= htmlspecialchars($def['name']) ?>"
                                       name="param_default_<?= htmlspecialchars($def['name']) ?>"
                                       value="<?= htmlspecialchars($def['default']) ?>">
                            </div>
                            <div class="col-md-3">
                                <label for="param_options_<?= htmlspecialchars($def['name']) ?>" class="form-label small">Options <span class="text-body-secondary">(one per line)</span></label>
                                <textarea class="form-control form-control-sm" rows="2"
                                          id="param_options_<?= htmlspecialchars($def['name']) ?>"
                                          name="param_options_<?= htmlspecialchars($def['name']) ?>"><?= htmlspecialchars($def['options']) ?></textarea>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check-lg me-1" aria-hidden="true"></i> Save Query
                    </button>
                    <a href="<?= $base ?>/queries/" class="btn btn-outline-secondary">Cancel</a>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
