<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/course_columns.php';

// Require authentication to view courses
requireAuth();

// Resolve which optional columns to show (locked Course column excluded):
// explicit cols[] submission > saved cookie > defaults. A fresh submission
// is persisted so the choice sticks across visits; must run before output.
$columnRegistry = courseColumnRegistry();
$columnState = resolveCourseColumns($_GET, $_COOKIE['courses_cols'] ?? null);
$selectedColumns = $columnState['columns'];
if ($columnState['customized']) {
    setcookie('courses_cols', encodeCourseColumnsCookie($selectedColumns), [
        'expires'  => time() + 60 * 60 * 24 * 365,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

// Get filter parameters
$search = $_GET['search'] ?? '';
$topics = $_GET['topics'] ?? [];
$audiences = $_GET['audiences'] ?? [];
$delivery = $_GET['delivery'] ?? [];
$status = $_GET['status'] ?? [];
$hubInclude = $_GET['hub_include'] ?? '';
$openAccess = $_GET['open_access'] ?? '';
$persistent = $_GET['persistent'] ?? '';
$github = $_GET['github'] ?? '';
$partners = $_GET['partners'] ?? [];
$platforms = $_GET['platforms'] ?? [];
$models = $_GET['models'] ?? [];
// Default to most recently added so new courses surface first; users can
// click the "Course" header to sort alphabetically.
$sortColumn = $_GET['sort'] ?? 'Requested';
$sortDir = $_GET['dir'] ?? 'desc';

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
if (!is_array($platforms)) {
    $platforms = [];
}
if (!is_array($models)) {
    $models = [];
}

// Whitelist sortable columns. URL keys stay PascalCase to preserve any
// existing bookmarks (e.g. ?sort=CourseName); values are the snake_case
// aliases the inner SELECT actually exposes.
$sortableColumns = [
    'CourseName' => 'course_name',
    'Method' => 'method',
    'Topics' => 'topic',
    'Audience' => 'audience',
    'Status' => 'status',
    'PartnerName' => 'partner_name',
    'HUBInclude' => 'hub_published',
    'Requested' => 'requested',
    'rank' => 'rank',
    'Platform' => 'platform',
    'CompletionModel' => 'completion_model',
    'ItemCode' => 'item_code',
    'CourseShort' => 'course_short',
    'ElmCourseId' => 'elm_course_id',
    'EffectiveDate' => 'effective_date',
    'ModifiedAt' => 'modified_at',
];

if (!isset($sortableColumns[$sortColumn])) {
    $sortColumn = 'Requested';
}
if (!in_array($sortDir, ['asc', 'desc'])) {
    $sortDir = $sortColumn === 'Requested' ? 'desc' : 'asc';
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
$stmt = $db->query("SELECT DISTINCT dm.name FROM delivery_methods dm JOIN courses c ON c.delivery_method_id = dm.id WHERE c.status = 'Active' ORDER BY dm.display_order, dm.name");
while ($row = $stmt->fetch()) {
    $deliveryOptions[] = $row['name'];
}

// Completion models — the active set, plus a slug→name lookup for chips.
$modelOptions = [];
$stmt = $db->query("SELECT slug, name FROM completion_models WHERE is_active = 1 ORDER BY display_order, name");
while ($row = $stmt->fetch()) {
    $modelOptions[] = $row;
}
// Slug→name over ALL models (not just active) so filter chips and the
// optional Completion Model column render names for legacy slugs too.
$modelNameLookup = [];
$stmt = $db->query("SELECT slug, name FROM completion_models");
while ($row = $stmt->fetch()) {
    $modelNameLookup[$row['slug']] = $row['name'];
}

$partnerOptions = [];
$stmt = $db->query("SELECT p.id, p.name FROM partners p INNER JOIN courses c ON c.learninghub_partner_id = p.id GROUP BY p.id ORDER BY p.name");
while ($row = $stmt->fetch()) {
    $partnerOptions[] = $row;
}

$platformOptions = [];
$stmt = $db->query("SELECT DISTINCT platform FROM courses WHERE platform IS NOT NULL AND platform != '' ORDER BY platform");
while ($row = $stmt->fetch()) {
    $platformOptions[] = $row['platform'];
}

// Build base query parts
$searchQuery = "";
$baseParams = [];

if ($search) {
    // Sanitize search for FTS5: strip operators, wrap in quotes for phrase match
    $ftsSearch = preg_replace('/[+\-*(){}[\]^~<>:;!@#$%&|\\\\\/]/', ' ', $search);
    $ftsSearch = trim(preg_replace('/\s+/', ' ', $ftsSearch));
    $ftsSearch = '"' . str_replace('"', '""', $ftsSearch) . '"';

    // Try FTS5 first; fall back to LIKE-only if FTS fails
    $useFts = true;
    try {
        $testStmt = $db->prepare("SELECT 1 FROM courses_fts WHERE courses_fts MATCH ? LIMIT 0");
        $testStmt->execute([$ftsSearch]);
    } catch (PDOException $e) {
        $useFts = false;
    }

    // courses_fts shadow table keeps PascalCase columns (CourseID, CourseName)
    // by design — see #109 — so its references stay as-is, joined onto
    // courses.course_id.
    if ($useFts) {
        $searchQuery = "SELECT c.course_id, c.course_name, dm.name AS method, t.name AS topic, a.name AS audience,
                               c.platform, c.learninghub_partner_id, c.status,
                               c.course_description, c.registration_link, c.path_live, c.elm_course_id, c.requested,
                               c.hub_published, c.open_access_optin, c.hub_persistent, c.repository_url, c.completion_model,
                               c.item_code, c.course_short, c.effective_date, c.modified_at, c.min_enroll, c.max_enroll, p.name as partner_name, bm25(courses_fts) as rank
                        FROM courses_fts fts
                        JOIN courses c ON c.course_id = fts.course_id
                        LEFT JOIN partners p ON c.learninghub_partner_id = p.id
                        LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
                        LEFT JOIN audiences a ON a.id = c.audience_id
                        LEFT JOIN topics t ON t.id = c.topic_id
                        WHERE courses_fts MATCH :search
                        UNION
                        SELECT c.course_id, c.course_name, dm.name AS method, t.name AS topic, a.name AS audience,
                               c.platform, c.learninghub_partner_id, c.status,
                               c.course_description, c.registration_link, c.path_live, c.elm_course_id, c.requested,
                               c.hub_published, c.open_access_optin, c.hub_persistent, c.repository_url, c.completion_model,
                               c.item_code, c.course_short, c.effective_date, c.modified_at, c.min_enroll, c.max_enroll, p.name as partner_name, -100 as rank
                        FROM courses c
                        LEFT JOIN partners p ON c.learninghub_partner_id = p.id
                        LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
                        LEFT JOIN audiences a ON a.id = c.audience_id
                        LEFT JOIN topics t ON t.id = c.topic_id
                        WHERE (c.course_short LIKE :search_exact OR c.course_name LIKE :search_start OR c.item_code LIKE :search_exact)
                        AND c.course_id NOT IN (
                            SELECT c2.course_id FROM courses_fts fts2
                            JOIN courses c2 ON c2.course_id = fts2.course_id
                            WHERE courses_fts MATCH :search
                        )";
        $baseParams = [
            ':search' => $ftsSearch,
            ':search_exact' => '%' . $search . '%',
            ':search_start' => $search . '%'
        ];
    } else {
        // FTS unavailable or query invalid — fall back to LIKE
        $searchQuery = "SELECT c.course_id, c.course_name, dm.name AS method, t.name AS topic, a.name AS audience,
                               c.platform, c.learninghub_partner_id, c.status,
                               c.course_description, c.registration_link, c.path_live, c.elm_course_id, c.requested,
                               c.hub_published, c.open_access_optin, c.hub_persistent, c.repository_url, c.completion_model,
                               c.item_code, c.course_short, c.effective_date, c.modified_at, c.min_enroll, c.max_enroll, p.name as partner_name, 0 as rank
                        FROM courses c
                        LEFT JOIN partners p ON c.learninghub_partner_id = p.id
                        LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
                        LEFT JOIN audiences a ON a.id = c.audience_id
                        LEFT JOIN topics t ON t.id = c.topic_id
                        WHERE (c.course_short LIKE :search_exact OR c.course_name LIKE :search_start
                               OR c.course_description LIKE :search_exact OR c.item_code LIKE :search_exact)";
        $baseParams = [
            ':search_exact' => '%' . $search . '%',
            ':search_start' => $search . '%'
        ];
    }
} else {
    // Regular query when no search term
    $searchQuery = "SELECT c.course_id, c.course_name, dm.name AS method, t.name AS topic, a.name AS audience,
                           c.platform, c.learninghub_partner_id, c.status,
                           c.course_description, c.registration_link, c.path_live, c.elm_course_id, c.requested,
                           c.hub_published, c.open_access_optin, c.hub_persistent, c.repository_url, c.completion_model,
                               c.item_code, c.course_short, c.effective_date, c.modified_at, c.min_enroll, c.max_enroll, p.name as partner_name, 0 as rank
                    FROM courses c
                    LEFT JOIN partners p ON c.learninghub_partner_id = p.id
                    LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
                    LEFT JOIN audiences a ON a.id = c.audience_id
                    LEFT JOIN topics t ON t.id = c.topic_id
                    WHERE 1=1";
}

// Wrap search query in subquery and apply filters
$query = "SELECT * FROM (" . $searchQuery . ") AS results WHERE 1=1";
$params = $baseParams;

// Add status filter (empty = show all, mirrors classes.php)
if (!empty($status)) {
    $statusPlaceholders = [];
    foreach ($status as $index => $statusValue) {
        $statusPlaceholders[] = ":status$index";
        $params[":status$index"] = $statusValue;
    }
    $query .= " AND status IN (" . implode(',', $statusPlaceholders) . ")";
}

// Add topic filters
if (!empty($topics)) {
    $topicConditions = [];
    foreach ($topics as $index => $topic) {
        $topicConditions[] = "topic = :topic$index";
        $params[":topic$index"] = $topic;
    }
    $query .= " AND (" . implode(' OR ', $topicConditions) . ")";
}

// Add audience filters
if (!empty($audiences)) {
    $audienceConditions = [];
    foreach ($audiences as $index => $audience) {
        $audienceConditions[] = "audience = :audience$index";
        $params[":audience$index"] = $audience;
    }
    $query .= " AND (" . implode(' OR ', $audienceConditions) . ")";
}

// Add delivery method filters
if (!empty($delivery)) {
    $deliveryConditions = [];
    foreach ($delivery as $index => $method) {
        $deliveryConditions[] = "method = :delivery$index";
        $params[":delivery$index"] = $method;
    }
    $query .= " AND (" . implode(' OR ', $deliveryConditions) . ")";
}

// Add completion model filters
if (!empty($models)) {
    $modelConditions = [];
    foreach ($models as $index => $modelSlug) {
        $modelConditions[] = "completion_model = :model$index";
        $params[":model$index"] = $modelSlug;
    }
    $query .= " AND (" . implode(' OR ', $modelConditions) . ")";
}

// Add partner filters
if (!empty($partners)) {
    $partnerConditions = [];
    foreach ($partners as $index => $partnerId) {
        $partnerConditions[] = "learninghub_partner_id = :partner$index";
        $params[":partner$index"] = $partnerId;
    }
    $query .= " AND (" . implode(' OR ', $partnerConditions) . ")";
}

// Add platform filters
if (!empty($platforms)) {
    $platformConditions = [];
    foreach ($platforms as $index => $plat) {
        $platformConditions[] = "platform = :platform$index";
        $params[":platform$index"] = $plat;
    }
    $query .= " AND (" . implode(' OR ', $platformConditions) . ")";
}

// Add HubInclude filter
if ($hubInclude === 'yes') {
    $query .= " AND hub_published = 1";
}

// Add Open Access filter
if ($openAccess === 'yes') {
    $query .= " AND open_access_optin = 1";
}

// Add Persistent filter
if ($persistent === 'yes') {
    $query .= " AND hub_persistent = 1";
}

// Add GitHub filter (has a repository URL)
if ($github === 'yes') {
    $query .= " AND repository_url IS NOT NULL AND repository_url != ''";
}

// Add sort order
$sqlSortCol = $sortableColumns[$sortColumn];
$sqlSortDir = strtoupper($sortDir);
$query .= " ORDER BY $sqlSortCol $sqlSortDir";

// Secondary sort for stability
if ($sqlSortCol !== 'course_name') {
    $query .= ", course_name ASC";
}

$stmt = $db->prepare($query); // nosemgrep: php.lang.security.injection.tainted-callable.tainted-callable
$stmt->execute($params);
$courses = $stmt->fetchAll();

// ---------------- Export handlers ----------------
$exportFormat = $_GET['export'] ?? '';
if ($exportFormat === 'csv' || $exportFormat === 'xlsx') {
    // Export mirrors the on-screen column selection (Course ID/Name always lead).
    $headers = ['Course ID', 'Course Name'];
    foreach ($selectedColumns as $colKey) {
        $headers[] = $columnRegistry[$colKey]['label'];
    }
    $cellContext = ['modelNames' => $modelNameLookup];
    $rowBuilder = function ($c) use ($selectedColumns, $cellContext) {
        $row = [$c['course_id'] ?? '', $c['course_name'] ?? ''];
        foreach ($selectedColumns as $colKey) {
            $row[] = courseColumnExportValue($colKey, $c, $cellContext);
        }
        return $row;
    };
    $filename = 'courses-' . date('Y-m-d');

    if ($exportFormat === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '.csv"');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, $headers, ',', '"', '');
        foreach ($courses as $c) {
            fputcsv($out, csvSafeRow($rowBuilder($c)), ',', '"', '');
        }
        fclose($out);
        exit;
    }

    // XLSX
    require_once __DIR__ . '/includes/XlsxWriter.php';
    $xlsx = new XlsxWriter();
    $sheet = $xlsx->addSheet('Courses');
    $sheet->enableAutoFilter();
    // Force digit-heavy identifier columns to text so Excel doesn't render
    // 14-digit IDs as scientific notation. Course ID is column 0; item code
    // and ELM course ID land wherever the user's selection puts them.
    $textColumns = [0];
    foreach ($selectedColumns as $i => $colKey) {
        if (in_array($colKey, ['item_code', 'elm_id'], true)) {
            $textColumns[] = $i + 2;
        }
    }
    $sheet->setTextColumns($textColumns);
    $sheet->setHeaders($headers);
    foreach ($courses as $c) {
        $sheet->addRow($rowBuilder($c));
    }
    $xlsx->downloadAs($filename . '.xlsx');
    exit;
}

/**
 * Build a sort URL for a column header.
 * Preserves all current query params, toggles direction if already sorting by this column.
 */
function sortUrl(string $column, string $currentSort, string $currentDir): string
{
    $params = $_GET;
    $params['sort'] = $column;
    // Date-like columns feel right defaulting to newest-first when first
    // clicked; everything else defaults to ascending. Subsequent clicks
    // on the active column toggle direction.
    $defaultDir = in_array($column, ['Requested', 'EffectiveDate', 'ModifiedAt'], true) ? 'desc' : 'asc';
    $oppositeDir = $defaultDir === 'asc' ? 'desc' : 'asc';
    if ($currentSort === $column && $currentDir === $defaultDir) {
        $params['dir'] = $oppositeDir;
    } else {
        $params['dir'] = $defaultDir;
    }
    return '?' . http_build_query($params);
}

/**
 * Build a URL that moves one visible column left or right (swap with its
 * neighbour). Carries cols_set so the new order also persists to the cookie.
 *
 * @param list<string> $selectedColumns Current columns in display order
 */
function moveColumnUrl(string $key, string $direction, array $selectedColumns): string
{
    $params = $_GET;
    unset($params['export']);
    $params['cols'] = moveCourseColumnKey($selectedColumns, $key, $direction);
    $params['cols_set'] = '1';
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
    return $currentDir === 'asc' ? ' ▲' : ' ▼';
}

/**
 * Build a URL that removes a single filter value from the current query string.
 * For array filters (status[], topics[], etc.), removes just that one value.
 * For scalar filters (search, hub_include), removes the parameter entirely.
 */
function removeFilterUrl(string $paramName, ?string $value = null): string
{
    $params = $_GET;
    if ($value !== null && isset($params[$paramName]) && is_array($params[$paramName])) {
        $params[$paramName] = array_values(array_diff($params[$paramName], [$value]));
        if (empty($params[$paramName])) {
            unset($params[$paramName]);
        }
    } else {
        unset($params[$paramName]);
    }
    return '?' . http_build_query($params);
}

/**
 * Check whether any non-default filters are active.
 */
$hasActiveFilters = !empty($search)
    || !empty($status)
    || !empty($topics)
    || !empty($audiences)
    || !empty($delivery)
    || !empty($models)
    || !empty($partners)
    || !empty($platforms)
    || $hubInclude === 'yes'
    || $openAccess === 'yes'
    || $persistent === 'yes'
    || $github === 'yes';

// Build partner ID→name lookup for active filter display
$partnerNameLookup = [];
foreach ($partnerOptions as $po) {
    $partnerNameLookup[$po['id']] = $po['name'];
}

// Sidebar visibility rides in the URL (?sidebar=collapsed|expanded) so the
// state survives sorting/filtering navigation (every nav link rebuilds from
// $_GET) and links can be shared with the sidebar pre-collapsed. Absence =
// device default: expanded on desktop, collapsed on mobile (inline script at
// the bottom of the page).
$sidebarCollapsed = ($_GET['sidebar'] ?? '') === 'collapsed';
$sidebarToggleQs = $_GET;
$sidebarToggleQs['sidebar'] = $sidebarCollapsed ? 'expanded' : 'collapsed';
$sidebarToggleUrl = '?' . http_build_query($sidebarToggleQs);

$page_title = 'Courses';
include 'includes/header.php';
?>
    <div class="container-fluid">
        <div class="row gx-0">
            <!-- Sidebar Filters: collapsible at any size; default expanded on desktop, collapsed on mobile -->
            <aside class="app-sidebar col-md-3 bg-body-tertiary border-end<?= $sidebarCollapsed ? ' app-sidebar-collapsed' : '' ?>" id="filtersSidebar">
                <div class="app-sidebar-inner p-4">
                <h2 class="h5 mb-4">Filters</h2>

                <form method="get" action="">
                    <!-- Search -->
                    <div class="mb-4">
                        <label for="search" class="form-label">Search</label>
                        <input type="text" class="form-control" id="search"
                               name="search" value="<?= htmlspecialchars($search) ?>"
                               placeholder="Search courses...">
                    </div>

                    <!-- Status -->
                    <details class="mb-4" open>
                        <summary class="form-label fw-semibold mb-2">Status</summary>
                        <div class="form-text small mb-2">Leave all unchecked to show every status.</div>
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
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="open_access" value="yes"
                                   id="open_access" <?= $openAccess === 'yes' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="open_access">Open Access</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="persistent" value="yes"
                                   id="persistent" <?= $persistent === 'yes' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="persistent">Persistent</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="github" value="yes"
                                   id="github" <?= $github === 'yes' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="github">GitHub</label>
                        </div>
                    </details>

                    <!-- Topics -->
                    <details class="mb-4" <?= !empty($topics) ? 'open' : '' ?>>
                        <summary class="form-label fw-semibold mb-2">Topics</summary>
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
                    <details class="mb-4" <?= !empty($delivery) ? 'open' : '' ?>>
                        <summary class="form-label fw-semibold mb-2">Delivery Method</summary>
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

                    <!-- Completion Model -->
                    <!-- The help icon is a sibling of <details>, not a child of
                         <summary>: <summary> is itself an interactive control, so a
                         focusable descendant trips axe's nested-interactive rule and
                         leaves the inner button unreachable for some AT. (#389) -->
                    <div class="mb-4 d-flex align-items-start gap-1">
                    <details class="flex-grow-1" <?= !empty($models) ? 'open' : '' ?>>
                        <summary class="form-label fw-semibold mb-2">Completion Model</summary>
                        <?php foreach ($modelOptions as $m) : ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="models[]"
                                   value="<?= htmlspecialchars($m['slug']) ?>"
                                   id="model_<?= md5($m['slug']) ?>"
                                   <?= in_array($m['slug'], $models) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="model_<?= md5($m['slug']) ?>">
                                <?= htmlspecialchars($m['name']) ?>
                            </label>
                        </div>
                        <?php endforeach; ?>
                    </details>
                    <?= docInfoIcon('docs/guides/completion-models.md', 'About completion models') ?>
                    </div>

                    <!-- Audience -->
                    <details class="mb-4" <?= !empty($audiences) ? 'open' : '' ?>>
                        <summary class="form-label fw-semibold mb-2">Audience</summary>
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
                    <details class="mb-4" <?= !empty($partners) ? 'open' : '' ?>>
                        <summary class="form-label fw-semibold mb-2">Learning Partner</summary>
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

                    <!-- Registration Platform -->
                    <details class="mb-4" <?= !empty($platforms) ? 'open' : '' ?>>
                        <summary class="form-label fw-semibold mb-2">Registration Platform</summary>
                        <?php foreach ($platformOptions as $plat) : ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="platforms[]"
                                   value="<?= htmlspecialchars($plat) ?>"
                                   id="platform_<?= md5($plat) ?>"
                                   <?= in_array($plat, $platforms) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="platform_<?= md5($plat) ?>">
                                <?= htmlspecialchars($plat) ?>
                            </label>
                        </div>
                        <?php endforeach; ?>
                    </details>

                    <?php // Sticky so Apply/Clear stay reachable while long filter
                          // sections (Topics, Partners) are expanded above them. ?>
                    <div class="d-grid gap-2 sticky-bottom bg-body-tertiary py-3 border-top">
                        <button type="submit" class="btn btn-primary">Apply Filters</button>
                        <a href="courses.php" class="btn btn-secondary">Clear All</a>
                    </div>
                </form>
                </div>
            </aside>

            <!-- Main Content. min-width:0 lets this flex column shrink below the
                 table's nowrap min-content width so the row doesn't wrap it under
                 the sidebar; .table-responsive then scrolls the overflow. -->
            <div class="col p-3" style="min-width: 0;">
                <?php
                $exportQs = $_GET;
                unset($exportQs['export']);
                $exportBase = http_build_query($exportQs);
                $exportBase = $exportBase === '' ? '' : ($exportBase . '&');

                // Reset link re-submits the default set explicitly so the
                // saved cookie is overwritten, not merely bypassed.
                $resetQs = $_GET;
                unset($resetQs['cols'], $resetQs['cols_set'], $resetQs['export']);
                $resetQs['cols_set'] = '1';
                $resetQs['cols'] = defaultCourseColumns();
                $resetUrl = 'courses.php?' . http_build_query($resetQs);
                ?>
                <style>
                    /* Anchor the columns popover under its button where the
                       browser supports CSS anchor positioning; elsewhere it
                       falls back to the popover default (centred, top layer),
                       which stays fully usable. */
                    @supports (anchor-name: --a) {
                        #columnsPickerBtn { anchor-name: --columns-picker; }
                        #columnsPanel {
                            position-anchor: --columns-picker;
                            margin: 0;
                            inset: auto;
                            top: calc(anchor(bottom) + 0.375rem);
                            right: anchor(right);
                        }
                    }
                    /* Sticky header: vertical scrolling happens inside the bounded
                       .table-responsive wrapper (sticky can't escape an overflow
                       container to stick to the viewport), so cap its height and
                       pin the header cells within it. The cap budgets ~13rem for
                       navbar + compact header bar; the max() keeps a usable table
                       on short viewports. th needs its own opaque background
                       because table backgrounds don't travel with sticky cells;
                       the box-shadow stands in for the header's bottom border,
                       which would otherwise scroll away. */
                    #coursesTableWrap { max-height: max(20rem, calc(100vh - 13rem)); overflow-y: auto; }
                    #coursesTableWrap thead th {
                        position: sticky;
                        top: 0;
                        z-index: 2;
                        background-color: var(--bs-body-bg);
                        box-shadow: inset 0 -1px 0 var(--bs-border-color);
                    }
                </style>
                <!-- Compact header: the table scrolls in place, so every pixel
                     above it costs visible rows. Title line, then one toolbar
                     line snug against the table where active-filter chips
                     (left) and the column picker/exports (right) line up. -->
                <div class="d-flex align-items-center gap-2 mb-2">
                    <a href="<?= htmlspecialchars($sidebarToggleUrl) ?>"
                       class="btn btn-sm btn-outline-secondary app-sidebar-toggle"
                       aria-expanded="<?= $sidebarCollapsed ? 'false' : 'true' ?>"
                       aria-controls="filtersSidebar"
                       aria-label="<?= $sidebarCollapsed ? 'Show' : 'Hide' ?> filters sidebar">
                        <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                    </a>
                    <h1 class="h4 mb-0">
                        <?= htmlspecialchars((string)(int)count($courses)) ?> Course<?= count($courses) !== 1 ? 's' : '' ?> Found<?= docInfoIcon('docs/guides/courses.md', 'About courses') ?>
                    </h1>
                </div>
                <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-2">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <?php if ($hasActiveFilters) : ?>
                        <span class="text-body-secondary small">Filters:</span>
                            <?php if (!empty($search)) : ?>
                        <a href="<?= htmlspecialchars(removeFilterUrl('search')) ?>" class="btn btn-sm btn-outline-secondary">
                            Search: <?= htmlspecialchars($search) ?> &times;
                        </a>
                            <?php endif; ?>
                            <?php foreach ($status as $s) : ?>
                        <a href="<?= htmlspecialchars(removeFilterUrl('status', $s)) ?>" class="btn btn-sm btn-outline-secondary">
                            Status: <?= htmlspecialchars($s) ?> &times;
                        </a>
                            <?php endforeach; ?>
                            <?php if ($hubInclude === 'yes') : ?>
                        <a href="<?= htmlspecialchars(removeFilterUrl('hub_include')) ?>" class="btn btn-sm btn-outline-secondary">
                            LearningHUB &times;
                        </a>
                            <?php endif; ?>
                            <?php if ($openAccess === 'yes') : ?>
                        <a href="<?= htmlspecialchars(removeFilterUrl('open_access')) ?>" class="btn btn-sm btn-outline-secondary">
                            Open Access &times;
                        </a>
                            <?php endif; ?>
                            <?php if ($persistent === 'yes') : ?>
                        <a href="<?= htmlspecialchars(removeFilterUrl('persistent')) ?>" class="btn btn-sm btn-outline-secondary">
                            Persistent &times;
                        </a>
                            <?php endif; ?>
                            <?php if ($github === 'yes') : ?>
                        <a href="<?= htmlspecialchars(removeFilterUrl('github')) ?>" class="btn btn-sm btn-outline-secondary">
                            GitHub &times;
                        </a>
                            <?php endif; ?>
                            <?php foreach ($topics as $t) : ?>
                        <a href="<?= htmlspecialchars(removeFilterUrl('topics', $t)) ?>" class="btn btn-sm btn-outline-secondary">
                            Topic: <?= htmlspecialchars($t) ?> &times;
                        </a>
                            <?php endforeach; ?>
                            <?php foreach ($delivery as $d) : ?>
                        <a href="<?= htmlspecialchars(removeFilterUrl('delivery', $d)) ?>" class="btn btn-sm btn-outline-secondary">
                            Method: <?= htmlspecialchars($d) ?> &times;
                        </a>
                            <?php endforeach; ?>
                            <?php foreach ($models as $m) : ?>
                        <a href="<?= htmlspecialchars(removeFilterUrl('models', $m)) ?>" class="btn btn-sm btn-outline-secondary">
                            Model: <?= htmlspecialchars($modelNameLookup[$m] ?? $m) ?> &times;
                        </a>
                            <?php endforeach; ?>
                            <?php foreach ($audiences as $a) : ?>
                        <a href="<?= htmlspecialchars(removeFilterUrl('audiences', $a)) ?>" class="btn btn-sm btn-outline-secondary">
                            Audience: <?= htmlspecialchars($a) ?> &times;
                        </a>
                            <?php endforeach; ?>
                            <?php foreach ($partners as $pid) : ?>
                        <a href="<?= htmlspecialchars(removeFilterUrl('partners', $pid)) ?>" class="btn btn-sm btn-outline-secondary">
                            Partner: <?= htmlspecialchars($partnerNameLookup[$pid] ?? $pid) ?> &times;
                        </a>
                            <?php endforeach; ?>
                            <?php foreach ($platforms as $plat) : ?>
                        <a href="<?= htmlspecialchars(removeFilterUrl('platforms', $plat)) ?>" class="btn btn-sm btn-outline-secondary">
                            Registration Platform: <?= htmlspecialchars($plat) ?> &times;
                        </a>
                            <?php endforeach; ?>
                    <a href="courses.php" class="btn btn-sm btn-outline-danger">Clear All</a>
                        <?php endif; ?>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <?php // Native HTML popover: light-dismiss (outside click,
                              // Esc) with no JavaScript. Anchored under the button
                              // via CSS anchor positioning where supported; older
                              // browsers show it centred (the popover default). ?>
                        <button type="button" popovertarget="columnsPanel" id="columnsPickerBtn"
                                class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-layout-three-columns" aria-hidden="true"></i> Columns
                        </button>
                        <?php // padding/color overrides neutralise the popover UA
                              // defaults (0.25em padding, canvastext colour) which
                              // would double-pad and fight Bootstrap's dark mode. ?>
                        <div id="columnsPanel" popover class="bg-body text-body border rounded shadow text-start"
                             style="padding: 0; min-width: 16rem;">
                                <form method="get" action="courses.php">
                                    <?= courseColumnsHiddenInputs($_GET, ['cols', 'cols_set', 'export']) ?>
                                    <input type="hidden" name="cols_set" value="1">
                                    <?php // The checkbox list scrolls on its own so Apply/Reset stay visible. ?>
                                    <div class="p-3 pb-2" style="max-height: 20rem; overflow-y: auto;">
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" id="col_course" checked disabled>
                                            <label class="form-check-label text-body-secondary" for="col_course">Course</label>
                                        </div>
                                        <?php // Checkbox order = display order for visible columns, so
                                              // submitting preserves the arranged order and newly ticked
                                              // columns append at the end. ?>
                                        <?php foreach (courseColumnPickerOrder($selectedColumns) as $colKey) : ?>
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" name="cols[]"
                                                   value="<?= htmlspecialchars($colKey) ?>"
                                                   id="col_<?= htmlspecialchars($colKey) ?>"
                                                   <?= in_array($colKey, $selectedColumns, true) ? 'checked' : '' ?>>
                                            <label class="form-check-label" for="col_<?= htmlspecialchars($colKey) ?>">
                                                <?= htmlspecialchars($columnRegistry[$colKey]['label']) ?>
                                            </label>
                                        </div>
                                        <?php endforeach; ?>
                                    </div>
                                    <div class="d-grid gap-2 p-3 pt-2 border-top">
                                        <button type="submit" class="btn btn-sm btn-primary">Apply</button>
                                        <a href="<?= htmlspecialchars($resetUrl) ?>" class="btn btn-sm btn-outline-secondary">Reset to default</a>
                                    </div>
                                </form>
                        </div>
                        <?php if (count($courses) > 0) : ?>
                        <a href="courses.php?<?= htmlspecialchars($exportBase) ?>export=csv"
                           class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-filetype-csv" aria-hidden="true"></i> CSV
                        </a>
                        <a href="courses.php?<?= htmlspecialchars($exportBase) ?>export=xlsx"
                           class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-filetype-xlsx" aria-hidden="true"></i> Excel
                        </a>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if (count($courses) > 0) : ?>
                <div class="card bg-body-tertiary-subtle">
                    <div class="card-body p-0">
                        <div class="table-responsive" id="coursesTableWrap">
                            <table class="table table-hover table-striped mb-0 align-middle">
                                <thead class="table-dark-subtle">
                                    <tr>
                                        <?php // min-width keeps Course readable when many nowrap
                                              // columns push the table into horizontal scroll. ?>
                                        <th scope="col" style="min-width: 16rem;">
                                            <a href="<?= htmlspecialchars(sortUrl('CourseName', $sortColumn, $sortDir)) ?>" class="text-decoration-none">
                                                Course<?= htmlspecialchars(sortIndicator('CourseName', $sortColumn, $sortDir)) ?>
                                            </a>
                                        </th>
                                        <?php $lastIndex = count($selectedColumns) - 1; ?>
                                        <?php foreach ($selectedColumns as $colIndex => $colKey) : ?>
                                            <?php $colDef = $columnRegistry[$colKey]; ?>
                                        <th scope="col">
                                            <span class="d-inline-flex align-items-center gap-1 text-nowrap">
                                                <?php if ($colIndex > 0) : ?>
                                                <a href="<?= htmlspecialchars(moveColumnUrl($colKey, 'left', $selectedColumns)) ?>"
                                                   class="text-decoration-none text-body-secondary col-move"
                                                   aria-label="Move <?= htmlspecialchars($colDef['label']) ?> column left"
                                                   title="Move <?= htmlspecialchars($colDef['label']) ?> left">
                                                    <i class="bi bi-chevron-left small" aria-hidden="true"></i>
                                                </a>
                                                <?php endif; ?>
                                                <?php if ($colDef['sort'] !== null) : ?>
                                                <a href="<?= htmlspecialchars(sortUrl($colDef['sort'], $sortColumn, $sortDir)) ?>" class="text-decoration-none">
                                                    <?= htmlspecialchars($colDef['label']) ?><?= htmlspecialchars(sortIndicator($colDef['sort'], $sortColumn, $sortDir)) ?>
                                                </a>
                                                <?php else : ?>
                                                    <?= htmlspecialchars($colDef['label']) ?>
                                                <?php endif; ?>
                                                <?php if ($colIndex < $lastIndex) : ?>
                                                <a href="<?= htmlspecialchars(moveColumnUrl($colKey, 'right', $selectedColumns)) ?>"
                                                   class="text-decoration-none text-body-secondary col-move"
                                                   aria-label="Move <?= htmlspecialchars($colDef['label']) ?> column right"
                                                   title="Move <?= htmlspecialchars($colDef['label']) ?> right">
                                                    <i class="bi bi-chevron-right small" aria-hidden="true"></i>
                                                </a>
                                                <?php endif; ?>
                                            </span>
                                        </th>
                                        <?php endforeach; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php $cellContext = ['modelNames' => $modelNameLookup]; ?>
                                    <?php foreach ($courses as $course) : ?>
                                    <tr>
                                        <td>
                                            <a href="course.php?id=<?= htmlspecialchars(urlencode($course['course_id'])) ?>" class="text-decoration-none">
                                                <?= htmlspecialchars($course['course_name']) ?>
                                            </a>
                                        </td>
                                        <?php foreach ($selectedColumns as $colKey) : ?>
                                            <?= renderCourseCell($colKey, $course, $cellContext) ?>
                                        <?php endforeach; ?>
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
                            <p class="h5 text-body-secondary mb-3">No courses found</p>
                            <p class="text-body-secondary mb-0">Try adjusting your filters or search terms.</p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<script>
    // The sidebar toggle is a real link (?sidebar=collapsed|expanded): the state
    // is server-rendered, survives every sort/filter navigation (all nav links
    // rebuild from the query string), and is shareable. This script only supplies
    // the device default — collapsed on mobile — when the URL doesn't say
    // otherwise, and repoints the toggle link to match.
    (function () {
        if (new URLSearchParams(window.location.search).has('sidebar')) return;
        if (!window.matchMedia('(max-width: 767.98px)').matches) return;
        var sidebar = document.getElementById('filtersSidebar');
        var toggle = document.querySelector('.app-sidebar-toggle');
        if (!sidebar || !toggle) return;
        sidebar.classList.add('app-sidebar-collapsed');
        var url = new URL(window.location.href);
        url.searchParams.set('sidebar', 'expanded');
        toggle.setAttribute('href', url.pathname + url.search);
        toggle.setAttribute('aria-expanded', 'false');
    })();
</script>
<?php include 'includes/footer.php'; ?>
