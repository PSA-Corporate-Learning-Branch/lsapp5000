<?php
require_once __DIR__ . '/includes/auth.php';
reviewRequireAuth();

$reviewBase = RESOURCE_REVIEW_BASE_PATH;
$id = $_GET['id'] ?? null;

if (!$id) {
    header('Location: ' . $reviewBase . '/');
    exit;
}

$stmt = $db->prepare("SELECT * FROM resource_reviews WHERE review_id = ?");
$stmt->execute([$id]);
$review = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$review) {
    header('Location: ' . $reviewBase . '/');
    exit;
}

if (!reviewCanEdit($review['created_by'])) {
    http_response_code(403);
    echo '<h1>403 Forbidden</h1><p>You can only edit your own reviews.</p>';
    exit;
}

// Load form options
$courses = $db->query("
    SELECT c.course_id, c.course_name, t.name AS topic, a.name AS audience, dm.name AS method, p.name AS partner_name
    FROM _courses c
    LEFT JOIN partners p ON c.learninghub_partner_id = p.id
    LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
    LEFT JOIN audiences a ON a.id = c.audience_id
    LEFT JOIN topics t ON t.id = c.topic_id
    WHERE c.status = 'Active' ORDER BY c.course_name
")->fetchAll(PDO::FETCH_ASSOC);
$topics = $db->query("SELECT name FROM topics ORDER BY display_order, name")->fetchAll(PDO::FETCH_COLUMN);
$audiences = $db->query("SELECT name FROM audiences ORDER BY display_order, name")->fetchAll(PDO::FETCH_COLUMN);
$partners = $db->query("SELECT name FROM partners WHERE status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);

$formAction = 'update';

$page_title = 'Edit: ' . $review['resource_name'];
include __DIR__ . '/includes/header.php';
?>

<div class="container py-4" style="max-width: 960px;">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $reviewBase ?>/" class="text-decoration-none">Reviews</a></li>
            <li class="breadcrumb-item"><a href="<?= $reviewBase ?>/view.php?id=<?= urlencode($review['review_id']) ?>" class="text-decoration-none"><?= htmlspecialchars($review['resource_name']) ?></a></li>
            <li class="breadcrumb-item active" aria-current="page">Edit</li>
        </ol>
    </nav>

    <h1 class="mb-2">Edit Review</h1>
    <p class="text-body-secondary">
        <code><?= htmlspecialchars($review['review_id']) ?></code>
        &middot; Created by <?= htmlspecialchars($review['created_by']) ?>
        on <?= htmlspecialchars(date('M j, Y', strtotime($review['created_at']))) ?>
    </p>

    <?php include __DIR__ . '/includes/form.php'; ?>
</div>

<?php include reviewIncludesDir() . '/easymde.php'; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
