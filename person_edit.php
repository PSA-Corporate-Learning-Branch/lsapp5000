<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth();

$idir = $_GET['id'] ?? '';
if (empty($idir)) {
    header('Location: people.php');
    exit;
}

// Only superadmins or the person themselves can edit
$currentUser = getAuthenticatedUser();
if (!isSuperUser() && $currentUser !== $idir) {
    showAccessDenied('Insufficient Privileges', 'You can only edit your own profile.');
    exit;
}

$message = '';
$messageType = '';

// Load teams for the Role dropdown
$teams = $db->query("SELECT id, name FROM teams ORDER BY sort_order")->fetchAll(PDO::FETCH_ASSOC);

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $name = sanitizeText($_POST['name'] ?? '');
    $preferredName = sanitizeText($_POST['preferred_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $title = sanitizeText($_POST['title'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $pronouns = sanitizeText($_POST['pronouns'] ?? '');
    $status = $_POST['status'] ?? 'Active';
    $role = $_POST['role'] ?? '';
    $director = sanitizeText($_POST['director'] ?? '');
    $super = $_POST['super'] ?? '0';

    // Non-superadmins can't change status, role, director, or super
    if (!isSuperUser()) {
        $status = null;
        $role = null;
        $director = null;
        $super = null;
    }

    if (empty($name)) {
        $message = 'Name is required.';
        $messageType = 'danger';
    } else {
        $sql = "UPDATE people SET Name = :name, preferred_name = :preferred_name,
                    Email = :email, Title = :title,
                    Phone = :phone, Pronouns = :pronouns";
        $params = [
            ':idir' => $idir,
            ':name' => $name,
            ':preferred_name' => $preferredName ?: null,
            ':email' => $email,
            ':title' => $title,
            ':phone' => $phone,
            ':pronouns' => $pronouns,
        ];

        if (isSuperUser()) {
            $sql .= ", Status = :status, Role = :role, Director = :director, Super = :super";
            $params[':status'] = $status;
            $params[':role'] = $role ?: null;
            $params[':director'] = $director ?: null;
            $params[':super'] = $super;
        }

        $sql .= " WHERE IDIR = :idir";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        $_SESSION['settings_message'] = 'Profile updated.';
        $_SESSION['settings_message_type'] = 'success';
        header('Location: ' . APP_BASE_PATH . '/person_view.php?id=' . urlencode($idir));
        exit;
    }
}

// Load person
$stmt = $db->prepare("SELECT * FROM people WHERE IDIR = ?");
$stmt->execute([$idir]);
$person = $stmt->fetch();

if (!$person) {
    header('Location: people.php');
    exit;
}

$page_title = 'Edit ' . htmlspecialchars($person['Name']);
include 'includes/header.php';
$base = APP_BASE_PATH;
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/people.php">People</a></li>
            <li class="breadcrumb-item"><a href="<?= $base ?>/person_view.php?id=<?= htmlspecialchars(urlencode($idir)) ?>"><?= htmlspecialchars($person['Name']) ?></a></li>
            <li class="breadcrumb-item active">Edit</li>
        </ol>
    </nav>

    <div class="row justify-content-center">
        <div class="col-md-8 col-lg-6">
            <div class="card">
                <div class="card-header">
                    <h1 class="h5 mb-0">Edit Profile — <?= htmlspecialchars($person['Name']) ?></h1>
                </div>
                <div class="card-body">
                    <?php if ($message) : ?>
                        <div class="alert alert-<?= htmlspecialchars($messageType) ?>" role="alert">
                            <?= htmlspecialchars($message) ?>
                        </div>
                    <?php endif; ?>

                    <form method="post">
                        <?= csrfField() ?>

                        <div class="mb-3">
                            <label class="form-label">IDIR</label>
                            <input type="text" class="form-control" value="<?= htmlspecialchars($person['IDIR']) ?>" disabled>
                        </div>

                        <div class="mb-3">
                            <label for="name" class="form-label">Legal Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="name" name="name"
                                   value="<?= htmlspecialchars($person['Name'] ?? '') ?>" required>
                            <div class="form-text">Official name from the employee directory.</div>
                        </div>

                        <div class="mb-3">
                            <label for="preferred_name" class="form-label">Preferred Name</label>
                            <input type="text" class="form-control" id="preferred_name" name="preferred_name"
                                   value="<?= htmlspecialchars($person['preferred_name'] ?? '') ?>"
                                   placeholder="Leave blank to use legal name">
                            <div class="form-text">If you go by a different first name, enter it here. It will replace your first name throughout the app (e.g., "Alex Smith" instead of "Alexander Smith").</div>
                        </div>

                        <div class="mb-3">
                            <label for="email" class="form-label">Email</label>
                            <input type="email" class="form-control" id="email" name="email"
                                   value="<?= htmlspecialchars($person['Email'] ?? '') ?>">
                        </div>

                        <div class="mb-3">
                            <label for="title" class="form-label">Title</label>
                            <input type="text" class="form-control" id="title" name="title"
                                   value="<?= htmlspecialchars($person['Title'] ?? '') ?>">
                        </div>

                        <div class="mb-3">
                            <label for="phone" class="form-label">Phone</label>
                            <input type="text" class="form-control" id="phone" name="phone"
                                   value="<?= htmlspecialchars($person['Phone'] ?? '') ?>">
                        </div>

                        <div class="mb-3">
                            <label for="pronouns" class="form-label">Pronouns</label>
                            <input type="text" class="form-control" id="pronouns" name="pronouns"
                                   value="<?= htmlspecialchars($person['Pronouns'] ?? '') ?>">
                        </div>

                        <?php if (isSuperUser()) : ?>
                            <hr>
                            <p class="text-body-secondary small">Admin-only fields</p>

                            <div class="mb-3">
                                <label for="status" class="form-label">Status</label>
                                <select class="form-select" id="status" name="status">
                                    <?php foreach (['Active', 'Inactive', 'Requested'] as $s) : ?>
                                        <option value="<?= $s ?>" <?= ($person['Status'] ?? '') === $s ? 'selected' : '' ?>>
                                            <?= $s ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="mb-3">
                                <label for="role" class="form-label">Team</label>
                                <select class="form-select" id="role" name="role">
                                    <option value="">— None —</option>
                                    <?php foreach ($teams as $team) : ?>
                                        <option value="<?= htmlspecialchars($team['id']) ?>"
                                                <?= ($person['Role'] ?? '') === $team['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($team['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="mb-3">
                                <label for="director" class="form-label">Director</label>
                                <input type="text" class="form-control" id="director" name="director"
                                       value="<?= htmlspecialchars($person['Director'] ?? '') ?>">
                            </div>

                            <div class="mb-3 form-check">
                                <input type="hidden" name="super" value="0">
                                <input type="checkbox" class="form-check-input" id="super" name="super" value="1"
                                       <?= ((int)$person['Super'] === 1 || $person['Super'] === 'Yes') ? 'checked' : '' ?>>
                                <label class="form-check-label" for="super">Super User (Admin)</label>
                            </div>
                        <?php endif; ?>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Save Changes</button>
                            <a href="<?= $base ?>/person_view.php?id=<?= htmlspecialchars(urlencode($idir)) ?>" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
