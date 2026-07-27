<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/function_docs_service.php';

requireAuth();

$base = APP_BASE_PATH;
$message = '';
$messageType = '';

// Handle POST actions (add/remove person, CRUD functions)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    // Permission model (intentional): managing function *membership* — adding or
    // removing people/teams (add_person/remove_person/add_team/remove_team) — is
    // open to any authenticated user so staff can self-organize the function map.
    // Editing the function *definitions* (create/update/delete_function) is
    // admin-only, gated with isAdmin() below. This asymmetry is deliberate — do
    // not gate the membership actions. (Confirmed during the #108 review.)
    if ($action === 'add_person') {
        $functionId = (int)($_POST['function_id'] ?? 0);
        $personToken = trim($_POST['person_id'] ?? '');

        if ($functionId && $personToken) {
            try {
                // Accept the people-picker's people.id or a legacy idir. (#108)
                $personPkValue = resolvePersonId($db, $personToken);
                if ($personPkValue === null) {
                    $message = 'Person not found.';
                    $messageType = 'danger';
                } else {
                    $stmt = $db->prepare("INSERT OR IGNORE INTO functions_people (function_id, person_id) VALUES (?, ?)");
                    $stmt->execute([$functionId, $personPkValue]);
                    if ($stmt->rowCount() > 0) {
                        $message = 'Person added to function.';
                        $messageType = 'success';
                    } else {
                        $message = 'Person is already assigned to this function.';
                        $messageType = 'warning';
                    }
                }
            } catch (PDOException $e) {
                $message = 'Error: ' . htmlspecialchars($e->getMessage());
                $messageType = 'danger';
            }
        }
        // Redirect to stay on same function
        header("Location: $base/function-map.php?id=$functionId" . ($message ? '&msg=' . urlencode($message) . '&mt=' . $messageType : ''));
        exit;
    } elseif ($action === 'remove_person') {
        $functionId = (int)($_POST['function_id'] ?? 0);
        $personIdir = $_POST['person_id'] ?? '';

        if ($functionId && $personIdir) {
            $stmt = $db->prepare("
                DELETE FROM functions_people
                WHERE function_id = ?
                  AND person_id = (SELECT id FROM people WHERE idir = ? COLLATE NOCASE)
            ");
            $stmt->execute([$functionId, $personIdir]);
        }
        header("Location: $base/function-map.php?id=$functionId");
        exit;
    } elseif ($action === 'add_team') {
        $functionId = (int)($_POST['function_id'] ?? 0);
        $teamId = trim($_POST['team_id'] ?? '');

        if ($functionId && $teamId) {
            try {
                $stmt = $db->prepare("INSERT OR IGNORE INTO functions_teams (function_id, team_id) VALUES (?, ?)");
                $stmt->execute([$functionId, $teamId]);
                if ($stmt->rowCount() > 0) {
                    $message = 'Team added to function.';
                    $messageType = 'success';
                } else {
                    $message = 'Team is already assigned to this function.';
                    $messageType = 'warning';
                }
            } catch (PDOException $e) {
                $message = 'Error: ' . htmlspecialchars($e->getMessage());
                $messageType = 'danger';
            }
        }
        header("Location: $base/function-map.php?id=$functionId" . ($message ? '&msg=' . urlencode($message) . '&mt=' . $messageType : ''));
        exit;
    } elseif ($action === 'remove_team') {
        $functionId = (int)($_POST['function_id'] ?? 0);
        $teamId = $_POST['team_id'] ?? '';

        if ($functionId && $teamId) {
            $stmt = $db->prepare("DELETE FROM functions_teams WHERE function_id = ? AND team_id = ?");
            $stmt->execute([$functionId, $teamId]);
        }
        header("Location: $base/function-map.php?id=$functionId");
        exit;
    } elseif ($action === 'add_doc' && isAdmin()) {
        // Linking docs is curation of the function definition, so it is
        // admin-only — unlike person/team membership above.
        $functionId = (int)($_POST['function_id'] ?? 0);
        $result = addFunctionDocumentation($db, $functionId, (string)($_POST['doc_path'] ?? ''));
        $message = (string)($result['message'] ?? '');
        $messageType = $result['ok'] ? 'success' : 'danger';
        header("Location: $base/function-map.php?id=$functionId" . ($message ? '&msg=' . urlencode($message) . '&mt=' . $messageType : ''));
        exit;
    } elseif ($action === 'remove_doc' && isAdmin()) {
        $functionId = (int)($_POST['function_id'] ?? 0);
        removeFunctionDocumentation($db, $functionId, (string)($_POST['doc_path'] ?? ''));
        header("Location: $base/function-map.php?id=$functionId");
        exit;
    } elseif ($action === 'create_function' && isAdmin()) {
        $category = sanitizeText($_POST['category'] ?? '');
        $name = sanitizeText($_POST['name'] ?? '');
        $description = sanitizeText($_POST['description'] ?? '');

        if ($category && $name) {
            $stmt = $db->prepare("INSERT INTO functions (category, name, description) VALUES (?, ?, ?)");
            $stmt->execute([$category, $name, $description ?: null]);
            $message = 'Function created.';
            $messageType = 'success';
        }
    } elseif ($action === 'update_function' && isAdmin()) {
        $id = (int)($_POST['id'] ?? 0);
        $category = sanitizeText($_POST['category'] ?? '');
        $name = sanitizeText($_POST['name'] ?? '');
        $description = sanitizeText($_POST['description'] ?? '');

        if ($id && $category && $name) {
            $stmt = $db->prepare("UPDATE functions SET category = ?, name = ?, description = ? WHERE id = ?");
            $stmt->execute([$category, $name, $description ?: null, $id]);
            header("Location: $base/function-map.php?id=$id");
            exit;
        }
    } elseif ($action === 'delete_function' && isAdmin()) {
        $id = (int)($_POST['id'] ?? 0);
        if ($id) {
            // Cascade deletes people assignments via FK
            $db->prepare("DELETE FROM functions_people WHERE function_id = ?")->execute([$id]);
            $db->prepare("DELETE FROM functions WHERE id = ?")->execute([$id]);
            $message = 'Function deleted.';
            $messageType = 'success';
        }
    }
}

// Flash messages from redirect
if (isset($_GET['msg'])) {
    $message = $_GET['msg'];
    $messageType = $_GET['mt'] ?? 'info';
}

// Load all functions grouped by category
$functions = $db->query("
    SELECT f.*, COUNT(fp.person_id) as people_count
    FROM functions f
    LEFT JOIN functions_people fp ON f.id = fp.function_id
    GROUP BY f.id
    ORDER BY f.category, f.name
")->fetchAll(PDO::FETCH_ASSOC);

$categories = [];
foreach ($functions as $fn) {
    $categories[$fn['category']][] = $fn;
}

// Selected function
$selectedId = (int)($_GET['id'] ?? 0);
$selectedFunction = null;
$assignedPeople = [];
$assignedTeams = [];
$functionDocs = [];

if ($selectedId) {
    $fnStmt = $db->prepare("SELECT * FROM functions WHERE id = ?");
    $fnStmt->execute([$selectedId]);
    $selectedFunction = $fnStmt->fetch(PDO::FETCH_ASSOC);

    if ($selectedFunction) {
        $peopleStmt = $db->prepare("
            SELECT p.idir, p.name, p.title, p.email, p.status
            FROM functions_people fp
            LEFT JOIN people p ON p.id = fp.person_id
            WHERE fp.function_id = ?
            ORDER BY p.name
        ");
        $peopleStmt->execute([$selectedId]);
        $assignedPeople = $peopleStmt->fetchAll(PDO::FETCH_ASSOC);

        $teamsStmt = $db->prepare("
            SELECT t.id, t.name, t.description
            FROM functions_teams ft
            JOIN teams t ON ft.team_id = t.id
            WHERE ft.function_id = ?
            ORDER BY t.sort_order, t.name
        ");
        $teamsStmt->execute([$selectedId]);
        $assignedTeams = $teamsStmt->fetchAll(PDO::FETCH_ASSOC);

        // Documentation pages linked to this function (#328)
        $functionDocs = listFunctionDocumentation($db, (int)$selectedId);

        // Email templates that target this function
        $emailStmt = $db->prepare("
            SELECT id, slug, name, event_trigger
            FROM email_templates
            WHERE recipient_type = 'function' AND recipient_function_id = ?
            ORDER BY event_trigger, slug
        ");
        $emailStmt->execute([$selectedId]);
        $linkedTemplates = $emailStmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

// Editing a function?
$editId = (int)($_GET['edit'] ?? 0);
$editFunction = null;
if ($editId && isAdmin()) {
    $editStmt = $db->prepare("SELECT * FROM functions WHERE id = ?");
    $editStmt->execute([$editId]);
    $editFunction = $editStmt->fetch(PDO::FETCH_ASSOC);
}

// Get existing category names for autocomplete
$existingCategories = array_keys($categories);

$page_title = 'Function Map';
include 'includes/header.php';
?>

    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
                <h2 class="h5 mb-4">Functions</h2>

                <?php foreach ($categories as $catName => $catFunctions) :
                    $catHasSelected = false;
                    foreach ($catFunctions as $fn) {
                        if ($selectedId === (int)$fn['id']) {
                            $catHasSelected = true;
                            break;
                        }
                    }
                    ?>
                    <details class="mb-3" <?= $catHasSelected ? 'open' : '' ?>>
                        <summary class="fw-semibold mb-1" style="cursor: pointer;">
                            <?= htmlspecialchars($catName) ?>
                            <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill fw-normal ms-1"><?= count($catFunctions) ?></span>
                        </summary>
                        <div class="list-group list-group-flush mt-1">
                            <?php foreach ($catFunctions as $fn) :
                                $isSelected = $selectedId === (int)$fn['id'];
                                $peopleCt = $fn['people_count'] ?? 0;
                                ?>
                                <a href="<?= $base ?>/function-map.php?id=<?= $fn['id'] ?>"
                                   class="list-group-item list-group-item-action py-2 px-3 d-flex justify-content-between align-items-center <?= $isSelected ? 'active' : '' ?>">
                                    <span><?= htmlspecialchars($fn['name']) ?></span>
                                    <?php if ($peopleCt > 0) : ?>
                                        <span class="badge <?= $isSelected ? 'bg-light text-primary' : 'bg-secondary-subtle text-secondary-emphasis' ?> rounded-pill"><?= $peopleCt ?></span>
                                    <?php endif; ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php endforeach; ?>

                <?php if (empty($categories)) : ?>
                    <p class="text-body-secondary">No functions defined yet.</p>
                <?php endif; ?>

                <?php if (isAdmin()) : ?>
                    <hr>
                    <a href="<?= $base ?>/function-map.php?new=1" class="btn btn-primary btn-sm w-100">Add Function</a>
                <?php endif; ?>
            </div>

            <!-- Main Content -->
            <div class="col p-4">
                <!-- Header -->
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h1 class="mb-2">Function Map<?= docInfoIcon('docs/guides/people-and-teams.md', 'About People and Teams') ?></h1>
                            <p class="text-body-secondary mb-0">Functions and assigned people across the branch</p>
                        </div>
                        <div class="d-flex align-items-center gap-3">
                            <div class="text-body-emphasis text-end">
                                <div><strong><?= count($functions) ?></strong> functions</div>
                                <div class="text-body-secondary small"><?= count($categories) ?> categories</div>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if ($message) : ?>
                    <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
                <?php endif; ?>

                <?php if (isset($_GET['new']) && isAdmin()) : ?>
                    <!-- Create Function Form -->
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-header"><h2 class="h5 mb-0">Add New Function</h2></div>
                        <div class="card-body">
                            <form method="post">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="create_function">

                                <div class="mb-3">
                                    <label for="category" class="form-label">Category</label>
                                    <input type="text" class="form-control" id="category" name="category" required list="category-list">
                                    <datalist id="category-list">
                                        <?php foreach ($existingCategories as $cat) : ?>
                                            <option value="<?= htmlspecialchars($cat) ?>">
                                        <?php endforeach; ?>
                                    </datalist>
                                    <div class="form-text">Type an existing category or enter a new one.</div>
                                </div>

                                <div class="mb-3">
                                    <label for="name" class="form-label">Function Name</label>
                                    <input type="text" class="form-control" id="name" name="name" required>
                                </div>

                                <div class="mb-3">
                                    <label for="description" class="form-label">Description</label>
                                    <textarea class="form-control" id="description" name="description" rows="2"></textarea>
                                </div>

                                <div class="d-flex gap-2">
                                    <button type="submit" class="btn btn-primary">Create Function</button>
                                    <a href="<?= $base ?>/function-map.php" class="btn btn-outline-secondary">Cancel</a>
                                </div>
                            </form>
                        </div>
                    </div>

                <?php elseif ($editFunction) : ?>
                    <!-- Edit Function Form -->
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-header"><h2 class="h5 mb-0">Edit Function</h2></div>
                        <div class="card-body">
                            <form method="post">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="update_function">
                                <input type="hidden" name="id" value="<?= $editFunction['id'] ?>">

                                <div class="mb-3">
                                    <label for="category" class="form-label">Category</label>
                                    <input type="text" class="form-control" id="category" name="category" required
                                           value="<?= htmlspecialchars($editFunction['category']) ?>" list="category-list">
                                    <datalist id="category-list">
                                        <?php foreach ($existingCategories as $cat) : ?>
                                            <option value="<?= htmlspecialchars($cat) ?>">
                                        <?php endforeach; ?>
                                    </datalist>
                                </div>

                                <div class="mb-3">
                                    <label for="name" class="form-label">Function Name</label>
                                    <input type="text" class="form-control" id="name" name="name" required
                                           value="<?= htmlspecialchars($editFunction['name']) ?>">
                                </div>

                                <div class="mb-3">
                                    <label for="description" class="form-label">Description</label>
                                    <textarea class="form-control" id="description" name="description" rows="2"><?= htmlspecialchars($editFunction['description'] ?? '') ?></textarea>
                                </div>

                                <div class="d-flex gap-2">
                                    <button type="submit" class="btn btn-primary">Save Changes</button>
                                    <a href="<?= $base ?>/function-map.php?id=<?= $editFunction['id'] ?>" class="btn btn-outline-secondary">Cancel</a>
                                </div>
                            </form>
                        </div>
                    </div>

                <?php elseif ($selectedFunction) : ?>
                    <!-- Function detail view -->
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-header">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <div class="text-body-secondary small text-uppercase"><?= htmlspecialchars($selectedFunction['category']) ?></div>
                                    <h2 class="h4 mb-0"><?= htmlspecialchars($selectedFunction['name']) ?></h2>
                                </div>
                                <?php if (isAdmin()) : ?>
                                    <div class="d-flex gap-2">
                                        <a href="<?= $base ?>/function-map.php?edit=<?= htmlspecialchars((string)(int)$selectedId) ?>" class="btn btn-sm btn-outline-primary">Edit</a>
                                        <form method="post" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete_function">
                                            <input type="hidden" name="id" value="<?= htmlspecialchars((string)(int)$selectedId) ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                        </form>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php if ($selectedFunction['description']) : ?>
                            <div class="card-body border-bottom">
                                <p class="mb-0 text-body-secondary"><?= htmlspecialchars($selectedFunction['description']) ?></p>
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($linkedTemplates)) : ?>
                            <div class="card-body border-bottom">
                                <div class="d-flex flex-wrap gap-2 align-items-center">
                                    <span class="text-body-secondary small">Email notifications:</span>
                                    <?php foreach ($linkedTemplates as $tpl) : ?>
                                        <a href="<?= $base ?>/settings/email-template-edit.php?slug=<?= urlencode($tpl['slug']) ?>" class="badge bg-info-subtle text-info-emphasis text-decoration-none">
                                            <?= htmlspecialchars($tpl['name']) ?>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <div class="card-body">
                            <div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-3">
                                <!-- Assigned People -->
                                <div class="col">
                                    <div class="card h-100">
                                        <div class="card-header d-flex justify-content-between align-items-center">
                                            <span class="fw-semibold"><i class="bi bi-people me-1" aria-hidden="true"></i>Assigned People</span>
                                            <span class="badge text-bg-secondary rounded-pill"><?= count($assignedPeople) ?></span>
                                        </div>
                                        <?php if (empty($assignedPeople)) : ?>
                                            <div class="card-body">
                                                <p class="text-body-secondary small mb-0">No one is assigned to this function.</p>
                                            </div>
                                        <?php else : ?>
                                            <div class="list-group list-group-flush">
                                                <?php foreach ($assignedPeople as $person) : ?>
                                                    <div class="list-group-item d-flex justify-content-between align-items-center gap-2">
                                                        <div>
                                                            <?php if ($person['name']) : ?>
                                                                <a href="<?= $base ?>/person.php?id=<?= urlencode($person['idir']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars($person['name']) ?></a>
                                                                <?php if ($person['status'] !== 'Active') : ?>
                                                                    <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= htmlspecialchars($person['status']) ?></span>
                                                                <?php endif; ?>
                                                                <?php if ($person['title']) : ?>
                                                                    <br><small class="text-body-secondary"><?= htmlspecialchars($person['title']) ?></small>
                                                                <?php endif; ?>
                                                            <?php else : ?>
                                                                <code><?= htmlspecialchars($person['idir'] ?? 'Unknown') ?></code>
                                                                <span class="badge bg-warning-subtle text-warning-emphasis ms-1">Not in system</span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <form method="post" class="d-inline">
                                                            <?= csrfField() ?>
                                                            <input type="hidden" name="action" value="remove_person">
                                                            <input type="hidden" name="function_id" value="<?= htmlspecialchars((string)(int)$selectedId) ?>">
                                                            <input type="hidden" name="person_id" value="<?= htmlspecialchars($person['idir'] ?? '') ?>">
                                                            <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Remove person">
                                                                <i class="bi bi-x-lg" aria-hidden="true"></i>
                                                            </button>
                                                        </form>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                        <div class="card-footer bg-transparent">
                                            <form method="post" class="d-flex gap-2 align-items-end">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="add_person">
                                                <input type="hidden" name="function_id" value="<?= htmlspecialchars((string)(int)$selectedId) ?>">
                                                <div class="flex-grow-1">
                                                    <?= peoplePickerField($db, [
                                                        'name' => 'person_id',
                                                        'scope' => 'active',
                                                        'label' => 'Add Person',
                                                        'placeholder' => 'Start typing a name…',
                                                        'required' => true,
                                                        'auto_submit' => false,
                                                        'show_submit' => false,
                                                    ]) ?>
                                                </div>
                                                <button type="submit" class="btn btn-primary">Add</button>
                                            </form>
                                        </div>
                                    </div>
                                </div>

                                <!-- Assigned Teams -->
                                <div class="col">
                                    <div class="card h-100">
                                        <div class="card-header d-flex justify-content-between align-items-center">
                                            <span class="fw-semibold"><i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>Assigned Teams</span>
                                            <span class="badge text-bg-secondary rounded-pill"><?= count($assignedTeams) ?></span>
                                        </div>
                                        <?php if (empty($assignedTeams)) : ?>
                                            <div class="card-body">
                                                <p class="text-body-secondary small mb-0">No teams assigned to this function.</p>
                                            </div>
                                        <?php else : ?>
                                            <div class="list-group list-group-flush">
                                                <?php foreach ($assignedTeams as $team) : ?>
                                                    <div class="list-group-item d-flex justify-content-between align-items-center gap-2">
                                                        <div>
                                                            <a href="<?= $base ?>/teams.php?team[]=<?= urlencode($team['id']) ?>" class="text-decoration-none fw-semibold"><?= htmlspecialchars($team['name']) ?></a>
                                                            <?php if ($team['description']) : ?>
                                                                <br><small class="text-body-secondary"><?= htmlspecialchars($team['description']) ?></small>
                                                            <?php endif; ?>
                                                        </div>
                                                        <form method="post" class="d-inline">
                                                            <?= csrfField() ?>
                                                            <input type="hidden" name="action" value="remove_team">
                                                            <input type="hidden" name="function_id" value="<?= htmlspecialchars((string)(int)$selectedId) ?>">
                                                            <input type="hidden" name="team_id" value="<?= htmlspecialchars($team['id']) ?>">
                                                            <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Remove team">
                                                                <i class="bi bi-x-lg" aria-hidden="true"></i>
                                                            </button>
                                                        </form>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                        <div class="card-footer bg-transparent">
                                            <form method="post" class="d-flex gap-2 align-items-end">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="add_team">
                                                <input type="hidden" name="function_id" value="<?= htmlspecialchars((string)(int)$selectedId) ?>">
                                                <div class="flex-grow-1">
                                                    <label for="team_id" class="form-label small">Add Team</label>
                                                    <select class="form-select" id="team_id" name="team_id" required>
                                                        <option value="">Select a team...</option>
                                                        <?php
                                                        $allTeams = $db->query("SELECT id, name FROM teams WHERE is_branch = 1 ORDER BY sort_order, name")->fetchAll();
                                                        foreach ($allTeams as $t) : ?>
                                                            <option value="<?= htmlspecialchars($t['id']) ?>"><?= htmlspecialchars($t['name']) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                                <button type="submit" class="btn btn-primary">Add</button>
                                            </form>
                                        </div>
                                    </div>
                                </div>

                                <!-- Related Documentation -->
                                <div class="col">
                                    <div class="card h-100">
                                        <div class="card-header d-flex justify-content-between align-items-center">
                                            <span class="fw-semibold"><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>Related Documentation</span>
                                            <span class="badge text-bg-secondary rounded-pill"><?= count($functionDocs) ?></span>
                                        </div>
                                        <?php if (empty($functionDocs)) : ?>
                                            <div class="card-body">
                                                <p class="text-body-secondary small mb-0">No documentation is linked to this function.</p>
                                            </div>
                                        <?php else : ?>
                                            <div class="list-group list-group-flush">
                                                <?php foreach ($functionDocs as $doc) : ?>
                                                    <div class="list-group-item d-flex justify-content-between align-items-center gap-2">
                                                        <div>
                                                            <?php if ($doc['exists']) : ?>
                                                                <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($doc['doc_path']) ?>" class="text-decoration-none fw-semibold">
                                                                    <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><?= htmlspecialchars($doc['title']) ?>
                                                                </a>
                                                            <?php else : ?>
                                                                <span class="text-body-secondary">
                                                                    <i class="bi bi-file-earmark-x me-1" aria-hidden="true"></i><?= htmlspecialchars($doc['title']) ?>
                                                                    <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1">unavailable</span>
                                                                </span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <?php if (isAdmin()) : ?>
                                                            <form method="post" class="d-inline">
                                                                <?= csrfField() ?>
                                                                <input type="hidden" name="action" value="remove_doc">
                                                                <input type="hidden" name="function_id" value="<?= htmlspecialchars((string)(int)$selectedId) ?>">
                                                                <input type="hidden" name="doc_path" value="<?= htmlspecialchars($doc['doc_path']) ?>">
                                                                <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Unlink documentation">
                                                                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                                                                </button>
                                                            </form>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (isAdmin()) : ?>
                                            <div class="card-footer bg-transparent">
                                                <form method="post" class="d-flex gap-2 align-items-end">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="add_doc">
                                                    <input type="hidden" name="function_id" value="<?= htmlspecialchars((string)(int)$selectedId) ?>">
                                                    <div class="flex-grow-1">
                                                        <?= docPickerField($db, [
                                                            'name' => 'doc_path',
                                                            'label' => 'Link a documentation page',
                                                            'placeholder' => 'Search documentation…',
                                                            'exclude' => array_column($functionDocs, 'doc_path'),
                                                        ]) ?>
                                                    </div>
                                                    <button type="submit" class="btn btn-primary">Add</button>
                                                </form>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                <?php else : ?>
                    <!-- No function selected -->
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-body text-center py-5">
                            <p class="h5 text-body-secondary mb-3">Select a function</p>
                            <p class="text-body-secondary mb-0">Choose a function from the sidebar to view assigned people.</p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

<?php include 'includes/footer.php'; ?>
