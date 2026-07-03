<?php

/**
 * Course Team Roles Admin
 *
 * CRUD for managing the predefined roles that can be assigned to course team members.
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth(1);

$base = APP_BASE_PATH;
$message = '';
$messageType = '';

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'create_role') {
        $name = sanitizeText($_POST['name'] ?? '');
        $description = sanitizeText($_POST['description'] ?? '') ?: null;
        $importance = $_POST['importance'] ?? 'optional';
        if (!in_array($importance, ['required', 'recommended', 'optional'])) {
            $importance = 'optional';
        }
        if ($name) {
            try {
                $stmt = $db->prepare("INSERT INTO course_team_roles (name, description, importance, sort_order) VALUES (?, ?, ?, (SELECT COALESCE(MAX(sort_order), 0) + 1 FROM course_team_roles))");
                $stmt->execute([$name, $description, $importance]);
                $message = 'Role created.';
                $messageType = 'success';
            } catch (PDOException $e) {
                $message = 'A role with that name already exists.';
                $messageType = 'danger';
            }
        }
    } elseif ($action === 'update_role') {
        $id = (int)($_POST['id'] ?? 0);
        $name = sanitizeText($_POST['name'] ?? '');
        $description = sanitizeText($_POST['description'] ?? '') ?: null;
        $importance = $_POST['importance'] ?? 'optional';
        $oldName = $_POST['old_name'] ?? '';
        if ($id && $name) {
            $db->prepare("UPDATE course_team_roles SET name = ?, description = ?, importance = ? WHERE id = ?")->execute([$name, $description, $importance, $id]);
            if ($oldName && $oldName !== $name) {
                $db->prepare("UPDATE courses_people SET role = ? WHERE role = ?")->execute([$name, $oldName]);
            }
            $message = 'Role updated.';
            $messageType = 'success';
        }
    } elseif ($action === 'delete_role') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id) {
            $db->prepare("DELETE FROM course_team_roles WHERE id = ?")->execute([$id]);
            $message = 'Role deleted.';
            $messageType = 'success';
        }
    } elseif ($action === 'move_up' || $action === 'move_down') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id) {
            $siblings = $db->query("SELECT id FROM course_team_roles ORDER BY sort_order, id")->fetchAll(PDO::FETCH_COLUMN);
            $pos = array_search($id, $siblings);
            $swapPos = $action === 'move_up' ? $pos - 1 : $pos + 1;
            if ($pos !== false && isset($siblings[$swapPos])) {
                $siblings[$pos] = $siblings[$swapPos];
                $siblings[$swapPos] = $id;
                $upd = $db->prepare("UPDATE course_team_roles SET sort_order = ? WHERE id = ?");
                foreach ($siblings as $i => $sibId) {
                    $upd->execute([$i, $sibId]);
                }
            }
        }
    }

    if ($message) {
        header('Location: ' . $base . '/course_team_roles_admin.php?msg=' . urlencode($message) . '&mt=' . $messageType);
    } else {
        header('Location: ' . $base . '/course_team_roles_admin.php');
    }
    exit;
}

if (isset($_GET['msg'])) {
    $message = $_GET['msg'];
    $messageType = $_GET['mt'] ?? 'info';
}

$roles = $db->query("SELECT * FROM course_team_roles ORDER BY sort_order, name")->fetchAll(PDO::FETCH_ASSOC);
$editId = (int)($_GET['edit'] ?? 0);

// Count assignments per role
$assignmentCounts = [];
$countStmt = $db->query("SELECT role, COUNT(*) as cnt FROM courses_people GROUP BY role");
foreach ($countStmt as $row) {
    $assignmentCounts[$row['role']] = (int)$row['cnt'];
}

$page_title = 'Manage Course Team Roles';
include 'includes/header.php';
?>

<div class="container py-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/course_roles.php">Course Team Roles</a></li>
            <li class="breadcrumb-item active">Manage</li>
        </ol>
    </nav>

    <h1 class="mb-4">Manage Course Team Roles<?= docInfoIcon('docs/guides/course-team-roles.md', 'About Course Team Roles') ?></h1>

    <?php if ($message) : ?>
        <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible" role="alert">
            <?= htmlspecialchars($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th scope="col" style="width: 50px;">Order</th>
                            <th scope="col">Role</th>
                            <th scope="col">Description</th>
                            <th scope="col">Importance</th>
                            <th class="text-end">Assignments</th>
                            <th scope="col" class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($roles as $idx => $r) : ?>
                            <?php if ($editId === (int)$r['id']) : ?>
                        <tr>
                            <td></td>
                            <td colspan="5">
                                <form method="post" class="row g-2 align-items-end">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="update_role">
                                    <input type="hidden" name="id" value="<?= $r['id'] ?>">
                                    <input type="hidden" name="old_name" value="<?= htmlspecialchars($r['name']) ?>">
                                    <div class="col-md-3">
                                        <label class="form-label small">Name</label>
                                        <input type="text" class="form-control form-control-sm" name="name" value="<?= htmlspecialchars($r['name']) ?>" required>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label small">Description</label>
                                        <input type="text" class="form-control form-control-sm" name="description" value="<?= htmlspecialchars($r['description'] ?? '') ?>">
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small" for="edit-role-importance-<?= (int)$r['id'] ?>">Importance</label>
                                        <select class="form-select form-select-sm" id="edit-role-importance-<?= (int)$r['id'] ?>" name="importance">
                                            <?php foreach (['required', 'recommended', 'optional'] as $imp) : ?>
                                            <option value="<?= $imp ?>" <?= $r['importance'] === $imp ? 'selected' : '' ?>><?= ucfirst($imp) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-3 d-flex gap-1">
                                        <button type="submit" class="btn btn-sm btn-primary">Save</button>
                                        <a href="<?= $base ?>/course_team_roles_admin.php" class="btn btn-sm btn-outline-secondary">Cancel</a>
                                    </div>
                                </form>
                            </td>
                        </tr>
                            <?php else : ?>
                        <tr>
                            <td class="text-center">
                                <div class="d-flex flex-column">
                                    <?php if ($idx > 0) : ?>
                                    <form method="post" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="move_up">
                                        <input type="hidden" name="id" value="<?= $r['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-link p-0 text-body-secondary" aria-label="Move up"><i class="bi bi-chevron-up" aria-hidden="true"></i></button>
                                    </form>
                                    <?php endif; ?>
                                    <?php if ($idx < count($roles) - 1) : ?>
                                    <form method="post" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="move_down">
                                        <input type="hidden" name="id" value="<?= $r['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-link p-0 text-body-secondary" aria-label="Move down"><i class="bi bi-chevron-down" aria-hidden="true"></i></button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td><strong><?= htmlspecialchars($r['name']) ?></strong></td>
                            <td class="text-body-secondary small"><?= htmlspecialchars($r['description'] ?? '') ?></td>
                            <td>
                                <?php
                                $impBg = match ($r['importance']) {
                                    'required' => 'danger',
                                    'recommended' => 'warning',
                                    default => 'secondary',
                                };
    ?>
                                <span class="badge bg-<?= $impBg ?>-subtle text-<?= $impBg ?>-emphasis"><?= ucfirst(htmlspecialchars($r['importance'])) ?></span>
                            </td>
                            <td class="text-end">
                                <?php $count = $assignmentCounts[$r['name']] ?? 0; ?>
                                <?php if ($count > 0) : ?>
                                    <a href="<?= $base ?>/course_roles.php?role=<?= urlencode($r['name']) ?>" class="text-decoration-none"><?= $count ?></a>
                                <?php else : ?>
                                    <span class="text-body-tertiary">0</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <div class="d-flex gap-1 justify-content-end">
                                    <a href="<?= $base ?>/course_team_roles_admin.php?edit=<?= $r['id'] ?>" class="btn btn-sm btn-outline-primary" aria-label="Edit role <?= htmlspecialchars($r['name']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></a>
                                    <form method="post" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete_role">
                                        <input type="hidden" name="id" value="<?= $r['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Delete role <?= htmlspecialchars($r['name']) ?>"><i class="bi bi-trash" aria-hidden="true"></i></button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card-footer">
            <h2 class="h6 mb-2">Add Role</h2>
            <form method="post" class="row g-2 align-items-end">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_role">
                <div class="col-md-3">
                    <label class="form-label small" for="create-role-name">Role name</label>
                    <input type="text" class="form-control form-control-sm" id="create-role-name" name="name" placeholder="Role name" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label small" for="create-role-description">Description</label>
                    <input type="text" class="form-control form-control-sm" id="create-role-description" name="description" placeholder="Description">
                </div>
                <div class="col-md-2">
                    <label class="form-label small" for="create-role-importance">Importance</label>
                    <select class="form-select form-select-sm" id="create-role-importance" name="importance">
                        <option value="optional">Optional</option>
                        <option value="recommended">Recommended</option>
                        <option value="required">Required</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <button type="submit" class="btn btn-sm btn-primary w-100">Add Role</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>
