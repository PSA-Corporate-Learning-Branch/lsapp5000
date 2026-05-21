<?php
require_once __DIR__ . '/includes/auth.php';
reviewRequireAuth();

$reviewBase = RESOURCE_REVIEW_BASE_PATH;
$currentUser = reviewGetCurrentUser();
$isAdmin = reviewIsAdmin();

// Get filter parameters
$search = $_GET['search'] ?? '';
$statusFilter = $_GET['status'] ?? '';
$typeFilter = $_GET['type'] ?? '';
$ownerFilter = $_GET['owner'] ?? '';
$mine = isset($_GET['mine']);
$sortOrder = $_GET['sort'] ?? 'newest';

// Get filter options from database
$typeOptions = $db->query("SELECT DISTINCT resource_type FROM resource_reviews WHERE resource_type IS NOT NULL ORDER BY resource_type")->fetchAll(PDO::FETCH_COLUMN);
$ownerOptions = $db->query("SELECT DISTINCT resource_owner FROM resource_reviews WHERE resource_owner IS NOT NULL AND resource_owner != '' ORDER BY resource_owner")->fetchAll(PDO::FETCH_COLUMN);

// Build query
$conditions = [];
$params = [];

if ($search) {
    $conditions[] = "(r.resource_name LIKE :search OR r.review_id LIKE :search OR r.created_by LIKE :search OR r.resource_owner LIKE :search)";
    $params[':search'] = '%' . $search . '%';
}

if ($statusFilter) {
    $conditions[] = "r.status = :status";
    $params[':status'] = $statusFilter;
}

if ($typeFilter) {
    $conditions[] = "r.resource_type = :type";
    $params[':type'] = $typeFilter;
}

if ($ownerFilter) {
    $conditions[] = "r.resource_owner = :owner";
    $params[':owner'] = $ownerFilter;
}

if ($mine) {
    $conditions[] = "LOWER(r.created_by) = :mine";
    $params[':mine'] = $currentUser;
}

$whereClause = !empty($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '';

$orderBy = match ($sortOrder) {
    'oldest' => 'r.created_at ASC',
    'name' => 'r.resource_name ASC',
    'alignment' => 'r.principle_overall_percent DESC, r.created_at DESC',
    default => 'r.created_at DESC'
};

$query = "
    SELECT r.*, c.course_name
    FROM resource_reviews r
    LEFT JOIN _courses c ON r.course_id = c.course_id
    $whereClause
    ORDER BY $orderBy
";

$stmt = $db->prepare($query);
$stmt->execute($params);
$reviews = $stmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Resource Reviews';
include __DIR__ . '/includes/header.php';
?>

<style>
.collapse-horizontal { transition: none !important; }
#mainContent { transition: none !important; }
@media (max-width: 768px) {
    #filterSidebar { position: fixed; top: 0; left: 0; height: 100vh; z-index: 1050; width: 300px !important; }
    #mainContent { margin-left: 0 !important; width: 100% !important; }
}
</style>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar Filters -->
        <div class="col-md-3 bg-body-tertiary border-end p-4 collapse collapse-horizontal show" id="filterSidebar" style="min-height: 100vh;">
            <h2 class="h5 mb-4">Filters</h2>

            <form method="get" action="">
                <div class="mb-4">
                    <label for="search-reviews" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Search</label>
                    <input type="text" class="form-control form-control-lg mb-3"
                           id="search-reviews" name="search" value="<?= htmlspecialchars($search) ?>"
                           placeholder="Name, ID, author...">
                </div>

                <div class="mb-4">
                    <label for="status-filter" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Status</label>
                    <select class="form-select" id="status-filter" name="status">
                        <option value="">All</option>
                        <option value="Draft" <?= $statusFilter === 'Draft' ? 'selected' : '' ?>>Draft</option>
                        <option value="Completed" <?= $statusFilter === 'Completed' ? 'selected' : '' ?>>Completed</option>
                    </select>
                </div>

                <?php if (!empty($typeOptions)) : ?>
                <div class="mb-4">
                    <label for="type-filter" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Resource Type</label>
                    <select class="form-select" id="type-filter" name="type">
                        <option value="">All</option>
                        <?php foreach ($typeOptions as $type) : ?>
                        <option value="<?= htmlspecialchars($type) ?>" <?= $typeFilter === $type ? 'selected' : '' ?>>
                            <?= htmlspecialchars($type) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <?php if (!empty($ownerOptions)) : ?>
                <div class="mb-4">
                    <label for="owner-filter" class="h6 text-body-emphasis fw-semibold mb-3 d-block">Partner</label>
                    <select class="form-select" id="owner-filter" name="owner">
                        <option value="">All</option>
                        <?php foreach ($ownerOptions as $owner) : ?>
                        <option value="<?= htmlspecialchars($owner) ?>" <?= $ownerFilter === $owner ? 'selected' : '' ?>>
                            <?= htmlspecialchars($owner) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <div class="mb-4">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="mine" value="1"
                               id="mine_only" <?= $mine ? 'checked' : '' ?>>
                        <label class="form-check-label fw-semibold" for="mine_only">My reviews only</label>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary w-100 mb-2">Apply Filters</button>
                <a href="<?= $reviewBase ?>/" class="btn btn-secondary w-100">Clear All</a>
            </form>
        </div>

        <!-- Main Content -->
        <div class="col p-4" id="mainContent">
            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                <div class="d-flex align-items-center justify-content-between">
                    <div class="d-flex align-items-center">
                        <button class="btn btn-outline-secondary me-3" type="button"
                                data-bs-toggle="collapse" data-bs-target="#filterSidebar"
                                aria-expanded="true" aria-controls="filterSidebar"
                                aria-label="Toggle sidebar">
                            <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                        </button>
                        <div>
                            <h1 class="mb-2">Resource Reviews<?= docInfoIcon('docs/guides/resource-reviews.md', 'About Resource Reviews') ?></h1>
                            <p class="text-body-secondary mb-0">Learning resource alignment reviews</p>
                        </div>
                    </div>
                    <div class="d-flex align-items-center">
                        <div class="text-body-emphasis me-3">
                            <strong><?= count($reviews) ?></strong> review<?= count($reviews) !== 1 ? 's' : '' ?>
                        </div>
                        <form method="get" class="d-flex me-3">
                            <?php foreach ($_GET as $key => $value) : ?>
                                <?php if ($key !== 'sort') : ?>
                                    <input type="hidden" name="<?= htmlspecialchars($key) ?>" value="<?= htmlspecialchars($value) ?>">
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <label for="sort-order" class="visually-hidden">Sort order</label>
                            <select name="sort" id="sort-order" class="form-select form-select-sm" style="width: auto;" onchange="this.form.submit()">
                                <option value="newest" <?= $sortOrder === 'newest' ? 'selected' : '' ?>>Newest First</option>
                                <option value="oldest" <?= $sortOrder === 'oldest' ? 'selected' : '' ?>>Oldest First</option>
                                <option value="name" <?= $sortOrder === 'name' ? 'selected' : '' ?>>By Name</option>
                                <option value="alignment" <?= $sortOrder === 'alignment' ? 'selected' : '' ?>>By Alignment</option>
                            </select>
                            <noscript><button type="submit" class="btn btn-sm btn-primary ms-1">Sort</button></noscript>
                        </form>
                        <a href="<?= $reviewBase ?>/create.php" class="btn btn-primary btn-sm">New Review</a>
                    </div>
                </div>
            </div>

            <?php if (count($reviews) > 0) : ?>
            <div class="card bg-body-tertiary-subtle mt-3">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 table-striped align-middle">
                            <thead class="table-dark-subtle">
                                <tr>
                                    <th scope="col">Resource</th>
                                    <th scope="col">Type</th>
                                    <th scope="col">Partner</th>
                                    <th scope="col">Alignment</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Author</th>
                                    <th scope="col">Created</th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($reviews as $review) : ?>
                                <tr>
                                    <td>
                                        <a href="<?= $reviewBase ?>/view.php?id=<?= urlencode($review['review_id']) ?>" class="text-decoration-none">
                                            <strong><?= htmlspecialchars($review['resource_name']) ?></strong>
                                        </a>
                                        <?php if ($review['course_name'] && $review['course_name'] !== $review['resource_name']) : ?>
                                            <br><small class="text-body-secondary">Course: <?= htmlspecialchars($review['course_name']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><small><?= htmlspecialchars($review['resource_type']) ?></small></td>
                                    <td><small><?= htmlspecialchars($review['resource_owner'] ?: "\xE2\x80\x94") ?></small></td>
                                    <td>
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
                                            <span class="badge <?= $alignClass ?>"><?= $pct ?>%</span>
                                        <?php else : ?>
                                            <span class="text-body-secondary">&mdash;</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($review['status'] === 'Completed') : ?>
                                            <span class="badge bg-success-subtle text-success-emphasis">Completed</span>
                                        <?php else : ?>
                                            <span class="badge bg-secondary-subtle text-body-emphasis">Draft</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><small><?= htmlspecialchars($review['created_by']) ?></small></td>
                                    <td><small><?= htmlspecialchars(date('M j, Y', strtotime($review['created_at']))) ?></small></td>
                                    <td>
                                        <div class="btn-group" role="group">
                                            <a href="<?= $reviewBase ?>/view.php?id=<?= urlencode($review['review_id']) ?>" class="btn btn-primary btn-sm">View</a>
                                            <?php if (reviewCanEdit($review['created_by'])) : ?>
                                            <a href="<?= $reviewBase ?>/edit.php?id=<?= urlencode($review['review_id']) ?>" class="btn btn-outline-primary btn-sm">Edit</a>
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
            <?php else : ?>
            <div class="card bg-body-tertiary-subtle mt-3">
                <div class="card-body text-center py-5">
                    <p class="h5 text-body-secondary mb-3">No reviews found</p>
                    <p class="text-body-secondary mb-3">Try adjusting your filters or <a href="<?= $reviewBase ?>/create.php">create a new review</a>.</p>
                    <a href="<?= $reviewBase ?>/" class="btn btn-secondary">Clear Filters</a>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var sidebar = document.getElementById('filterSidebar');
    var mainContent = document.getElementById('mainContent');
    var toggleButton = document.querySelector('[data-bs-target="#filterSidebar"]');
    var SIDEBAR_KEY = 'resourceReviews_sidebarVisible';
    function saveSidebarState(v) { localStorage.setItem(SIDEBAR_KEY, v ? 'true' : 'false'); }
    function updateLayout(v) {
        if (window.innerWidth >= 768) {
            mainContent.classList.toggle('col-12', !v);
            mainContent.classList.toggle('col', v);
        }
    }
    var saved = localStorage.getItem(SIDEBAR_KEY);
    if (saved === 'false') { sidebar.classList.remove('show'); updateLayout(false); toggleButton.setAttribute('aria-expanded', 'false'); }
    else { updateLayout(true); }
    sidebar.addEventListener('shown.bs.collapse', function() { updateLayout(true); toggleButton.setAttribute('aria-expanded', 'true'); saveSidebarState(true); });
    sidebar.addEventListener('hidden.bs.collapse', function() { updateLayout(false); toggleButton.setAttribute('aria-expanded', 'false'); saveSidebarState(false); });
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
