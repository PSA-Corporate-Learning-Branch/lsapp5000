<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth(true);

$base = APP_BASE_PATH;
$message = '';
$messageType = '';

// Handle CRUD operations
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $name = trim($_POST['name'] ?? '');
        $slug = trim($_POST['slug'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $link = trim($_POST['link'] ?? '');
        $employeeContact = trim($_POST['employee_facing_contact'] ?? '');

        if (empty($name)) {
            $message = 'Partner name is required.';
            $messageType = 'danger';
        } else {
            if (empty($slug)) {
                $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
                $slug = trim($slug, '-');
            }
            $stmt = $db->prepare("INSERT INTO partners (name, slug, description, link, employee_facing_contact) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$name, $slug, $description, $link, $employeeContact]);
            $message = 'Partner created successfully.';
            $messageType = 'success';
        }
    } elseif ($action === 'update') {
        $id = (int)($_POST['id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $slug = trim($_POST['slug'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $link = trim($_POST['link'] ?? '');
        $employeeContact = trim($_POST['employee_facing_contact'] ?? '');

        if (empty($name)) {
            $message = 'Partner name is required.';
            $messageType = 'danger';
        } else {
            if (empty($slug)) {
                $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
                $slug = trim($slug, '-');
            }
            $stmt = $db->prepare("UPDATE partners SET name = ?, slug = ?, description = ?, link = ?, employee_facing_contact = ? WHERE id = ?");
            $stmt->execute([$name, $slug, $description, $link, $employeeContact, $id]);
            $message = 'Partner updated successfully.';
            $messageType = 'success';
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);

        // Check for linked courses
        $checkStmt = $db->prepare("SELECT COUNT(*) FROM courses WHERE LearningHubPartner = ?");
        $checkStmt->execute([$id]);
        $linkedCourses = $checkStmt->fetchColumn();

        if ($linkedCourses > 0) {
            $message = "Cannot delete: this partner is linked to $linkedCourses course(s). Unlink the courses first.";
            $messageType = 'danger';
        } else {
            // Delete contacts first
            $db->prepare("DELETE FROM partner_contacts WHERE partner_id = ?")->execute([$id]);
            $db->prepare("DELETE FROM partners WHERE id = ?")->execute([$id]);
            $message = 'Partner deleted successfully.';
            $messageType = 'success';
        }
    } elseif ($action === 'add_contact') {
        $partnerId = (int)($_POST['partner_id'] ?? 0);
        $contactName = trim($_POST['contact_name'] ?? '');
        $contactEmail = trim($_POST['contact_email'] ?? '');
        $contactTitle = trim($_POST['contact_title'] ?? '');
        $contactRole = trim($_POST['contact_role'] ?? '');
        $contactIdir = trim($_POST['contact_idir'] ?? '');

        if (empty($contactName)) {
            $message = 'Contact name is required.';
            $messageType = 'danger';
        } else {
            $stmt = $db->prepare("INSERT INTO partner_contacts (partner_id, name, email, title, role, idir, added_at) VALUES (?, ?, ?, ?, ?, ?, datetime('now'))");
            $stmt->execute([$partnerId, $contactName, $contactEmail, $contactTitle, $contactRole, $contactIdir]);
            $message = 'Contact added successfully.';
            $messageType = 'success';
            // Redirect back to edit view
            header("Location: dashboard.php?edit=$partnerId&contact_added=1");
            exit;
        }
    } elseif ($action === 'delete_contact') {
        $contactId = (int)($_POST['contact_id'] ?? 0);
        $partnerId = (int)($_POST['partner_id'] ?? 0);

        $db->prepare("DELETE FROM partner_contacts WHERE id = ?")->execute([$contactId]);
        $message = 'Contact removed.';
        $messageType = 'success';
        header("Location: dashboard.php?edit=$partnerId&contact_deleted=1");
        exit;
    }
}

// Handle flash messages from redirects
if (isset($_GET['contact_added'])) {
    $message = 'Contact added successfully.';
    $messageType = 'success';
} elseif (isset($_GET['contact_deleted'])) {
    $message = 'Contact removed.';
    $messageType = 'success';
}

// Get filter parameters
$search = $_GET['search'] ?? '';
$sortOrder = $_GET['sort'] ?? 'name';

// Build query
$conditions = [];
$params = [];

if ($search) {
    $conditions[] = "(p.name LIKE :search OR p.description LIKE :search OR p.employee_facing_contact LIKE :search)";
    $params[':search'] = '%' . $search . '%';
}

$whereClause = !empty($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '';

$orderBy = match ($sortOrder) {
    'recent' => 'p.id DESC',
    'courses' => 'course_count DESC, p.name ASC',
    default => 'p.name ASC'
};

$query = "
    SELECT p.*, COUNT(c.CourseID) as course_count
    FROM partners p
    LEFT JOIN courses c ON c.LearningHubPartner = p.id
    $whereClause
    GROUP BY p.id
    ORDER BY $orderBy
";

$stmt = $db->prepare($query);
$stmt->execute($params);
$partners = $stmt->fetchAll();

// Get partner for editing if edit parameter is present
$editPartner = null;
$editContacts = [];
if (isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];
    $stmt = $db->prepare("SELECT * FROM partners WHERE id = ?");
    $stmt->execute([$editId]);
    $editPartner = $stmt->fetch();

    if ($editPartner) {
        $contactStmt = $db->prepare("SELECT * FROM partner_contacts WHERE partner_id = ? ORDER BY name");
        $contactStmt->execute([$editId]);
        $editContacts = $contactStmt->fetchAll();
    }
}

// Check if we're in create mode
$createMode = isset($_GET['create']);

$page_title = 'Partners Dashboard';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar Filters -->
        <div class="col-md-3 bg-body-tertiary-subtle border-end p-4" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Filters</h2>

            <form method="get" action="">
                <!-- Search -->
                <div class="mb-4">
                    <label for="search" class="form-label">Search</label>
                    <input type="text" class="form-control" id="search" name="search"
                           value="<?= htmlspecialchars($search) ?>"
                           placeholder="Name, description, contact...">
                </div>

                <!-- Sort Order -->
                <div class="mb-4">
                    <label for="sort" class="form-label">Sort By</label>
                    <select class="form-select" id="sort" name="sort">
                        <option value="name" <?= $sortOrder === 'name' ? 'selected' : '' ?>>Name</option>
                        <option value="recent" <?= $sortOrder === 'recent' ? 'selected' : '' ?>>Recently Added</option>
                        <option value="courses" <?= $sortOrder === 'courses' ? 'selected' : '' ?>>Course Count</option>
                    </select>
                </div>

                <div class="d-grid gap-2">
                    <button type="submit" class="btn btn-primary">Apply Filters</button>
                    <a href="dashboard.php" class="btn btn-outline-secondary">Clear All</a>
                </div>
            </form>

            <hr>

            <div class="d-grid gap-2">
                <a href="<?= $base ?>/partners.php" class="btn btn-outline-secondary">Public Partners View</a>
            </div>
        </div>

        <!-- Main Content -->
        <div class="col p-4">
            <!-- Header -->
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h1 class="mb-2">Partners Dashboard</h1>
                        <p class="text-body-secondary mb-0">Manage learning partner organizations and contacts</p>
                    </div>
                    <div class="d-flex align-items-center gap-3">
                        <span class="text-body-emphasis"><strong><?= count($partners) ?></strong> partner<?= count($partners) !== 1 ? 's' : '' ?></span>
                        <?php if (!$editPartner && !$createMode) : ?>
                            <a href="dashboard.php?create" class="btn btn-primary">Add Partner</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Messages -->
            <?php if ($message) : ?>
            <div class="alert alert-<?= htmlspecialchars($messageType) ?> alert-dismissible fade show" role="alert">
                <?= htmlspecialchars($message) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
            <?php endif; ?>

            <!-- Create Form -->
            <?php if ($createMode && !$editPartner) : ?>
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">Add New Partner</h2>
                </div>
                <div class="card-body">
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="create">

                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="name" class="form-label">Partner Name</label>
                                    <input type="text" class="form-control" id="name" name="name" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="slug" class="form-label">Slug <small class="text-body-secondary">(auto-generated if blank)</small></label>
                                    <input type="text" class="form-control" id="slug" name="slug">
                                </div>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="link" class="form-label">LearningHUB Link</label>
                                    <input type="url" class="form-control" id="link" name="link" placeholder="https://...">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="employee_facing_contact" class="form-label">Employee-Facing Contact</label>
                                    <input type="text" class="form-control" id="employee_facing_contact" name="employee_facing_contact"
                                           placeholder="Email or name">
                                </div>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="description" class="form-label">Description</label>
                            <textarea class="form-control" id="description" name="description" rows="4"></textarea>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Create Partner</button>
                            <a href="dashboard.php" class="btn btn-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <!-- Edit Form -->
            <?php if ($editPartner) : ?>
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">Edit Partner: <?= htmlspecialchars($editPartner['name']) ?></h2>
                </div>
                <div class="card-body">
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="id" value="<?= $editPartner['id'] ?>">

                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="edit_name" class="form-label">Partner Name</label>
                                    <input type="text" class="form-control" id="edit_name" name="name"
                                           value="<?= htmlspecialchars($editPartner['name']) ?>" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="edit_slug" class="form-label">Slug</label>
                                    <input type="text" class="form-control" id="edit_slug" name="slug"
                                           value="<?= htmlspecialchars($editPartner['slug'] ?? '') ?>">
                                </div>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="edit_link" class="form-label">LearningHUB Link</label>
                                    <input type="url" class="form-control" id="edit_link" name="link"
                                           value="<?= htmlspecialchars($editPartner['link'] ?? '') ?>">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="edit_employee_contact" class="form-label">Employee-Facing Contact</label>
                                    <input type="text" class="form-control" id="edit_employee_contact" name="employee_facing_contact"
                                           value="<?= htmlspecialchars($editPartner['employee_facing_contact'] ?? '') ?>">
                                </div>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="edit_description" class="form-label">Description</label>
                            <textarea class="form-control" id="edit_description" name="description" rows="4"><?= htmlspecialchars($editPartner['description'] ?? '') ?></textarea>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Update Partner</button>
                            <a href="dashboard.php" class="btn btn-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Contacts for this partner -->
            <div class="card bg-body-tertiary-subtle mb-4">
                <div class="card-header">
                    <h2 class="h5 mb-0">Contacts for <?= htmlspecialchars($editPartner['name']) ?></h2>
                </div>
                <div class="card-body">
                    <?php if (!empty($editContacts)) : ?>
                    <div class="table-responsive mb-4">
                        <table class="table table-hover mb-0">
                            <thead class="table-dark-subtle">
                                <tr>
                                    <th scope="col">Name</th>
                                    <th scope="col">Email</th>
                                    <th scope="col">Title</th>
                                    <th scope="col">Role</th>
                                    <th scope="col">IDIR</th>
                                    <th scope="col"><span class="visually-hidden">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($editContacts as $contact) : ?>
                                <tr>
                                    <td><?= htmlspecialchars($contact['name']) ?></td>
                                    <td>
                                        <?php if ($contact['email']) : ?>
                                            <a href="mailto:<?= htmlspecialchars($contact['email']) ?>"><?= htmlspecialchars($contact['email']) ?></a>
                                        <?php else : ?>
                                            <span class="text-body-secondary">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($contact['title'] ?? '') ?></td>
                                    <td><?= htmlspecialchars($contact['role'] ?? '') ?></td>
                                    <td><?= htmlspecialchars($contact['idir'] ?? '') ?></td>
                                    <td>
                                        <form method="post" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete_contact">
                                            <input type="hidden" name="contact_id" value="<?= $contact['id'] ?>">
                                            <input type="hidden" name="partner_id" value="<?= $editPartner['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php else : ?>
                        <p class="text-body-secondary mb-4">No contacts for this partner.</p>
                    <?php endif; ?>

                    <!-- Add Contact Form -->
                    <h3 class="h6 mb-3">Add Contact</h3>
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="add_contact">
                        <input type="hidden" name="partner_id" value="<?= $editPartner['id'] ?>">

                        <div class="row">
                            <div class="col-md-4">
                                <div class="mb-3">
                                    <label for="contact_name" class="form-label">Name</label>
                                    <input type="text" class="form-control" id="contact_name" name="contact_name" required>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="mb-3">
                                    <label for="contact_email" class="form-label">Email</label>
                                    <input type="email" class="form-control" id="contact_email" name="contact_email">
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="mb-3">
                                    <label for="contact_idir" class="form-label">IDIR</label>
                                    <input type="text" class="form-control" id="contact_idir" name="contact_idir">
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-4">
                                <div class="mb-3">
                                    <label for="contact_title" class="form-label">Title</label>
                                    <input type="text" class="form-control" id="contact_title" name="contact_title">
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="mb-3">
                                    <label for="contact_role" class="form-label">Role</label>
                                    <input type="text" class="form-control" id="contact_role" name="contact_role">
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="mb-3 d-flex align-items-end">
                                    <button type="submit" class="btn btn-outline-primary w-100">Add Contact</button>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <!-- Partners List -->
            <?php if (count($partners) > 0) : ?>
            <div class="card bg-body-tertiary-subtle">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead class="table-dark-subtle">
                                <tr>
                                    <th scope="col">Name</th>
                                    <th scope="col">Employee Contact</th>
                                    <th scope="col" class="text-center">Courses</th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($partners as $partner) : ?>
                                <tr <?= ($editPartner && $editPartner['id'] == $partner['id']) ? 'class="table-active"' : '' ?>>
                                    <td>
                                        <a href="<?= $base ?>/partner_view.php?id=<?= $partner['id'] ?>" class="text-decoration-none">
                                            <strong><?= htmlspecialchars($partner['name']) ?></strong>
                                        </a>
                                        <?php if ($partner['slug']) : ?>
                                            <br><small class="text-body-secondary"><?= htmlspecialchars($partner['slug']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($partner['employee_facing_contact']) : ?>
                                            <?php if (filter_var($partner['employee_facing_contact'], FILTER_VALIDATE_EMAIL)) : ?>
                                                <a href="mailto:<?= htmlspecialchars($partner['employee_facing_contact']) ?>" class="text-decoration-none">
                                                    <?= htmlspecialchars($partner['employee_facing_contact']) ?>
                                                </a>
                                            <?php else : ?>
                                                <?= htmlspecialchars($partner['employee_facing_contact']) ?>
                                            <?php endif; ?>
                                        <?php else : ?>
                                            <span class="text-body-secondary">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($partner['course_count'] > 0) : ?>
                                            <span class="badge bg-primary"><?= $partner['course_count'] ?></span>
                                        <?php else : ?>
                                            <span class="badge bg-secondary-subtle text-body-emphasis">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="d-flex gap-1">
                                            <a href="dashboard.php?edit=<?= $partner['id'] ?>" class="btn btn-sm btn-outline-primary">Edit</a>
                                            <a href="<?= $base ?>/partner_view.php?id=<?= $partner['id'] ?>" class="btn btn-sm btn-outline-secondary">View</a>
                                            <form method="post" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= $partner['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php else : ?>
            <div class="card bg-body-tertiary-subtle">
                <div class="card-body text-center py-5">
                    <p class="h5 text-body-secondary mb-3">No partners found</p>
                    <p class="text-body-secondary mb-0">Try adjusting your search or <a href="dashboard.php?create">add a new partner</a>.</p>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
