<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/course_model_service.php';

// Admin (role 1) — taxonomy-class configuration.
requireAuth(1);

$base = APP_BASE_PATH;

// ── POST: create / update / delete (PRG with flash) ─────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'delete') {
        $result = deleteCourseModel($db, (int)($_POST['id'] ?? 0));
        redirectWithFlash($base . '/course_models_admin.php', $result['message'], $result['type']);
    }

    if ($action === 'create' || $action === 'update') {
        $id = $action === 'update' ? (int)($_POST['id'] ?? 0) : null;
        $errors = validateCourseModelForm($db, $_POST, $id);
        if ($errors) {
            redirectWithFlash(
                $base . '/course_models_admin.php' . ($id ? '?edit=' . $id : ''),
                implode(' ', $errors),
                'danger'
            );
        }
        $result = saveCourseModel($db, $_POST, $id);
        redirectWithFlash($base . '/course_models_admin.php', $result['message'], $result['type']);
    }
}

$flash = getFlash();
$models = listCourseModels($db);

// Usage count per model, for display + delete-guard.
$usage = [];
foreach ($models as $m) {
    $usage[$m['slug']] = courseModelSlugUsageCount($db, (string)$m['slug']);
}

// Item being edited.
$editItem = null;
if (isset($_GET['edit'])) {
    $editItem = getCourseModel($db, (int)$_GET['edit']);
}

$badgeOptions = [
    'bg-secondary-subtle', 'bg-primary-subtle', 'bg-info-subtle', 'bg-success-subtle',
    'bg-warning-subtle', 'bg-danger-subtle', 'bg-body-secondary',
];

$flagFields = [
    'is_public' => 'Public (no auth / served from the public site)',
    'enables_enrollment' => 'Enrollment',
    'enables_completion_tracking' => 'Completion tracking',
    'enables_cohorts' => 'Cohorts / sessions',
];

$page_title = 'Delivery Models';
include 'includes/header.php';

/** Render a model form (shared by add + edit). */
$renderField = static function (?array $item, array $badgeOptions, array $flagFields): void {
    $v = static fn(string $k, $default = '') => htmlspecialchars((string)($item[$k] ?? $default));
    $checked = static fn(string $k, int $default = 0) => (int)($item[$k] ?? $default) === 1 ? 'checked' : '';
    $isLocked = !empty($item['_locked']);
    ?>
    <div class="row">
        <div class="col-md-5 mb-3">
            <label for="name" class="form-label">Name</label>
            <input type="text" class="form-control" id="name" name="name" value="<?= $v('name') ?>" required>
        </div>
        <div class="col-md-4 mb-3">
            <label for="slug" class="form-label">Slug
                <small class="text-body-secondary"><?= $isLocked ? '(locked — in use)' : '(auto from name if blank)' ?></small>
            </label>
            <input type="text" class="form-control" id="slug" name="slug" value="<?= $v('slug') ?>"
                   <?= $isLocked ? 'readonly' : '' ?> placeholder="e.g. micro-learning">
        </div>
        <div class="col-md-3 mb-3">
            <label for="display_order" class="form-label">Display order</label>
            <input type="number" class="form-control" id="display_order" name="display_order" value="<?= $v('display_order', '0') ?>">
        </div>
    </div>
    <div class="mb-3">
        <label for="description" class="form-label">Description</label>
        <textarea class="form-control" id="description" name="description" rows="2"><?= $v('description') ?></textarea>
    </div>
    <div class="row">
        <div class="col-md-4 mb-3">
            <label for="badge_class" class="form-label">Badge style</label>
            <select class="form-select" id="badge_class" name="badge_class">
                <option value="">— none —</option>
                <?php foreach ($badgeOptions as $bo) : ?>
                    <option value="<?= $bo ?>" <?= ($item['badge_class'] ?? '') === $bo ? 'selected' : '' ?>><?= $bo ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4 mb-3">
            <label for="default_completion_mode" class="form-label">Default completion mode</label>
            <select class="form-select" id="default_completion_mode" name="default_completion_mode">
                <?php foreach (['' => '— none —', 'content' => 'Content', 'attendance' => 'Attendance', 'hybrid' => 'Hybrid'] as $val => $lbl) : ?>
                    <option value="<?= $val ?>" <?= ($item['default_completion_mode'] ?? '') === $val ? 'selected' : '' ?>><?= $lbl ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4 mb-3">
            <label for="default_publish_target" class="form-label">Default publish target</label>
            <select class="form-select" id="default_publish_target" name="default_publish_target">
                <?php foreach (['' => '— none —', 'private' => 'Private (IDIR-gated)', 'public' => 'Public'] as $val => $lbl) : ?>
                    <option value="<?= $val ?>" <?= ($item['default_publish_target'] ?? '') === $val ? 'selected' : '' ?>><?= $lbl ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <div class="row">
        <div class="col-md-8 mb-3">
            <span class="form-label d-block">Capabilities</span>
            <?php foreach ($flagFields as $fk => $flabel) : ?>
                <div class="form-check form-check-inline">
                    <input type="checkbox" class="form-check-input" id="<?= $fk ?>" name="<?= $fk ?>" value="1" <?= $checked($fk, $fk === 'enables_enrollment' || $fk === 'enables_completion_tracking' ? 1 : 0) ?>>
                    <label for="<?= $fk ?>" class="form-check-label small"><?= htmlspecialchars($flabel) ?></label>
                </div>
            <?php endforeach; ?>
            <div class="form-text">Flags are declarative — they let courses of this model opt into existing behaviours. New behaviours still require code.</div>
        </div>
        <div class="col-md-4 mb-3">
            <label for="repo_template" class="form-label">Repo template <small class="text-body-secondary">(Phase B)</small></label>
            <input type="text" class="form-control" id="repo_template" name="repo_template" value="<?= $v('repo_template') ?>" placeholder="e.g. simple">
        </div>
    </div>
    <div class="form-check mb-3">
        <input type="checkbox" class="form-check-input" id="is_active" name="is_active" value="1" <?= $item === null ? 'checked' : $checked('is_active', 1) ?>>
        <label for="is_active" class="form-check-label">Active <small class="text-body-secondary">(selectable in the wizard and course editor)</small></label>
    </div>
    <?php
};
?>

<div class="container-fluid">
    <div class="row">
        <div class="col p-4">
            <div class="d-flex align-items-center justify-content-between mb-3">
                <div>
                    <h1 class="h3 mb-1">Delivery Models</h1>
                    <p class="text-body-secondary mb-0">Define the delivery models courses can use. The slug joins to each course's model; it locks once a course uses it.</p>
                </div>
                <a href="<?= $base ?>/taxonomy.php" class="btn btn-outline-secondary btn-sm">Taxonomy &rarr;</a>
            </div>

            <?php if ($flash) : ?>
                <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>"><?= htmlspecialchars($flash['message']) ?></div>
            <?php endif; ?>

            <!-- Add / Edit form -->
            <div class="card mb-4">
                <div class="card-header bg-body-secondary-subtle">
                    <h2 class="h5 mb-0"><?= $editItem ? 'Edit: ' . htmlspecialchars($editItem['name']) : 'Add a delivery model' ?></h2>
                </div>
                <div class="card-body">
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="<?= $editItem ? 'update' : 'create' ?>">
                        <?php if ($editItem) : ?>
                            <input type="hidden" name="id" value="<?= (int)$editItem['id'] ?>">
                        <?php endif; ?>
                        <?php
                        $formItem = $editItem;
                        if ($formItem) {
                            $formItem['_locked'] = ($usage[$editItem['slug']] ?? 0) > 0;
                        }
                        $renderField($formItem, $badgeOptions, $flagFields);
                        ?>
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary"><?= $editItem ? 'Update model' : 'Add model' ?></button>
                            <?php if ($editItem) : ?>
                                <a href="<?= $base ?>/course_models_admin.php" class="btn btn-outline-secondary">Cancel</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <!-- List -->
            <div class="card bg-body-tertiary-subtle">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-dark-subtle">
                                <tr>
                                    <th scope="col">Model</th>
                                    <th scope="col">Slug</th>
                                    <th scope="col">Capabilities</th>
                                    <th scope="col">Publish</th>
                                    <th scope="col" class="text-center">Courses</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($models as $m) :
                                    $count = $usage[$m['slug']] ?? 0; ?>
                                <tr>
                                    <td>
                                        <span class="badge <?= htmlspecialchars($m['badge_class'] ?: 'bg-body-secondary') ?> text-body"><?= htmlspecialchars($m['name']) ?></span>
                                        <?php if (!empty($m['description'])) : ?>
                                            <div class="small text-body-secondary mt-1"><?= htmlspecialchars($m['description']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><code class="text-body-secondary"><?= htmlspecialchars($m['slug']) ?></code></td>
                                    <td class="small">
                                        <?php
                                        $caps = [];
                                        if ((int)$m['is_public']) {
                                            $caps[] = 'public';
                                        }
                                        if ((int)$m['enables_enrollment']) {
                                            $caps[] = 'enroll';
                                        }
                                        if ((int)$m['enables_completion_tracking']) {
                                            $caps[] = 'completion';
                                        }
                                        if ((int)$m['enables_cohorts']) {
                                            $caps[] = 'cohorts';
                                        }
                                        echo htmlspecialchars($caps ? implode(', ', $caps) : '—');
                                        ?>
                                    </td>
                                    <td class="small"><?= htmlspecialchars($m['default_publish_target'] ?: '—') ?></td>
                                    <td class="text-center"><?= $count > 0 ? '<a href="' . $base . '/courses.php">' . (int)$count . '</a>' : '<span class="text-body-secondary">0</span>' ?></td>
                                    <td>
                                        <?php if ((int)$m['is_active']) : ?>
                                            <span class="badge bg-success-subtle text-success-emphasis">Active</span>
                                        <?php else : ?>
                                            <span class="badge bg-secondary-subtle text-secondary-emphasis">Inactive</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="btn-group" role="group">
                                            <a href="<?= $base ?>/course_models_admin.php?edit=<?= (int)$m['id'] ?>" class="btn btn-primary btn-sm">Edit</a>
                                            <?php if ($count === 0) : ?>
                                            <form method="post" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                                <button type="submit" class="btn btn-danger btn-sm"
                                                        onclick="return confirm('Delete &quot;<?= htmlspecialchars($m['name'], ENT_QUOTES) ?>&quot;? This cannot be undone.')">Delete</button>
                                            </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>
