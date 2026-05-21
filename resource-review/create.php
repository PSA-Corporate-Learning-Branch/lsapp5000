<?php
require_once __DIR__ . '/includes/auth.php';
reviewRequireAuth();

$reviewBase = RESOURCE_REVIEW_BASE_PATH;

// Load form options from database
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

$review = [];
$formAction = 'create';

// Pre-fill from course if provided via query string
if (!empty($_GET['courseid'])) {
    $stmt = $db->prepare("
        SELECT c.course_id, c.course_name, t.name AS topic, a.name AS audience, dm.name AS method, p.name as partner_name
        FROM _courses c
        LEFT JOIN partners p ON c.learninghub_partner_id = p.id
        LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
        LEFT JOIN audiences a ON a.id = c.audience_id
        LEFT JOIN topics t ON t.id = c.topic_id
        WHERE c.course_id = ?
    ");
    $stmt->execute([$_GET['courseid']]);
    $prefill = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($prefill) {
        $review['resource_type'] = 'Corporate catalog course';
        $review['course_id'] = $prefill['course_id'];
        $review['resource_name'] = $prefill['course_name'];
        $review['topic'] = $prefill['topic'];
        $review['audience'] = $prefill['audience'];
        $review['delivery_method'] = $prefill['method'];
        $review['resource_owner'] = $prefill['partner_name'];
    }
}

$page_title = 'New Resource Review';
include __DIR__ . '/includes/header.php';
?>

<div class="container py-4" style="max-width: 960px;">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $reviewBase ?>/" class="text-decoration-none">Reviews</a></li>
            <li class="breadcrumb-item active" aria-current="page">New Review</li>
        </ol>
    </nav>

    <h1 class="mb-2">New Learning Resource Review</h1>
    <p class="text-body-secondary mb-0">Collect consistent data about learning resources and ensure alignment with the
        <a href="https://learningcentre.gww.gov.bc.ca/learninghub/what-is-corp-learning-framework/" target="_blank" rel="noopener">Corporate Learning Framework</a>.</p>
    <p class="text-body-secondary">All text areas support <a href="https://www.markdownguide.org/getting-started/" target="_blank" rel="noopener">Markdown formatting</a>.</p>

    <?php if (!empty($_SESSION['review_error'])) : ?>
        <div class="alert alert-danger"><?= htmlspecialchars($_SESSION['review_error']) ?></div>
        <?php unset($_SESSION['review_error']); ?>
    <?php endif; ?>

    <?php include __DIR__ . '/includes/form.php'; ?>
</div>

<?php include reviewIncludesDir() . '/easymde.php'; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
