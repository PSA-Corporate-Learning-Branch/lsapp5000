<?php
require_once 'db_connection.php';
require_once 'Parsedown.php';

// Get filter parameters
$search = $_GET['search'] ?? '';
$topics = $_GET['topics'] ?? [];
$audiences = $_GET['audiences'] ?? [];
$delivery = $_GET['delivery'] ?? [];
$status = $_GET['status'] ?? ['Active'];
$hubInclude = $_GET['hub_include'] ?? '';
$sortOrder = $_GET['sort'] ?? 'recent';

// Ensure arrays for multi-select filters
if (!is_array($topics)) $topics = [];
if (!is_array($audiences)) $audiences = [];
if (!is_array($delivery)) $delivery = [];
if (!is_array($status)) $status = [];

// Get filter options from database
$topicOptions = [];
$stmt = $db->query("SELECT DISTINCT Topics FROM courses WHERE Status = 'Active' AND Topics IS NOT NULL ORDER BY Topics");
while ($row = $stmt->fetch()) {
    if (!empty(trim($row['Topics']))) {
        $topicOptions[] = trim($row['Topics']);
    }
}

$audienceOptions = [];
$stmt = $db->query("SELECT DISTINCT Audience FROM courses WHERE Status = 'Active' AND Audience IS NOT NULL ORDER BY Audience");
while ($row = $stmt->fetch()) {
    if (!empty(trim($row['Audience']))) {
        $audienceOptions[] = trim($row['Audience']);
    }
}

$deliveryOptions = [];
$stmt = $db->query("SELECT DISTINCT Method FROM courses WHERE Status = 'Active' AND Method IS NOT NULL ORDER BY Method");
while ($row = $stmt->fetch()) {
    if (!empty(trim($row['Method']))) {
        $deliveryOptions[] = trim($row['Method']);
    }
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

// Add HubInclude filter
if ($hubInclude === 'yes') {
    $query .= " AND HUBInclude = 'Yes'";
}

// Add sort order
if ($search && ($sortOrder === 'relevance' || $sortOrder === 'recent')) {
    // When searching, default to relevance (BM25 rank)
    $query .= " ORDER BY rank ASC, CourseName ASC";
} elseif ($sortOrder === 'alphabetical') {
    $query .= " ORDER BY CourseName ASC";
} else {
    $query .= " ORDER BY Requested DESC"; 
}

$stmt = $db->prepare($query);
$stmt->execute($params);
$courses = $stmt->fetchAll();

// Initialize Parsedown for markdown conversion
$parsedown = new Parsedown();

$page_title = 'Courses';
include 'includes/header.php'; 
?>
    <style>
        .course-summary {
            cursor: pointer;
            list-style: none;
            padding: 0;
            margin: 0;
        }
        .course-summary::-webkit-details-marker {
            display: none;
        }
        .expand-icon {
            transition: transform 0.2s ease;
        }
        details[open] .expand-icon {
            transform: rotate(180deg);
        }
        .course-title {
            color: var(--bs-link-color);
            text-decoration: none;
        }
        .course-title:hover {
            color: var(--bs-link-hover-color);
        }
    </style>
</head>
<body>

    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar Filters -->
            <div class="col-md-3 bg-body-tertiary-subtle border-end p-4" style="min-height: 100vh;">
                <h5 class="mb-4">Filters</h5>
                
                <form method="get" action="">
                    <!-- Search -->
                    <div class="mb-0">
                        <h6 class="text-body-emphasis fw-semibold mb-3">Search Courses</h6>
                        <input type="text" class="form-control form-control-lg mb-1" 
                               name="search" value="<?= htmlspecialchars($search) ?>" 
                               placeholder="Search for courses...">
                    </div>
                    <div class="d-flex mb-2">
                        <div class="me-1 flex-grow-1">
                            <button type="submit" class="btn btn-primary w-100 mb-2">Apply Filters</button>
                        </div>
                        <div class="flex-grow-0">
                            <a href="courses.php" class="btn btn-outline-secondary w-100">Clear All Filters</a>
                        </div>
                    </div>
                    <!-- Status -->
                    <div class="mb-4">
                        <h6 class="text-body-emphasis fw-semibold mb-3">Status</h6>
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
                    </div>

                    <!-- Learning Hub -->
                    <div class="mb-4">
                        <h6 class="text-body-emphasis fw-semibold mb-3">Learning Hub</h6>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="hub_include" value="yes"
                                   id="hub_include" <?= $hubInclude === 'yes' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="hub_include">
                                Only show Learning Hub courses
                            </label>
                        </div>
                    </div>

                    <!-- Delivery Method -->
                    <div class="mb-4">
                        <h6 class="text-body-emphasis fw-semibold mb-3">Delivery Method</h6>
                        <?php foreach ($deliveryOptions as $method): ?>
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
                    </div>

                    <!-- Audience -->
                    <div class="mb-4">
                        <h6 class="text-body-emphasis fw-semibold mb-3">Audience</h6>
                        <?php foreach ($audienceOptions as $audience): ?>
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
                    </div>

                    <!-- Topics -->
                    <div class="mb-4">
                        <h6 class="text-body-emphasis fw-semibold mb-3">Topics</h6>
                        <?php foreach ($topicOptions as $topic): ?>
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
                    </div>
                    <div class="d-flex">
                        <div class="me-2 flex-grow-1">
                            <button type="submit" class="btn btn-primary w-100 mb-2">Apply Filters</button>
                        </div>
                        <div class="me-2 flex-grow-1">
                            <a href="courses.php" class="btn btn-outline-secondary w-100">Clear All Filters</a>
                        </div>
                    </div>
                </form>
            </div>

            <!-- Main Content -->
            <div class="col-md-9 p-4">
                <!-- Header -->
                <div class="bg-body-secondary p-4 rounded-top mb-0">
                    <div class="d-flex align-items-center justify-content-between">
                        <h1 class="mb-0">Courses</h1>
                        <div class="d-flex align-items-center">
                            <span class="badge bg-primary fs-6 px-3 py-2"><?= count($courses) ?></span>
                            <span class="ms-2">courses found</span>
                            <form method="get" style="display: inline;">
                                <?php 
                                // Preserve all existing parameters
                                foreach ($_GET as $key => $value) {
                                    if ($key !== 'sort') {
                                        if (is_array($value)) {
                                            foreach ($value as $v) {
                                                echo '<input type="hidden" name="' . htmlspecialchars($key) . '[]" value="' . htmlspecialchars($v) . '">';
                                            }
                                        } else {
                                            echo '<input type="hidden" name="' . htmlspecialchars($key) . '" value="' . htmlspecialchars($value) . '">';
                                        }
                                    }
                                }
                                ?>
                                <select name="sort" class="form-select form-select-sm ms-3" style="width: auto;">
                                    <option value="recent" <?= $sortOrder === 'recent' ? 'selected' : '' ?>>Sort: Recent First</option>
                                    <option value="alphabetical" <?= $sortOrder === 'alphabetical' ? 'selected' : '' ?>>Sort: Alphabetical</option>
                                    <?php if ($search): ?>
                                    <option value="relevance" <?= $sortOrder === 'relevance' ? 'selected' : '' ?>>Sort: Relevance</option>
                                    <?php endif; ?>
                                </select>
                                <button type="submit" class="btn btn-outline-primary btn-sm ms-2">Sort</button>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Course List -->
                <div class="mt-3">
                    <?php if (count($courses) > 0): ?>
                        <?php foreach ($courses as $course): ?>
                        <div class="card bg-body-tertiary border-0 mb-3">
                            <details>
                                <summary class="course-summary">
                                    <div class="card-body">
                                        <div class="d-flex justify-content-between align-items-start w-100">
                                            <div class="flex-grow-1">
                                                <h5 class="course-title">
                                                    <?= htmlspecialchars($course['CourseName']) ?>
                                                </h5>
                                                <div class="d-flex flex-wrap gap-2">
                                                    <?php if ($course['Method']): ?>
                                                        <span class="badge bg-secondary-subtle"><?= htmlspecialchars($course['Method']) ?></span>
                                                    <?php endif; ?>
                                                    <?php if ($course['Audience']): ?>
                                                        <span class="badge bg-secondary-subtle"><?= htmlspecialchars($course['Audience']) ?></span>
                                                    <?php endif; ?>
                                                    <?php if ($course['Topics']): ?>
                                                        <span class="badge bg-secondary-subtle"><?= htmlspecialchars($course['Topics']) ?></span>
                                                    <?php endif; ?>
                                                    <?php if ($course['Status']): ?>
                                                        <!-- <span class="badge bg-secondary"><?= htmlspecialchars($course['Status']) ?></span> -->
                                                    <?php endif; ?>
                                                </div>
                                                
                                            </div>
                                            <div class="expand-icon text-body-secondary">▼</div>
                                        </div>
                                    </div>
                                </summary>
                                
                                <div class="card-body border-top border-secondary-subtle">
                                    <?php if ($course['CourseDescription']): ?>
                                        <div class="mb-3">
                                            <h6 class="text-body-emphasis">Description</h6>
                                            <div class="text-body-secondary"><?= $parsedown->text($course['CourseDescription']) ?></div>
                                        </div>
                                    <?php endif; ?>
                                    
                                    <div class="row align-items-end">
                                        <div class="col-md-6">
                                            <?php if ($course['Platform']): ?>
                                                <div class="mb-2">
                                                    <strong class="text-body-emphasis">Platform:</strong> 
                                                    <span class="text-body-secondary"><?= htmlspecialchars($course['Platform']) ?></span>
                                                </div>
                                            <?php endif; ?>
                                            <?php if ($course['PartnerName']): ?>
                                                <div class="mb-2">
                                                    <strong class="text-body-emphasis">Corp. Partner:</strong> 
                                                    <span class="text-body-secondary"><?= htmlspecialchars($course['PartnerName']) ?></span>
                                                </div>
                                            <?php endif; ?>
                                        
                                            <div class="d-flex gap-2 align-items-center">
                                                <?php 
                                                $launchUrl = null;
                                                if ($course['Platform'] === 'PSA Learning System' && $course['ELMCourseID']) {
                                                    // For PSA Learning System courses, always use the constructed URL
                                                    $launchUrl = 'https://learning.gov.bc.ca/psc/CHIPSPLM/EMPLOYEE/ELM/c/LM_OD_EMPLOYEE_FL.LM_CRS_DTL_FL.GBL?Page=LM_CRS_DTL_FL&Action=U&ForceSearch=Y&LM_CI_ID=' . $course['ELMCourseID'];
                                                } elseif ($course['RegistrationLink']) {
                                                    $launchUrl = $course['RegistrationLink'];
                                                } elseif ($course['eLearning']) {
                                                    $launchUrl = $course['eLearning'];
                                                } elseif ($course['PathLive']) {
                                                    $launchUrl = $course['PathLive'];
                                                }
                                                ?>
                                                <?php if ($launchUrl): ?>
                                                    <a href="<?= htmlspecialchars($launchUrl) ?>" 
                                                       target="_blank" class="btn btn-primary btn-lg mr-4 d-block">Launch</a>
                                                <?php endif; ?>
                                                <a href="course_view.php?id=<?= $course['CourseID'] ?>" 
                                                   class="text-decoration-none">Direct link to course</a>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </details>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="card bg-body-tertiary border-0 text-center">
                            <div class="card-body py-5">
                                <h5 class="text-body-emphasis">No courses found</h5>
                                <p class="text-body-secondary">Try adjusting your filters or search terms.</p>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>