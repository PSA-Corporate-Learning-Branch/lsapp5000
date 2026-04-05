<?php

/**
 * Newsletter Email Templates
 *
 * Manage reusable HTML email templates. Templates use placeholders:
 * {{newsletter_name}}, {{subject}}, {{content}}, {{feature_image}},
 * {{#feature_image}}...{{/feature_image}} (conditional block).
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

requireAuth(1);

$base = APP_BASE_PATH;
$nlDb = getNewsletterDb();

$message = '';
$messageType = '';

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'create') {
            $name = sanitizeText(trim($_POST['name'] ?? ''));
            $description = sanitizeText(trim($_POST['description'] ?? ''));
            $htmlTemplate = trim($_POST['html_template'] ?? '');

            if ($name === '' || $htmlTemplate === '') {
                throw new Exception('Name and HTML template are required.');
            }

            $nlDb->prepare("INSERT INTO newsletter_templates (name, description, html_template) VALUES (?, ?, ?)")
                ->execute([$name, $description, $htmlTemplate]);
            $message = "Template \"$name\" created.";
            $messageType = 'success';
        } elseif ($action === 'update') {
            $id = (int)($_POST['id'] ?? 0);
            $name = sanitizeText(trim($_POST['name'] ?? ''));
            $description = sanitizeText(trim($_POST['description'] ?? ''));
            $htmlTemplate = trim($_POST['html_template'] ?? '');

            if (!$id || $name === '' || $htmlTemplate === '') {
                throw new Exception('Name and HTML template are required.');
            }

            $nlDb->prepare("UPDATE newsletter_templates SET name = ?, description = ?, html_template = ?, updated_at = datetime('now', 'localtime') WHERE id = ?")
                ->execute([$name, $description, $htmlTemplate, $id]);
            $message = 'Template updated.';
            $messageType = 'success';
        } elseif ($action === 'set_default') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id) {
                $nlDb->exec("UPDATE newsletter_templates SET is_default = 0");
                $nlDb->prepare("UPDATE newsletter_templates SET is_default = 1 WHERE id = ?")->execute([$id]);
                $message = 'Default template updated.';
                $messageType = 'success';
            }
        } elseif ($action === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id) {
                $nlDb->prepare("DELETE FROM newsletter_templates WHERE id = ? AND is_default = 0")->execute([$id]);
                $message = 'Template deleted.';
                $messageType = 'success';
            }
        }
    } catch (Exception $e) {
        $message = $e->getMessage();
        $messageType = 'danger';
    }
}

// Load templates
$templates = $nlDb->query("SELECT * FROM newsletter_templates ORDER BY is_default DESC, name")->fetchAll();

// Editing?
$editId = (int)($_GET['edit'] ?? 0);
$editTemplate = null;
if ($editId) {
    $stmt = $nlDb->prepare("SELECT * FROM newsletter_templates WHERE id = ?");
    $stmt->execute([$editId]);
    $editTemplate = $stmt->fetch();
}

$page_title = 'Email Templates';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <div class="row justify-content-center">
        <div class="col-lg-10">

            <nav aria-label="breadcrumb" class="mb-3">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="<?= $base ?>/newsletters/">Emailer</a></li>
                    <li class="breadcrumb-item active">Email Templates</li>
                </ol>
            </nav>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>" role="alert">
                    <?= htmlspecialchars($message) ?>
                </div>
            <?php endif; ?>

            <div class="bg-body-secondary-subtle p-4 rounded mb-4">
                <h1 class="mb-1">Email Templates</h1>
                <p class="text-body-secondary mb-0">Reusable HTML wrappers for newsletter content. Templates use <code>{{content}}</code> for the email body.</p>
            </div>

            <!-- Template List -->
            <div class="card mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h6 mb-0"><?= count($templates) ?> Template<?= count($templates) !== 1 ? 's' : '' ?></h2>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($templates)) : ?>
                        <div class="text-center text-body-secondary py-4">No templates defined.</div>
                    <?php else : ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-3">Name</th>
                                    <th>Description</th>
                                    <th>Updated</th>
                                    <th><span class="visually-hidden">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($templates as $t) : ?>
                                <tr>
                                    <td class="ps-3">
                                        <?= htmlspecialchars($t['name']) ?>
                                        <?php if ($t['is_default']) : ?>
                                            <span class="badge bg-primary-subtle text-primary-emphasis ms-1">default</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="small text-body-secondary"><?= htmlspecialchars($t['description'] ?? '') ?></td>
                                    <td class="small"><?= date('M j, Y', strtotime($t['updated_at'])) ?></td>
                                    <td class="text-end text-nowrap">
                                        <a href="?edit=<?= $t['id'] ?>" class="btn btn-sm btn-outline-secondary">
                                            <i class="bi bi-pencil" aria-hidden="true"></i> Edit
                                        </a>
                                        <?php if (!$t['is_default']) : ?>
                                        <form method="post" class="d-inline ms-1">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="set_default">
                                            <input type="hidden" name="id" value="<?= $t['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-primary">Set Default</button>
                                        </form>
                                        <form method="post" class="d-inline ms-1">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= $t['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger">
                                                <i class="bi bi-trash" aria-hidden="true"></i>
                                            </button>
                                        </form>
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

            <!-- Create/Edit Form -->
            <div class="card">
                <div class="card-header">
                    <h2 class="h6 mb-0"><?= $editTemplate ? 'Edit Template' : 'New Template' ?></h2>
                </div>
                <div class="card-body">
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="<?= $editTemplate ? 'update' : 'create' ?>">
                        <?php if ($editTemplate) : ?>
                            <input type="hidden" name="id" value="<?= $editTemplate['id'] ?>">
                        <?php endif; ?>

                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="tpl-name" class="form-label fw-semibold">Name</label>
                                <input type="text" class="form-control" id="tpl-name" name="name" required
                                       value="<?= htmlspecialchars($editTemplate['name'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label for="tpl-desc" class="form-label fw-semibold">Description</label>
                                <input type="text" class="form-control" id="tpl-desc" name="description"
                                       value="<?= htmlspecialchars($editTemplate['description'] ?? '') ?>">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="tpl-html" class="form-label fw-semibold">HTML Template</label>
                            <p class="form-text mb-2">
                                Available placeholders:
                                <code>{{content}}</code> (required — rendered markdown body),
                                <code>{{newsletter_name}}</code>,
                                <code>{{subject}}</code>,
                                <code>{{feature_image}}</code> (image URL),
                                <code>{{#feature_image}}...{{/feature_image}}</code> (conditional block — only rendered if image is set)
                            </p>
                            <textarea class="form-control font-monospace" id="tpl-html" name="html_template" rows="20" required><?= htmlspecialchars($editTemplate['html_template'] ?? '') ?></textarea>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-check-lg me-1" aria-hidden="true"></i> <?= $editTemplate ? 'Save Changes' : 'Create Template' ?>
                            </button>
                            <?php if ($editTemplate) : ?>
                                <a href="<?= $base ?>/newsletters/templates.php" class="btn btn-outline-secondary">Cancel</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
