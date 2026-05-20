<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth(1);

$base = APP_BASE_PATH;
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

if (!$id) {
    header("Location: $base/partners-development/");
    exit;
}

$stmt = $db->prepare("SELECT * FROM development_partners WHERE id = ?");
$stmt->execute([$id]);
$partner = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$partner) {
    header("Location: $base/partners-development/");
    exit;
}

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
            UPDATE development_partners
            SET name = ?, status = ?, type = ?, description = ?, url = ?, contact_name = ?, contact_email = ?
            WHERE id = ?
        ");
        $stmt->execute([$name, $status, $type, $description ?: null, $url ?: null, $contactName ?: null, $contactEmail ?: null, $id]);

        header("Location: $base/partners-development/?updated");
        exit;
    }

    // Update partner array with submitted values for re-display
    $partner['name'] = $name;
    $partner['status'] = $status;
    $partner['type'] = $type;
    $partner['description'] = $description;
    $partner['url'] = $url;
    $partner['contact_name'] = $contactName;
    $partner['contact_email'] = $contactEmail;
}

// Get linked courses for reference
$coursesStmt = $db->prepare("
    SELECT c.course_id, c.course_name
    FROM _courses c
    INNER JOIN courses_development_partners cdp ON c.course_id = cdp.course_id
    WHERE cdp.development_partner_id = ?
    ORDER BY c.course_name
");
$coursesStmt->execute([$id]);
$linkedCourses = $coursesStmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Edit ' . htmlspecialchars($partner['name']);
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-lg-6 offset-lg-3 p-4">
            <p class="mb-3">
                <a href="<?= $base ?>/partners-development/" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Back to Development Partners</a>
            </p>

            <h1 class="mb-4">Edit Development Partner</h1>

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
                        <input type="hidden" name="id" value="<?= htmlspecialchars((string)(int)$partner['id']) ?>">

                        <h2 class="h6 text-body-secondary mb-3">Partner Information</h2>

                        <div class="mb-3">
                            <label for="name" class="form-label">Partner Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="name" name="name" value="<?= htmlspecialchars($partner['name']) ?>" required>
                        </div>

                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="status" class="form-label">Status</label>
                                <select class="form-select" id="status" name="status">
                                    <option value="active" <?= $partner['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                                    <option value="inactive" <?= $partner['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="type" class="form-label">Type</label>
                                <select class="form-select" id="type" name="type">
                                    <option value="development" <?= $partner['type'] === 'development' ? 'selected' : '' ?>>Development</option>
                                    <option value="external" <?= $partner['type'] === 'external' ? 'selected' : '' ?>>External</option>
                                    <option value="government" <?= $partner['type'] === 'government' ? 'selected' : '' ?>>Government</option>
                                </select>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="description" class="form-label">Description</label>
                            <textarea class="form-control" id="description" name="description" rows="3"><?= htmlspecialchars($partner['description'] ?? '') ?></textarea>
                        </div>

                        <div class="mb-3">
                            <label for="url" class="form-label">Website URL</label>
                            <input type="url" class="form-control" id="url" name="url" value="<?= htmlspecialchars($partner['url'] ?? '') ?>">
                        </div>

                        <hr>
                        <h2 class="h6 text-body-secondary mb-3">Contact Information</h2>

                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="contact_name" class="form-label">Contact Name</label>
                                <input type="text" class="form-control" id="contact_name" name="contact_name" value="<?= htmlspecialchars($partner['contact_name'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label for="contact_email" class="form-label">Contact Email</label>
                                <input type="email" class="form-control" id="contact_email" name="contact_email" value="<?= htmlspecialchars($partner['contact_email'] ?? '') ?>">
                            </div>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Save Changes</button>
                            <a href="<?= $base ?>/partners-development/" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>

            <?php if (!empty($linkedCourses)) : ?>
                <div class="card mt-3">
                    <div class="card-header">
                        <h2 class="h6 mb-0">Linked Courses <span class="badge text-bg-secondary"><?= count($linkedCourses) ?></span></h2>
                    </div>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($linkedCourses as $course) : ?>
                            <li class="list-group-item">
                                <a href="<?= $base ?>/course.php?id=<?= urlencode($course['course_id']) ?>"><?= htmlspecialchars($course['course_name']) ?></a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <p class="text-body-secondary small mt-3">Partner ID: <?= htmlspecialchars((string)(int)$partner['id']) ?></p>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
