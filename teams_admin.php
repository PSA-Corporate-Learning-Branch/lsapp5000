<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth(1); // Admin only

$base = APP_BASE_PATH;
$message = '';
$messageType = '';

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $id = trim($_POST['id'] ?? '');
        $name = sanitizeText($_POST['name'] ?? '');
        $description = sanitizeText($_POST['description'] ?? '');
        $isBranch = isset($_POST['is_branch']) ? 1 : 0;
        $sortOrder = (int)($_POST['sort_order'] ?? 0);

        $reqErrors = requireFields(['id' => $id, 'name' => $name], ['id' => 'Team ID', 'name' => 'Team name']);
        if ($reqErrors) {
            $message = implode(' ', $reqErrors);
            $messageType = 'danger';
        } elseif (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $id)) {
            $message = 'Team ID must start with a letter and contain only letters, numbers, and underscores.';
            $messageType = 'danger';
        } else {
            try {
                $stmt = $db->prepare("INSERT INTO teams (id, name, description, is_branch, sort_order) VALUES (:id, :name, :description, :is_branch, :sort_order)");
                $stmt->execute([':id' => $id, ':name' => $name, ':description' => $description ?: null, ':is_branch' => $isBranch, ':sort_order' => $sortOrder]);
                $message = 'Team "' . htmlspecialchars($name) . '" created.';
                $messageType = 'success';
            } catch (PDOException $e) {
                if (str_contains($e->getMessage(), 'UNIQUE constraint')) {
                    $message = 'A team with that ID already exists.';
                } else {
                    $message = 'Error creating team: ' . htmlspecialchars($e->getMessage());
                }
                $messageType = 'danger';
            }
        }
    } elseif ($action === 'update') {
        $id = $_POST['id'] ?? '';
        $name = sanitizeText($_POST['name'] ?? '');
        $description = sanitizeText($_POST['description'] ?? '');
        $isBranch = isset($_POST['is_branch']) ? 1 : 0;
        $sortOrder = (int)($_POST['sort_order'] ?? 0);

        $reqErrors = requireFields(['name' => $name], ['name' => 'Team name']);
        if ($reqErrors) {
            $message = implode(' ', $reqErrors);
            $messageType = 'danger';
        } else {
            $stmt = $db->prepare("UPDATE teams SET name = :name, description = :description, is_branch = :is_branch, sort_order = :sort_order WHERE id = :id");
            $stmt->execute([':name' => $name, ':description' => $description ?: null, ':is_branch' => $isBranch, ':sort_order' => $sortOrder, ':id' => $id]);
            $message = 'Team "' . htmlspecialchars($name) . '" updated.';
            $messageType = 'success';
        }
    } elseif ($action === 'delete') {
        $id = $_POST['id'] ?? '';
        // Refuse while active members reference the team. people.role is NOT a
        // foreign key, so they would be silently orphaned, not caught by the DB.
        $countStmt = $db->prepare("SELECT COUNT(*) FROM people WHERE role = :id AND status = 'Active'");
        $countStmt->execute([':id' => $id]);
        $memberCount = (int)$countStmt->fetchColumn();
        // Refuse while sub-teams point at it: parent_team_id → teams(id) is a
        // NO ACTION FK, so deleting the parent would otherwise throw a 500.
        $subStmt = $db->prepare("SELECT COUNT(*) FROM teams WHERE parent_team_id = :id");
        $subStmt->execute([':id' => $id]);
        $subCount = (int)$subStmt->fetchColumn();

        if ($memberCount > 0) {
            $message = "Cannot delete team: it has $memberCount active member(s). Reassign them first.";
            $messageType = 'danger';
        } elseif ($subCount > 0) {
            $message = "Cannot delete team: it has $subCount sub-team(s). Reassign or delete them first.";
            $messageType = 'danger';
        } else {
            try {
                $db->beginTransaction();
                // functions_teams (org-function assignments) reference the team
                // with a NO ACTION FK — clear them first or the delete 500s.
                $db->prepare("DELETE FROM functions_teams WHERE team_id = :id")->execute([':id' => $id]);
                // Clear any straggler role references. Active members are already
                // blocked above; this catches Inactive/On-Hold people whose role
                // still points here (people.role is a non-FK soft reference, so
                // nothing else would stop it dangling once the team is gone).
                $db->prepare("UPDATE people SET role = NULL WHERE role = :id")->execute([':id' => $id]);
                $delStmt = $db->prepare("DELETE FROM teams WHERE id = :id");
                $delStmt->execute([':id' => $id]);
                $db->commit();
                if ($delStmt->rowCount() > 0) {
                    $message = 'Team deleted.';
                    $messageType = 'success';
                } else {
                    $message = 'No matching team found; nothing was deleted.';
                    $messageType = 'warning';
                }
            } catch (PDOException $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $message = 'Could not delete team; nothing was changed.';
                $messageType = 'danger';
            }
        }
    } elseif ($action === 'reassign') {
        $idir = $_POST['idir'] ?? '';
        $newTeam = $_POST['new_team'] ?? '';
        if ($idir && $newTeam) {
            $stmt = $db->prepare("UPDATE people SET role = :role WHERE idir = :idir");
            $stmt->execute([':role' => $newTeam, ':idir' => $idir]);
            $message = 'Person reassigned.';
            $messageType = 'success';
        }
    }
}

// Load data
$teamsStmt = $db->query("SELECT * FROM teams ORDER BY sort_order");
$teams = $teamsStmt->fetchAll(PDO::FETCH_ASSOC);

// Count members per team
$memberCounts = [];
$countStmt = $db->query("SELECT role, COUNT(*) as cnt FROM people WHERE status = 'Active' AND role IS NOT NULL GROUP BY role");
foreach ($countStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $memberCounts[$row['role']] = $row['cnt'];
}

// Editing?
$editId = $_GET['edit'] ?? '';
$editTeam = null;
if ($editId) {
    $editStmt = $db->prepare("SELECT * FROM teams WHERE id = :id");
    $editStmt->execute([':id' => $editId]);
    $editTeam = $editStmt->fetch(PDO::FETCH_ASSOC);
}

// Viewing members?
$viewId = $_GET['members'] ?? '';
$viewTeam = null;
$viewMembers = [];
if ($viewId) {
    $viewStmt = $db->prepare("SELECT * FROM teams WHERE id = :id");
    $viewStmt->execute([':id' => $viewId]);
    $viewTeam = $viewStmt->fetch(PDO::FETCH_ASSOC);
    if ($viewTeam) {
        $membersStmt = $db->prepare("SELECT * FROM people WHERE role = :role AND status = 'Active' ORDER BY name");
        $membersStmt->execute([':role' => $viewId]);
        $viewMembers = $membersStmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

$page_title = 'Manage Teams';
include 'includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-lg-8 offset-lg-2 p-4">
            <h1 class="mb-4"><i class="bi bi-people-fill me-2"></i>Manage Teams<?= docInfoIcon('docs/guides/people-and-teams.md', 'About People and Teams') ?></h1>
            <p class="text-body-secondary mb-4">
                <a href="<?= $base ?>/teams.php" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Back to Teams</a>
            </p>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>">
                    <?= htmlspecialchars($message) ?>
                </div>
            <?php endif; ?>

            <?php if ($viewTeam) : ?>
                <!-- View Members -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Members of <?= htmlspecialchars($viewTeam['name']) ?></h2>
                    </div>
                    <div class="card-body p-0">
                        <?php if (empty($viewMembers)) : ?>
                            <p class="text-body-secondary p-3 mb-0">No active members.</p>
                        <?php else : ?>
                            <table class="table table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col">Name</th>
                                        <th scope="col">IDIR</th>
                                        <th scope="col">Title</th>
                                        <th scope="col">Reassign</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($viewMembers as $member) : ?>
                                        <tr>
                                            <td>
                                                <a href="<?= $base ?>/person.php?id=<?= urlencode($member['idir']) ?>"><?= htmlspecialchars($member['name']) ?></a>
                                            </td>
                                            <td><code><?= htmlspecialchars($member['idir']) ?></code></td>
                                            <td><?= htmlspecialchars($member['title'] ?? '') ?></td>
                                            <td>
                                                <form method="post" class="d-inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="reassign">
                                                    <input type="hidden" name="idir" value="<?= htmlspecialchars($member['idir']) ?>">
                                                    <select name="new_team" class="form-select form-select-sm d-inline-block w-auto" aria-label="Reassign to team">
                                                        <?php foreach ($teams as $t) : ?>
                                                            <option value="<?= htmlspecialchars($t['id']) ?>" <?= $t['id'] === $viewId ? 'selected' : '' ?>>
                                                                <?= htmlspecialchars($t['name']) ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <button type="submit" class="btn btn-sm btn-outline-primary">Move</button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>
                    </div>
                </div>

            <?php elseif ($editTeam) : ?>
                <!-- Edit Team Form -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Edit Team</h2>
                    </div>
                    <div class="card-body">
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="update">
                            <input type="hidden" name="id" value="<?= htmlspecialchars($editTeam['id']) ?>">

                            <div class="mb-3">
                                <label class="form-label">Team ID</label>
                                <input type="text" class="form-control" value="<?= htmlspecialchars($editTeam['id']) ?>" disabled>
                                <div class="form-text">Team ID cannot be changed (it is used to map people via the Role field).</div>
                            </div>

                            <div class="mb-3">
                                <label for="name" class="form-label">Display Name</label>
                                <input type="text" class="form-control" id="name" name="name" value="<?= htmlspecialchars($editTeam['name']) ?>" required>
                            </div>

                            <div class="mb-3">
                                <label for="description" class="form-label">Description</label>
                                <textarea class="form-control" id="description" name="description" rows="2"><?= htmlspecialchars($editTeam['description'] ?? '') ?></textarea>
                                <div class="form-text">Short description shown on the dashboard.</div>
                            </div>

                            <div class="mb-3">
                                <div class="form-check">
                                    <input type="checkbox" class="form-check-input" id="is_branch" name="is_branch" <?= $editTeam['is_branch'] ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="is_branch">Branch team (shown on teams page)</label>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label for="sort_order" class="form-label">Sort Order</label>
                                <input type="number" class="form-control" id="sort_order" name="sort_order" value="<?= $editTeam['sort_order'] ?>" style="max-width: 120px;">
                            </div>

                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-primary">Save Changes</button>
                                <a href="<?= $base ?>/teams_admin.php" class="btn btn-outline-secondary">Cancel</a>
                            </div>
                        </form>
                    </div>
                </div>

            <?php else : ?>
                <!-- Teams List -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h2 class="h5 mb-0">All Teams</h2>
                    </div>
                    <div class="card-body p-0">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th scope="col">ID</th>
                                    <th scope="col">Display Name</th>
                                    <th scope="col" class="text-center">Branch</th>
                                    <th scope="col" class="text-center">Members</th>
                                    <th scope="col" class="text-center">Sort</th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($teams as $team) : ?>
                                    <tr>
                                        <td><code><?= htmlspecialchars($team['id']) ?></code></td>
                                        <td><?= htmlspecialchars($team['name']) ?></td>
                                        <td class="text-center">
                                            <?= $team['is_branch'] ? '<i class="bi bi-check-lg text-success"></i>' : '' ?>
                                        </td>
                                        <td class="text-center">
                                            <?php $count = $memberCounts[$team['id']] ?? 0; ?>
                                            <?php if ($count > 0) : ?>
                                                <a href="<?= $base ?>/teams_admin.php?members=<?= urlencode($team['id']) ?>"><?= $count ?></a>
                                            <?php else : ?>
                                                0
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center"><?= $team['sort_order'] ?></td>
                                        <td>
                                            <a href="<?= $base ?>/teams_admin.php?edit=<?= urlencode($team['id']) ?>" class="btn btn-sm btn-outline-primary me-1">Edit</a>
                                            <form method="post" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= htmlspecialchars($team['id']) ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Add New Team -->
                <div class="card">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Add New Team</h2>
                    </div>
                    <div class="card-body">
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="create">

                            <div class="row g-3">
                                <div class="col-md-3">
                                    <label for="new_id" class="form-label">Team ID</label>
                                    <input type="text" class="form-control" id="new_id" name="id" required
                                           pattern="[A-Za-z][A-Za-z0-9_]*" placeholder="e.g. NewTeam">
                                    <div class="form-text">Must match the Role value in people records.</div>
                                </div>

                                <div class="col-md-4">
                                    <label for="new_name" class="form-label">Display Name</label>
                                    <input type="text" class="form-control" id="new_name" name="name" required placeholder="e.g. New Team Name">
                                </div>

                                <div class="col-md-2">
                                    <label for="new_sort" class="form-label">Sort Order</label>
                                    <input type="number" class="form-control" id="new_sort" name="sort_order" value="0">
                                </div>

                                <div class="col-md-2 d-flex align-items-end">
                                    <div class="form-check">
                                        <input type="checkbox" class="form-check-input" id="new_is_branch" name="is_branch" checked>
                                        <label class="form-check-label" for="new_is_branch">Branch</label>
                                    </div>
                                </div>

                                <div class="col-md-1 d-flex align-items-end">
                                    <button type="submit" class="btn btn-primary">Add</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>
