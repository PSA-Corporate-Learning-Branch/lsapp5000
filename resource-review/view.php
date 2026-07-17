<?php
require_once __DIR__ . '/includes/auth.php';
require_once reviewIncludesDir() . '/Parsedown.php';
reviewRequireAuth();

$reviewBase = RESOURCE_REVIEW_BASE_PATH;
$currentUser = reviewGetCurrentUser();
$id = $_GET['id'] ?? null;

if (!$id) {
    header('Location: ' . $reviewBase . '/');
    exit;
}

$stmt = $db->prepare("
    SELECT r.*, c.course_name
    FROM resource_reviews r
    LEFT JOIN courses c ON r.course_id = c.course_id
    WHERE r.review_id = ?
");
$stmt->execute([$id]);
$review = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$review) {
    header('Location: ' . $reviewBase . '/');
    exit;
}

// Non-admins can only view their own reviews
if (strtolower($review['created_by']) !== $currentUser && !reviewIsAdmin()) {
    http_response_code(403);
    echo '<h1>403 Forbidden</h1><p>You can only view your own reviews.</p>';
    exit;
}

$parsedown = new Parsedown();
$parsedown->setSafeMode(true);

$canEdit = reviewCanEdit($review['created_by']);

$page_title = $review['resource_name'];
include __DIR__ . '/includes/header.php';

$principles = [
    ['key' => 'principle_learner_centre', 'label' => '1. Place learners at the centre'],
    ['key' => 'principle_business_priority', 'label' => '2. Aligned with business priorities'],
    ['key' => 'principle_available_jit', 'label' => '3. Available and just-in-time'],
    ['key' => 'principle_empower_growth', 'label' => '4. Empower career growth'],
    ['key' => 'principle_promote_connectedness', 'label' => '5. Promote connectedness'],
    ['key' => 'principle_anchor_content', 'label' => '6. Anchor on established content'],
    ['key' => 'principle_encourage_reflection', 'label' => '7. Encourage reflection'],
];

function renderMarkdown(Parsedown $pd, ?string $text): string
{
    if (!$text) {
        return '<span class="text-body-secondary">&mdash;</span>';
    }
    return $pd->text($text);
}

function renderYesNo(?string $val): string
{
    if (!$val) {
        return '<span class="text-body-secondary">&mdash;</span>';
    }
    $class = match ($val) {
        'Yes' => 'bg-success-subtle text-success-emphasis',
        'No' => 'bg-danger-subtle text-danger-emphasis',
        default => 'bg-warning-subtle text-warning-emphasis',
    };
    return '<span class="badge ' . $class . '">' . htmlspecialchars($val) . '</span>';
}
?>

<div class="container py-4" style="max-width: 960px;">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $reviewBase ?>/" class="text-decoration-none">Reviews</a></li>
            <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($review['resource_name']) ?></li>
        </ol>
    </nav>

    <?php if (isset($_GET['created'])) : ?>
        <div class="alert alert-success">Review created successfully.</div>
    <?php elseif (isset($_GET['updated'])) : ?>
        <div class="alert alert-success">Review updated successfully.</div>
    <?php endif; ?>

    <!-- Header Card -->
    <div class="card mb-4">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <h1 class="mb-1"><?= htmlspecialchars($review['resource_name']) ?></h1>
                    <p class="text-body-secondary mb-2">
                        <code><?= htmlspecialchars($review['review_id']) ?></code>
                    </p>
                </div>
                <div class="d-flex gap-2 align-items-center">
                    <?php if ($review['status'] === 'Completed') : ?>
                        <span class="badge bg-success-subtle text-success-emphasis fs-6">Completed</span>
                    <?php else : ?>
                        <span class="badge bg-secondary-subtle text-body-emphasis fs-6">Draft</span>
                    <?php endif; ?>
                    <?php if ($review['principle_overall_percent']) : ?>
                        <?php
                        $pct = (int)$review['principle_overall_percent'];
                        $alignClass = match (true) {
                            $pct >= 100 => 'bg-success-subtle text-success-emphasis',
                            $pct >= 75 => 'bg-primary-subtle text-primary-emphasis',
                            $pct >= 50 => 'bg-warning-subtle text-warning-emphasis',
                            default => 'bg-danger-subtle text-danger-emphasis',
                        };
    ?>
                        <span class="badge <?= $alignClass ?> fs-6"><?= $pct ?>% aligned</span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="row mt-3">
                <div class="col-md-3"><strong class="text-body-secondary">Type:</strong><br><?= htmlspecialchars($review['resource_type']) ?></div>
                <div class="col-md-3"><strong class="text-body-secondary">Partner:</strong><br><?= htmlspecialchars($review['resource_owner'] ?: "\xE2\x80\x94") ?></div>
                <div class="col-md-2"><strong class="text-body-secondary">Delivery:</strong><br><?= htmlspecialchars($review['delivery_method'] ?: "\xE2\x80\x94") ?></div>
                <div class="col-md-2"><strong class="text-body-secondary">Audience:</strong><br><?= htmlspecialchars($review['audience'] ?: "\xE2\x80\x94") ?></div>
                <div class="col-md-2"><strong class="text-body-secondary">Topic:</strong><br><?= htmlspecialchars($review['topic'] ?: "\xE2\x80\x94") ?></div>
            </div>

            <?php if ($review['course_id']) : ?>
            <div class="mt-3">
                <strong class="text-body-secondary">Linked Course:</strong>
                <a href="<?= APP_BASE_PATH ?>/course.php?id=<?= urlencode($review['course_id']) ?>"><?= htmlspecialchars($review['course_name'] ?: $review['course_id']) ?></a>
            </div>
            <?php endif; ?>

            <div class="row mt-3">
                <div class="col-md-6">
                    <small class="text-body-secondary">Created: <?= htmlspecialchars(date('F j, Y g:i A', strtotime($review['created_at']))) ?> by <?= htmlspecialchars($review['created_by']) ?></small>
                </div>
                <?php if ($review['updated_at']) : ?>
                <div class="col-md-6">
                    <small class="text-body-secondary">Updated: <?= htmlspecialchars(date('F j, Y g:i A', strtotime($review['updated_at']))) ?><?= $review['updated_by'] ? ' by ' . htmlspecialchars($review['updated_by']) : '' ?></small>
                </div>
                <?php endif; ?>
            </div>

            <?php if ($canEdit || reviewIsSuper()) : ?>
            <div class="mt-3 d-flex gap-2">
                <?php if ($canEdit) : ?>
                    <a href="<?= $reviewBase ?>/edit.php?id=<?= urlencode($review['review_id']) ?>" class="btn btn-primary">Edit Review</a>
                <?php endif; ?>
                <?php if (reviewIsSuper()) : ?>
                    <a href="<?= APP_BASE_PATH ?>/delete.php?type=resource_review&amp;id=<?= urlencode($review['review_id']) ?>"
                       class="btn btn-outline-danger" title="Permanently delete this review (super only)">Delete Review&hellip;</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Part 1 -->
    <?php if ($review['learning_outcomes'] || $review['notes']) : ?>
    <div class="card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">Learning Outcomes &amp; Notes</h2></div>
        <div class="card-body">
            <?php if ($review['learning_outcomes']) : ?>
                <h3 class="h6">Overall Learning Outcomes</h3>
                <div class="mb-3"><?= renderMarkdown($parsedown, $review['learning_outcomes']) ?></div>
            <?php endif; ?>
            <?php if ($review['notes']) : ?>
                <h3 class="h6">Notes</h3>
                <div><?= renderMarkdown($parsedown, $review['notes']) ?></div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Part 2 -->
    <?php if ($review['learning_metric'] || $review['measurable_outcomes'] || $review['organizational_baseline'] || $review['support_changing_skills']) : ?>
    <div class="card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">Priorities and Impact</h2></div>
        <div class="card-body">
            <?php foreach ([
                'learning_metric' => 'Learning Metric',
                'measurable_outcomes' => 'Measurable Outcomes for Organization',
                'organizational_baseline' => 'Current Organizational Baseline',
                'support_changing_skills' => 'Support Changing Skills',
            ] as $field => $label) : ?>
                <?php if ($review[$field]) : ?>
                    <h3 class="h6"><?= $label ?></h3>
                    <div class="mb-3"><?= renderMarkdown($parsedown, $review[$field]) ?></div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Part 3: Principles -->
    <div class="card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">BCPS Learning Principle Alignment</h2></div>
        <div class="card-body">
            <?php foreach ($principles as $p) :
                $key = $p['key'];
                $supportKey = $key . '_support';
                ?>
            <div class="border-bottom pb-3 mb-3">
                <div class="d-flex justify-content-between align-items-start">
                    <div class="fw-semibold"><?= $p['label'] ?></div>
                    <?= renderYesNo($review[$key]) ?>
                </div>
                <?php if ($review[$supportKey]) : ?>
                    <div class="mt-2 small"><?= renderMarkdown($parsedown, $review[$supportKey]) ?></div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>

            <?php if ($review['principle_overall_percent']) : ?>
            <div class="fw-semibold">
                Overall alignment: <span class="badge <?= $alignClass ?>"><?= $review['principle_overall_percent'] ?>%</span>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Part 4: Continuous Improvement -->
    <div class="card mb-4">
        <div class="card-header"><h2 class="h5 mb-0">Continuous Improvement</h2></div>
        <div class="card-body">
            <?php
            $ciQuestions = [
                ['key' => 'meets_accessibility', 'detail' => 'meets_accessibility_detail', 'label' => 'Meets accessibility standards'],
                ['key' => 'missing_content', 'detail' => 'missing_content_detail', 'label' => 'Missing key content or competency'],
                ['key' => 'reduces_risk', 'detail' => 'reduces_risk_detail', 'label' => 'Reduces risk to BCPS'],
                ['key' => 'significant_reach', 'detail' => 'significant_reach_detail', 'label' => 'Significant audience reach'],
                ['key' => 'recommended_updates', 'detail' => 'recommended_updates_detail', 'label' => 'Recommended improvements'],
                ['key' => 'resource_redirect', 'detail' => 'resource_redirect_detail', 'label' => 'Alternative resource available'],
            ];
            foreach ($ciQuestions as $q) : ?>
            <div class="border-bottom pb-3 mb-3">
                <div class="d-flex justify-content-between align-items-start">
                    <div class="fw-semibold"><?= $q['label'] ?></div>
                    <?php if ($review[$q['key']]) : ?>
                        <span class="badge bg-secondary-subtle text-body-emphasis"><?= htmlspecialchars($review[$q['key']]) ?></span>
                    <?php else : ?>
                        <span class="text-body-secondary">&mdash;</span>
                    <?php endif; ?>
                </div>
                <?php if ($review[$q['detail']]) : ?>
                    <div class="mt-2 small"><?= renderMarkdown($parsedown, $review[$q['detail']]) ?></div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>

            <?php if ($review['uncompleted_update_risk']) : ?>
            <div class="border-bottom pb-3 mb-3">
                <div class="fw-semibold">Risk if updates not completed</div>
                <div class="mt-2 small"><?= renderMarkdown($parsedown, $review['uncompleted_update_risk']) ?></div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
