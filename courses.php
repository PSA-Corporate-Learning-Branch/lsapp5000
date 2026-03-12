<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

// Require authentication to view courses
requireAuth();

// Get filter parameters
$search = $_GET['search'] ?? '';
$topics = $_GET['topics'] ?? [];
$audiences = $_GET['audiences'] ?? [];
$delivery = $_GET['delivery'] ?? [];
$status = $_GET['status'] ?? ['Active'];
$hubInclude = $_GET['hub_include'] ?? '';
$partners = $_GET['partners'] ?? [];
$sortColumn = $_GET['sort'] ?? 'CourseName';
$sortDir = $_GET['dir'] ?? 'asc';

// Ensure arrays for multi-select filters
if (!is_array($topics)) {
    $topics = [];
}
if (!is_array($audiences)) {
    $audiences = [];
}
if (!is_array($delivery)) {
    $delivery = [];
}
if (!is_array($status)) {
    $status = [];
}
if (!is_array($partners)) {
    $partners = [];
}

// Whitelist sortable columns
$sortableColumns = [
    'CourseName' => 'CourseName',
    'Method' => 'Method',
    'Topics' => 'Topics',
    'Audience' => 'Audience',
    'Status' => 'Status',
    'PartnerName' => 'PartnerName',
    'HUBInclude' => 'HUBInclude',
    'Requested' => 'Requested',
    'rank' => 'rank',
];

if (!isset($sortableColumns[$sortColumn])) {
    $sortColumn = 'CourseName';
}
if (!in_array($sortDir, ['asc', 'desc'])) {
    $sortDir = 'asc';
}

// Get filter options from database
$topicOptions = [];
$stmt = $db->query("SELECT name FROM topics ORDER BY display_order");
while ($row = $stmt->fetch()) {
    $topicOptions[] = $row['name'];
}

$audienceOptions = [];
$stmt = $db->query("SELECT name FROM audiences ORDER BY display_order");
while ($row = $stmt->fetch()) {
    $audienceOptions[] = $row['name'];
}

$deliveryOptions = [];
$stmt = $db->query("SELECT DISTINCT Method FROM courses WHERE Status = 'Active' AND Method IS NOT NULL ORDER BY Method");
while ($row = $stmt->fetch()) {
    if (!empty(trim($row['Method']))) {
        $deliveryOptions[] = trim($row['Method']);
    }
}

$partnerOptions = [];
$stmt = $db->query("SELECT p.id, p.name FROM partners p INNER JOIN courses c ON c.LearningHubPartner = p.id GROUP BY p.id ORDER BY p.name");
while ($row = $stmt->fetch()) {
    $partnerOptions[] = $row;
}

// Build base query parts
$searchQuery = "";
$baseParams = [];

if ($search) {
    // Use FTS5 with BM25 ranking for search, with fallback for exact matches
    $searchQuery = "SELECT c.CourseID, c.CourseName, c.Method, c.Topics, c.Audience,
                           c.Platform, c.LearningHubPartner, c.Status, c.Featured,
                           c.CourseDescription, c.RegistrationLink, c.eLearning, c.PathLive, c.ELMCourseID, c.Requested,
                           c.HUBInclude, p.name as PartnerName, bm25(courses_fts) as rank
                    FROM courses_fts fts
                    JOIN courses c ON c.CourseID = fts.CourseID
                    LEFT JOIN partners p ON c.LearningHubPartner = p.id
                    WHERE courses_fts MATCH :search
                    UNION
                    SELECT c.CourseID, c.CourseName, c.Method, c.Topics, c.Audience,
                           c.Platform, c.LearningHubPartner, c.Status, c.Featured,
                           c.CourseDescription, c.RegistrationLink, c.eLearning, c.PathLive, c.ELMCourseID, c.Requested,
                           c.HUBInclude, p.name as PartnerName, -100 as rank
                    FROM courses c
                    LEFT JOIN partners p ON c.LearningHubPartner = p.id
                    WHERE (c.CourseShort LIKE :search_exact OR c.CourseName LIKE :search_start)
                    AND c.CourseID NOT IN (
                        SELECT c2.CourseID FROM courses_fts fts2
                        JOIN courses c2 ON c2.CourseID = fts2.CourseID
                        WHERE courses_fts MATCH :search
                    )";
    $baseParams = [
        ':search' => $search,
        ':search_exact' => $search . '%',
        ':search_start' => $search . '%'
    ];
} else {
    // Regular query when no search term
    $searchQuery = "SELECT c.CourseID, c.CourseName, c.Method, c.Topics, c.Audience,
                           c.Platform, c.LearningHubPartner, c.Status, c.Featured,
                           c.CourseDescription, c.RegistrationLink, c.eLearning, c.PathLive, c.ELMCourseID, c.Requested,
                           c.HUBInclude, p.name as PartnerName, 0 as rank
                    FROM courses c
                    LEFT JOIN partners p ON c.LearningHubPartner = p.id
                    WHERE 1=1";
}

// Wrap search query in subquery and apply filters
$query = "SELECT * FROM (" . $searchQuery . ") AS results WHERE 1=1";
$params = $baseParams;

// Add status filter
if (!empty($status)) {
    $statusPlaceholders = [];
    foreach ($status as $index => $statusValue) {
        $statusPlaceholders[] = ":status$index";
        $params[":status$index"] = $statusValue;
    }
    $query .= " AND Status IN (" . implode(',', $statusPlaceholders) . ")";
} else {
    $query .= " AND Status = 'Active'";
}

// Add topic filters
if (!empty($topics)) {
    $topicConditions = [];
    foreach ($topics as $index => $topic) {
        $topicConditions[] = "Topics = :topic$index";
        $params[":topic$index"] = $topic;
    }
    $query .= " AND (" . implode(' OR ', $topicConditions) . ")";
}

// Add audience filters
if (!empty($audiences)) {
    $audienceConditions = [];
    foreach ($audiences as $index => $audience) {
        $audienceConditions[] = "Audience = :audience$index";
        $params[":audience$index"] = $audience;
    }
    $query .= " AND (" . implode(' OR ', $audienceConditions) . ")";
}

// Add delivery method filters
if (!empty($delivery)) {
    $deliveryConditions = [];
    foreach ($delivery as $index => $method) {
        $deliveryConditions[] = "Method = :delivery$index";
        $params[":delivery$index"] = $method;
    }
    $query .= " AND (" . implode(' OR ', $deliveryConditions) . ")";
}

// Add partner filters
if (!empty($partners)) {
    $partnerConditions = [];
    foreach ($partners as $index => $partnerId) {
        $partnerConditions[] = "LearningHubPartner = :partner$index";
        $params[":partner$index"] = $partnerId;
    }
    $query .= " AND (" . implode(' OR ', $partnerConditions) . ")";
}

// Add HubInclude filter
if ($hubInclude === 'yes') {
    $query .= " AND HUBInclude = 'Yes'";
}

// Add sort order
$sqlSortCol = $sortableColumns[$sortColumn];
$sqlSortDir = strtoupper($sortDir);
$query .= " ORDER BY $sqlSortCol $sqlSortDir";

// Secondary sort for stability
if ($sqlSortCol !== 'CourseName') {
    $query .= ", CourseName ASC";
}

$stmt = $db->prepare($query);
$stmt->execute($params);
$courses = $stmt->fetchAll();

/**
 * Build a sort URL for a column header.
 * Preserves all current query params, toggles direction if already sorting by this column.
 */
function sortUrl(string $column, string $currentSort, string $currentDir): string
{
    $params = $_GET;
    $params['sort'] = $column;
    if ($currentSort === $column && $currentDir === 'asc') {
        $params['dir'] = 'desc';
    } else {
        $params['dir'] = 'asc';
    }
    return '?' . http_build_query($params);
}

/**
 * Return a sort indicator arrow for the column header.
 */
function sortIndicator(string $column, string $currentSort, string $currentDir): string
{
    if ($currentSort !== $column) {
        return '';
    }
    return $currentDir === 'asc' ? ' <i class="bi bi-caret-up-fill"></i>' : ' <i class="bi bi-caret-down-fill"></i>';
}

$page_title = 'Courses';
include 'includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar Filters -->
            <div class="col-md-2 bg-body-tertiary border-end p-3" style="min-height: 100vh;">
                <h2 class="h5 mb-3">Filters</h2>

                <form method="get" action="">
                    <!-- Search -->
                    <div class="mb-2">
                        <label for="search" class="form-label h6 fw-semibold mb-1">Search</label>
                        <input type="text" class="form-control" id="search"
                               name="search" value="<?= htmlspecialchars($search) ?>"
                               placeholder="Search courses...">
                    </div>
                    <div class="d-flex gap-1 mb-3">
                        <button type="submit" class="btn btn-primary btn-sm flex-grow-1">Apply</button>
                        <a href="courses.php" class="btn btn-outline-secondary btn-sm">Clear</a>
                    </div>

                    <!-- Status -->
                    <details class="mb-3" open>
                        <summary class="h6 fw-semibold mb-2">Status</summary>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="status[]" value="Active"
                                   id="status_active" <?= in_array('Active', $status) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="status_active">Active</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="status[]" value="Inactive"
                                   id="status_inactive" <?= in_array('Inactive', $status) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="status_inactive">Inactive</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="status[]" value="Requested"
                                   id="status_requested" <?= in_array('Requested', $status) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="status_requested">Requested</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="hub_include" value="yes"
                                   id="hub_include" <?= $hubInclude === 'yes' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="hub_include">LearningHUB</label>
                        </div>
                    </details>

                    <!-- Topics -->
                    <details class="mb-3" <?= !empty($topics) ? 'open' : '' ?>>
                        <summary class="h6 fw-semibold mb-2">Topics</summary>
                        <?php foreach ($topicOptions as $topic) : ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="topics[]"
                                   value="<?= htmlspecialchars($topic) ?>"
                                   id="topic_<?= md5($topic) ?>"
                                   <?= in_array($topic, $topics) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="topic_<?= md5($topic) ?>">
                                <?= htmlspecialchars($topic) ?>
                            </label>
                        </div>
                        <?php endforeach; ?>
                    </details>

                    <!-- Delivery Method -->
                    <details class="mb-3" <?= !empty($delivery) ? 'open' : '' ?>>
                        <summary class="h6 fw-semibold mb-2">Delivery Method</summary>
                        <?php foreach ($deliveryOptions as $method) : ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="delivery[]"
                                   value="<?= htmlspecialchars($method) ?>"
                                   id="delivery_<?= md5($method) ?>"
                                   <?= in_array($method, $delivery) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="delivery_<?= md5($method) ?>">
                                <?= htmlspecialchars($method) ?>
                            </label>
                        </div>
                        <?php endforeach; ?>
                    </details>

                    <!-- Audience -->
                    <details class="mb-3" <?= !empty($audiences) ? 'open' : '' ?>>
                        <summary class="h6 fw-semibold mb-2">Audience</summary>
                        <?php foreach ($audienceOptions as $audience) : ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="audiences[]"
                                   value="<?= htmlspecialchars($audience) ?>"
                                   id="audience_<?= md5($audience) ?>"
                                   <?= in_array($audience, $audiences) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="audience_<?= md5($audience) ?>">
                                <?= htmlspecialchars($audience) ?>
                            </label>
                        </div>
                        <?php endforeach; ?>
                    </details>

                    <!-- Learning Partner -->
                    <details class="mb-3" <?= !empty($partners) ? 'open' : '' ?>>
                        <summary class="h6 fw-semibold mb-2">Learning Partner</summary>
                        <?php foreach ($partnerOptions as $partner) : ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="partners[]"
                                   value="<?= htmlspecialchars($partner['id']) ?>"
                                   id="partner_<?= $partner['id'] ?>"
                                   <?= in_array((string)$partner['id'], $partners) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="partner_<?= $partner['id'] ?>">
                                <?= htmlspecialchars($partner['name']) ?>
                            </label>
                        </div>
                        <?php endforeach; ?>
                    </details>

                    <div class="d-flex gap-1">
                        <button type="submit" class="btn btn-primary btn-sm flex-grow-1">Apply</button>
                        <a href="courses.php" class="btn btn-outline-secondary btn-sm">Clear</a>
                    </div>
                </form>
            </div>

            <!-- Main Content -->
            <div class="col-md-10 p-4">
                <div class="d-flex align-items-center justify-content-between mb-3">
                    <div>
                        <h1 class="mb-0">Courses</h1>
                        <p class="text-body-secondary mb-0"><?= count($courses) ?> courses found</p>
                    </div>
                </div>

                <?php if (count($courses) > 0) : ?>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle">
                        <thead class="table-dark">
                            <tr>
                                <th>
                                    <a href="<?= sortUrl('CourseName', $sortColumn, $sortDir) ?>" class="text-white text-decoration-none">
                                        Course<?= sortIndicator('CourseName', $sortColumn, $sortDir) ?>
                                    </a>
                                </th>
                                <th>
                                    <a href="<?= sortUrl('Method', $sortColumn, $sortDir) ?>" class="text-white text-decoration-none">
                                        Method<?= sortIndicator('Method', $sortColumn, $sortDir) ?>
                                    </a>
                                </th>
                                <th>
                                    <a href="<?= sortUrl('Topics', $sortColumn, $sortDir) ?>" class="text-white text-decoration-none">
                                        Topic<?= sortIndicator('Topics', $sortColumn, $sortDir) ?>
                                    </a>
                                </th>
                                <th>
                                    <a href="<?= sortUrl('Audience', $sortColumn, $sortDir) ?>" class="text-white text-decoration-none">
                                        Audience<?= sortIndicator('Audience', $sortColumn, $sortDir) ?>
                                    </a>
                                </th>
                                <th>
                                    <a href="<?= sortUrl('PartnerName', $sortColumn, $sortDir) ?>" class="text-white text-decoration-none">
                                        Partner<?= sortIndicator('PartnerName', $sortColumn, $sortDir) ?>
                                    </a>
                                </th>
                                <th>
                                    <a href="<?= sortUrl('Status', $sortColumn, $sortDir) ?>" class="text-white text-decoration-none">
                                        Status<?= sortIndicator('Status', $sortColumn, $sortDir) ?>
                                    </a>
                                </th>
                                <th>
                                    <a href="<?= sortUrl('HUBInclude', $sortColumn, $sortDir) ?>" class="text-white text-decoration-none">
                                        HUB<?= sortIndicator('HUBInclude', $sortColumn, $sortDir) ?>
                                    </a>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($courses as $course) : ?>
                            <tr>
                                <td>
                                    <a href="course_view.php?id=<?= urlencode($course['CourseID']) ?>">
                                        <?= htmlspecialchars($course['CourseName']) ?>
                                    </a>
                                </td>
                                <td><?= htmlspecialchars($course['Method'] ?? '') ?></td>
                                <td><?= htmlspecialchars($course['Topics'] ?? '') ?></td>
                                <td><?= htmlspecialchars($course['Audience'] ?? '') ?></td>
                                <td><?= htmlspecialchars($course['PartnerName'] ?? '') ?></td>
                                <td>
                                    <?php if ($course['Status'] === 'Active') : ?>
                                        <span class="badge text-bg-success">Active</span>
                                    <?php elseif ($course['Status'] === 'Inactive') : ?>
                                        <span class="badge text-bg-secondary">Inactive</span>
                                    <?php else : ?>
                                        <span class="badge text-bg-info"><?= htmlspecialchars($course['Status'] ?? '') ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($course['HUBInclude'] === 'Yes') : ?>
                                        <span class="badge text-bg-primary">Yes</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else : ?>
                    <div class="text-center py-5">
                        <p class="h5 text-body-emphasis">No courses found</p>
                        <p class="text-body-secondary">Try adjusting your filters or search terms.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>
