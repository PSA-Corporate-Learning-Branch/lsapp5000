<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth(1);

$base = APP_BASE_PATH;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $name = sanitizeText($_POST['name'] ?? '');
    $status = $_POST['status'] ?? 'active';
    $type = $_POST['type'] ?? 'development';
    $description = sanitizeText($_POST['description'] ?? '');
    $url = trim($_POST['url'] ?? '');
    $contactName = sanitizeText($_POST['contact_name'] ?? '');
    $contactEmail = trim($_POST['contact_email'] ?? '');

    $errors = array_merge($errors, requireFields(['name' => $name], ['name' => 'Partner name']));
    if ($status && !in_array($status, ['active', 'inactive'])) {
        $errors[] = 'Invalid status.';
    }
    if ($type && !in_array($type, ['development', 'external', 'government'])) {
        $errors[] = 'Invalid type.';
    }

    if (empty($errors)) {
        $stmt = $db->prepare("
            INSERT INTO development_partners (name, status, type, description, url, contact_name, contact_email)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$name, $status, $type, $description ?: null, $url ?: null, $contactName ?: null, $contactEmail ?: null]);

        header("Location: $base/partners-development/?created");
        exit;
    }
}
// Preserve form values on error
$name = $name ?? '';
$status = $status ?? 'active';
$type = $type ?? 'development';
$description = $description ?? '';
$url = $url ?? '';
$contactName = $contactName ?? '';
$contactEmail = $contactEmail ?? '';

$page_title = 'Add Development Partner';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-lg-6 offset-lg-3 p-4">
            <p class="mb-3">
                <a href="<?= $base ?>/partners-development/" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Back to Development Partners</a>
            </p>

            <h1 class="mb-4">Add Development Partner</h1>

            <?php if (!empty($errors)) : ?>
                <div class="alert alert-danger">
                    <ul class="mb-0">
                        <?php foreach ($errors as $error) : ?>
                            <li><?= htmlspecialchars($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <div class="card">
                <div class="card-body">
                    <form method="post">
                        <?= csrfField() ?>

                        <h2 class="h6 text-body-secondary mb-3">Partner Information</h2>

                        <div class="mb-3">
                            <label for="name" class="form-label">Partner Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="name" name="name" value="<?= htmlspecialchars($name) ?>" required>
                        </div>

                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="status" class="form-label">Status</label>
                                <select class="form-select" id="status" name="status">
                                    <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option>
                                    <option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="type" class="form-label">Type</label>
                                <select class="form-select" id="type" name="type">
                                    <option value="development" <?= $type === 'development' ? 'selected' : '' ?>>Development</option>
                                    <option value="external" <?= $type === 'external' ? 'selected' : '' ?>>External</option>
                                    <option value="government" <?= $type === 'government' ? 'selected' : '' ?>>Government</option>
                                </select>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="description" class="form-label">Description</label>
                            <textarea class="form-control" id="description" name="description" rows="3"><?= htmlspecialchars($description) ?></textarea>
                        </div>

                        <div class="mb-3">
                            <label for="url" class="form-label">Website URL</label>
                            <input type="url" class="form-control" id="url" name="url" value="<?= htmlspecialchars($url) ?>">
                        </div>

                        <hr>
                        <h2 class="h6 text-body-secondary mb-3">Contact Information</h2>

                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="contact_name" class="form-label">Contact Name</label>
                                <input type="text" class="form-control" id="contact_name" name="contact_name" value="<?= htmlspecialchars($contactName) ?>">
                            </div>
                            <div class="col-md-6">
                                <label for="contact_email" class="form-label">Contact Email</label>
                                <input type="email" class="form-control" id="contact_email" name="contact_email" value="<?= htmlspecialchars($contactEmail) ?>">
                            </div>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Create Partner</button>
                            <a href="<?= $base ?>/partners-development/" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
