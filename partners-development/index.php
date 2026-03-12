<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth();

$base = APP_BASE_PATH;
$message = '';
$messageType = '';

// Handle delete (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    requireAuth(true);
    requireCSRFToken();
    $deleteId = (int)($_POST['id'] ?? 0);

    // Check for linked courses
    $countStmt = $db->prepare("SELECT COUNT(*) FROM courses_development_partners WHERE development_partner_id = ?");
    $countStmt->execute([$deleteId]);
    $linkedCourses = $countStmt->fetchColumn();

    if ($linkedCourses > 0) {
        $message = "Cannot delete: this partner is linked to $linkedCourses course(s). Remove the course links first.";
        $messageType = 'danger';
    } else {
        $stmt = $db->prepare("DELETE FROM development_partners WHERE id = ?");
        $stmt->execute([$deleteId]);
        $message = 'Development partner deleted.';
        $messageType = 'success';
    }
}

// Check for flash messages from other pages
if (isset($_GET['created'])) {
    $message = 'Development partner created.';
    $messageType = 'success';
} elseif (isset($_GET['updated'])) {
    $message = 'Development partner updated.';
    $messageType = 'success';
}

// Load all partners with course counts
$partners = $db->query("
    SELECT dp.*, COUNT(cdp.course_id) as course_count
    FROM development_partners dp
    LEFT JOIN courses_development_partners cdp ON dp.id = cdp.development_partner_id
    GROUP BY dp.id
    ORDER BY dp.name
")->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Development Partners';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col p-4">
            <!-- Header -->
            <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h1 class="mb-2">Development Partners</h1>
                        <p class="text-body-secondary mb-0">External development and consulting partners</p>
                    </div>
                    <div class="d-flex align-items-center gap-3">
                        <span class="text-body-emphasis"><strong><?= count($partners) ?></strong> partner<?= count($partners) !== 1 ? 's' : '' ?></span>
                        <?php if (isSuperUser()) : ?>
                            <a href="<?= $base ?>/partners-development/create.php" class="btn btn-primary">Add Partner</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <?php if ($message) : ?>
                <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>

            <?php if (empty($partners)) : ?>
                <div class="card bg-body-tertiary-subtle">
                    <div class="card-body text-center py-5">
                        <p class="h5 text-body-secondary mb-3">No development partners found</p>
                        <p class="text-body-secondary mb-0">No development partners have been added yet.</p>
                    </div>
                </div>
            <?php else : ?>
                <div class="card bg-body-tertiary-subtle">
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead class="table-dark-subtle">
                                    <tr>
                                        <th scope="col">Name</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Type</th>
                                        <th scope="col">Contact</th>
                                        <th scope="col" class="text-center">Courses</th>
                                        <?php if (isSuperUser()) : ?>
                                            <th scope="col">Actions</th>
                                        <?php endif; ?>
                                    </tr>
                                </thead>
                            <tbody>
                                <?php foreach ($partners as $partner) : ?>
                                    <tr>
                                        <td>
                                            <a href="<?= $base ?>/partners-development/view.php?id=<?= $partner['id'] ?>" class="text-decoration-none">
                                                <strong><?= htmlspecialchars($partner['name']) ?></strong>
                                            </a>
                                            <?php if ($partner['description']) : ?>
                                                <br><small class="text-body-secondary"><?= htmlspecialchars(mb_strimwidth($partner['description'], 0, 100, '...')) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge bg-<?= $partner['status'] === 'active' ? 'success' : 'secondary' ?>">
                                                <?= htmlspecialchars(ucfirst($partner['status'])) ?>
                                            </span>
                                        </td>
                                        <td><?= htmlspecialchars(ucfirst($partner['type'] ?? '')) ?></td>
                                        <td>
                                            <?php if ($partner['contact_name']) : ?>
                                                <?= htmlspecialchars($partner['contact_name']) ?>
                                                <?php if ($partner['contact_email']) : ?>
                                                    <br><small><a href="mailto:<?= htmlspecialchars($partner['contact_email']) ?>"><?= htmlspecialchars($partner['contact_email']) ?></a></small>
                                                <?php endif; ?>
                                            <?php else : ?>
                                                <span class="text-body-secondary">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center">
                                            <?php if ($partner['course_count'] > 0) : ?>
                                                <a href="<?= $base ?>/partners-development/view.php?id=<?= $partner['id'] ?>"><?= $partner['course_count'] ?></a>
                                            <?php else : ?>
                                                0
                                            <?php endif; ?>
                                        </td>
                                        <?php if (isSuperUser()) : ?>
                                            <td>
                                                <a href="<?= $base ?>/partners-development/edit.php?id=<?= $partner['id'] ?>" class="btn btn-sm btn-outline-primary me-1">Edit</a>
                                                <form method="post" class="d-inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="id" value="<?= $partner['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                                </form>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
