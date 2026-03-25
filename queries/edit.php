<?php

/**
 * Edit Saved Query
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
$form = $_SESSION['sq_form'] ?? [];
unset($_SESSION['sq_form']);

$name = $form['name'] ?? $query['name'];
$description = $form['description'] ?? $query['description'];
$sqlText = $form['sql_text'] ?? $query['sql_text'];

$existingDefs = json_decode($query['parameters_json'] ?? '[]', true) ?: [];
$paramNames = extractParameters($sqlText);
$paramDefs = buildParameterDefinitions($paramNames, $existingDefs);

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

$page_title = 'Edit: ' . $query['name'];
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <div class="row justify-content-center">
        <div class="col-lg-10">

            <?php if ($flash) : ?>
                <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>" role="alert">
                    <?= htmlspecialchars($flash['message']) ?>
                </div>
            <?php endif; ?>

            <nav aria-label="Breadcrumb">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="<?= $base ?>/queries/">Saved Queries</a></li>
                    <li class="breadcrumb-item active" aria-current="page">Edit</li>
                </ol>
            </nav>

            <h1 class="mb-4">Edit Query</h1>

            <form method="post" action="<?= $base ?>/queries/controller.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="id" value="<?= htmlspecialchars((string)$id) ?>"> <?php // nosemgrep ?>

                <div class="mb-3">
                    <label for="name" class="form-label fw-semibold">Name</label>
                    <input type="text" class="form-control" id="name" name="name" required
                           value="<?= htmlspecialchars($name) ?>">
                </div>

                <div class="mb-3">
                    <label for="description" class="form-label fw-semibold">Description</label>
                    <input type="text" class="form-control" id="description" name="description"
                           value="<?= htmlspecialchars($description) ?>">
                </div>

                <div class="mb-3">
                    <label for="sql_text" class="form-label fw-semibold">SQL Query</label>
                    <p class="form-text mb-2">
                        SELECT queries only. Use <code>{param_name}</code> for parameters.
                    </p>
                    <textarea class="form-control font-monospace" id="sql_text" name="sql_text" rows="12" required><?= htmlspecialchars($sqlText) ?></textarea>
                </div>

                <?php if (!empty($paramDefs)) : ?>
                <div class="card mb-3">
                    <div class="card-header">
                        <h2 class="h6 mb-0">Parameters (<?= count($paramDefs) ?>)</h2>
                    </div>
                    <div class="card-body">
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
                        <i class="bi bi-check-lg me-1" aria-hidden="true"></i> Save Changes
                    </button>
                    <a href="<?= $base ?>/queries/run.php?id=<?= htmlspecialchars((string)$id) ?>" class="btn btn-outline-secondary">Cancel</a>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
