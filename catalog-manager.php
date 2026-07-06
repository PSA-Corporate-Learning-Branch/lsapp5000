<?php

/**
 * Catalog Manager Dashboard
 *
 * A focused, section-based view of curriculum curation: catalog gaps, pending
 * requests and reviews, change activity, and partner/administrator churn.
 * Admin-only, read-only — all data comes from
 * includes/curriculum_dashboard_service.php.
 */

require_once __DIR__ . '/includes/auth.php';
$page_title = 'Catalog Manager';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/curriculum_dashboard_service.php';

requireAuth(1);

$base = APP_BASE_PATH;

$sections = [
    'overview' => [
        'label' => 'Overview',
        'icon' => 'bi-speedometer2',
        'description' => 'Key curriculum health indicators and workload at a glance.',
    ],
    'catalog' => [
        'label' => 'Catalog gaps',
        'icon' => 'bi-clipboard-x',
        'description' => 'Find courses with missing metadata, ownership, repositories, or overdue reviews.',
    ],
    'requests' => [
        'label' => 'Requests & reviews',
        'icon' => 'bi-inboxes',
        'description' => 'Triage new courses, resource reviews, and drafts in progress.',
    ],
    'activity' => [
        'label' => 'Change activity',
        'icon' => 'bi-activity',
        'description' => 'Review change-request workload and recent committed course edits.',
    ],
    'partners' => [
        'label' => 'Partners & administrators',
        'icon' => 'bi-building',
        'description' => 'Monitor recently added partners and administrator changes.',
    ],
];

$activeSection = $_GET['section'] ?? 'overview';
if (!isset($sections[$activeSection])) {
    $activeSection = 'overview';
}

// The overview counts support the header, navigation, and KPI page. Detailed
// queries are limited to the selected section.
$stats = cmDashboardStats($db);

// Section datasets are loaded per active section in the switch below, but the
// templates that dereference these five directly render far from their case.
// Seed them with empty defaults so they are always defined — both to satisfy
// static analysis and to stay safe if a future edit reads one outside its
// section guard. (The remaining section datasets are read behind empty()/isset
// guards, so they need no default.)
$gapTab             = 'taxonomy';
$taxCoverage        = [];
$selectedTax        = null;
$selectedTaxLabel   = null;
$selectedTaxUrl     = 'edit';
$taxDrillCourses    = [];
$selectedOther      = 'steward';
$otherGapCourses    = [];
$recentlyChanged    = [];
$crSummary          = ['open_total' => 0, 'urgent_open' => 0, 'closed_total' => 0, 'progress' => []];

// "Other gaps" — the course-level gaps under the second sub-tab. Each is its own
// left-nav entry driving a course list; metadata (label/icon/count/link style) here,
// the selected widget's list is loaded in the switch below.
$otherGaps = [
    'steward' => [
        'label' => 'No Course Steward', 'title' => 'Courses without a Course Steward', 'icon' => 'bi-person-x-fill',
        'count' => (int)$stats['missing_steward'], 'url' => 'course',
        'note' => 'PSA Corporate Learning Branch courses only',
        'empty' => 'Every active PSA Corporate Learning Branch course has a steward.',
    ],
    'repo' => [
        'label' => 'No GitHub repo', 'title' => 'Courses without a GitHub repo', 'icon' => 'bi-github',
        'count' => (int)$stats['without_repo'], 'url' => 'course', 'note' => '',
        'empty' => 'Every active course has a repo.',
    ],
    'description' => [
        'label' => 'No description', 'title' => 'Courses without a description', 'icon' => 'bi-card-text',
        'count' => (int)$stats['missing_description'], 'url' => 'edit', 'note' => '',
        'empty' => 'All active courses describe themselves.',
    ],
    'overdue' => [
        'label' => 'Overdue for review', 'title' => 'Overdue for review', 'icon' => 'bi-hourglass-split',
        'count' => (int)$stats['stale'], 'url' => 'course',
        'note' => 'Active, not edited in 12+ months',
        'empty' => 'Nothing is stale right now.',
    ],
];

switch ($activeSection) {
    case 'catalog':
        // Catalog gaps is split into two sub-tabs so the view isn't all at once:
        // taxonomy coverage vs. the course-level gaps (steward/repo/description/stale).
        $gapTab = $_GET['gap'] ?? 'taxonomy';
        if (!in_array($gapTab, ['taxonomy', 'courses'], true)) {
            $gapTab = 'taxonomy';
        }
        $selectedTax = $_GET['tax'] ?? null;
        if ($selectedTax !== null) {
            $gapTab = 'taxonomy'; // a drill-down request implies the taxonomy tab
        }

        if ($gapTab === 'taxonomy') {
            $taxCoverage = cmTaxonomyCoverage($db);
            // Drill-down: list the courses missing one selected taxonomy term at a time,
            // so the view never has to render every taxonomy across hundreds of courses.
            if ($selectedTax !== null) {
                foreach ($taxCoverage as $dim) {
                    if ($dim['key'] === $selectedTax) {
                        $selectedTaxLabel = $dim['label'];
                        $selectedTaxUrl = $dim['url'];
                        break;
                    }
                }
                if ($selectedTaxLabel === null) {
                    $selectedTax = null; // unknown key — ignore
                } else {
                    $taxDrillCourses = cmCoursesMissingTaxonomyTerm($db, $selectedTax, 200);
                }
            }
        } else {
            // Other gaps: a left nav of gap types, one widget's course list at a time.
            $selectedOther = $_GET['other'] ?? 'steward';
            if (!isset($otherGaps[$selectedOther])) {
                $selectedOther = 'steward';
            }
            $otherGapCourses = match ($selectedOther) {
                'repo'        => cmCoursesWithoutRepo($db, 200),
                'description' => cmCoursesMissingDescription($db, 200),
                'overdue'     => cmStaleCourses($db, 12, 200),
                default       => cmCoursesMissingSteward($db, 200),
            };
        }
        break;

    case 'requests':
        $needingReview = cmCoursesNeedingReview($db, 25);
        $openReviews = cmOpenResourceReviews($db, 15);
        $recentlyChanged = cmRecentlyChangedCourses($db, 12);
        break;

    case 'activity':
        $recentlyChanged = cmRecentlyChangedCourses($db, 12);
        $recentWrites = cmRecentCourseWrites($db, 15);
        $crSummary = cmChangeRequestSummary($db);
        $recentCRs = cmRecentChangeRequests($db, 12);
        $crByAssignee = cmChangeRequestsByAssignee($db);
        break;

    case 'partners':
        $recentPartners = cmRecentPartners($db, 10);
        $recentAdmins = cmRecentPartnerAdmins($db, 10);
        $retiredAdmins = cmRetiredPartnerAdmins($db, 10);
        break;
}

// --- Render helpers ---------------------------------------------------------
$h         = fn ($s): string => htmlspecialchars((string)($s ?? ''), ENT_QUOTES);
$courseUrl = fn (string $id): string => $base . '/course.php?id=' . urlencode($id);
$editUrl   = fn (string $id): string => $base . '/course_edit.php?id=' . urlencode($id);
$fmtDate   = function (?string $s): string {
    if ($s === null || $s === '') {
        return '—';
    }
    $t = strtotime($s);
    return $t ? date('M j, Y', $t) : $s;
};
$fmtTs = function ($ts): string {
    $ts = (int)$ts;
    return $ts > 0 ? date('M j, Y', $ts) : '—';
};
$personName = fn (?string $name, ?string $idir): string =>
    ($name !== null && $name !== '') ? $name : (($idir !== null && $idir !== '') ? $idir : 'Unknown');

/** Bootstrap colour for a change-request progress state. */
$progressColor = fn (string $p): string => match ($p) {
    'Not Started'      => 'secondary',
    'In Progress'      => 'primary',
    'In Review'        => 'info',
    'Ready to Publish' => 'success',
    'Closed'           => 'success',
    default            => 'secondary',
};

// Taxonomy coverage content — a left-hand list of taxonomies that drives the
// right-hand course list. Wrapped in #taxonomy-content so an htmx drill-down can
// swap the whole block (keeping the selected item highlighted) in place. Shared by
// the full page and the htmx fragment so the two render identically.
$renderTaxonomyContent = function () use ($taxCoverage, $selectedTax, $selectedTaxLabel, $selectedTaxUrl, $taxDrillCourses, $h, $editUrl, $courseUrl): void {
    // Learning outcomes are fixed on the course page (create-on-add picker);
    // every other term on the edit form.
    $drillUrl = $selectedTaxUrl === 'course' ? $courseUrl : $editUrl;
    ?>
    <div id="taxonomy-content" class="row g-4 mb-5">

        <!-- Left: the list of taxonomies -->
        <div class="col-md-5 col-lg-4" id="taxonomy-coverage">
            <div class="card">
                <div class="card-header">
                    <i class="bi bi-tags-fill me-1 text-warning-emphasis" aria-hidden="true"></i>Taxonomy coverage
                    <div class="small fw-normal text-body-secondary mt-1">Active courses missing each term</div>
                </div>
                <?php if (empty($taxCoverage)) : ?>
                <div class="card-body">
                    <p class="text-success-emphasis mb-0"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>Every active course is fully tagged.</p>
                </div>
                <?php else : ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($taxCoverage as $dim) :
                        $applicable = max(1, (int)$dim['applicable']);
                        $pct = round(((int)$dim['missing'] / $applicable) * 100);
                        $isSel = ($selectedTax === $dim['key']);
                        ?>
                    <a class="list-group-item list-group-item-action <?= $isSel ? 'active' : '' ?>"
                       href="?section=catalog&amp;gap=taxonomy&amp;tax=<?= $h($dim['key']) ?>"
                       hx-get="?section=catalog&amp;gap=taxonomy&amp;tax=<?= $h($dim['key']) ?>"
                       hx-target="#taxonomy-content" hx-swap="outerHTML" hx-push-url="true"
                        <?= $isSel ? 'aria-current="true"' : '' ?>>
                        <div class="d-flex justify-content-between align-items-center">
                            <span class="fw-semibold"><?= $h($dim['label']) ?><?php if ($dim['optional']) :
                                ?> <span class="badge bg-secondary-subtle text-body-secondary fw-normal" title="Only counts courses where this term is expected">optional</span><?php
                                                      endif; ?></span>
                            <span class="small text-nowrap ms-2"><?= (int)$dim['missing'] ?> / <?= (int)$dim['applicable'] ?></span>
                        </div>
                        <div class="progress mt-1" role="progressbar" aria-label="<?= $h($dim['label']) ?> missing" aria-valuenow="<?= (int)$dim['missing'] ?>" aria-valuemin="0" aria-valuemax="<?= (int)$dim['applicable'] ?>" style="height: .4rem;">
                            <div class="progress-bar <?= (int)$dim['missing'] ? 'bg-warning' : 'bg-success' ?>" style="width: <?= $pct ?>%"></div>
                        </div>
                    </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Right: courses missing the selected taxonomy term -->
        <div class="col-md-7 col-lg-8">
            <?php if ($selectedTaxLabel !== null) : ?>
            <div class="card">
                <div class="card-header">
                    <i class="bi bi-funnel-fill me-1" aria-hidden="true"></i>Courses missing <strong><?= $h($selectedTaxLabel) ?></strong>
                    <span class="badge bg-warning-subtle text-warning-emphasis ms-1"><?= count($taxDrillCourses) ?></span>
                </div>
                <div class="card-body">
                    <?php if (empty($taxDrillCourses)) : ?>
                        <p class="text-success-emphasis mb-0"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>No active courses are missing this term.</p>
                    <?php else : ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($taxDrillCourses as $c) : ?>
                        <a href="<?= $h($drillUrl($c['course_id'])) ?>" class="list-group-item list-group-item-action px-0 text-truncate"><?= $h($c['course_name'] ?: $c['course_id']) ?></a>
                        <?php endforeach; ?>
                        <?php if (count($taxDrillCourses) >= 200) : ?>
                        <div class="list-group-item px-0 small text-body-secondary border-0">Showing the first 200 &mdash; fix these and refresh for more.</div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php else : ?>
            <div class="card h-100 border-0 bg-body-tertiary">
                <div class="card-body d-flex align-items-center text-body-secondary">
                    <i class="bi bi-arrow-left-circle me-2 fs-5" aria-hidden="true"></i>Select a taxonomy on the left to list the active courses missing it.
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php
};

// Other-gaps content — a left nav of course-level gap types driving a per-widget
// course list, with the same #other-content swap pattern as the taxonomy tab.
$renderOtherGapsContent = function () use ($otherGaps, $selectedOther, $otherGapCourses, $h, $courseUrl, $editUrl, $fmtDate): void {
    $sel = $otherGaps[$selectedOther] ?? reset($otherGaps);
    ?>
    <div id="other-content" class="row g-4 mb-5">

        <!-- Left: the list of course-level gaps -->
        <div class="col-md-5 col-lg-4">
            <div class="card">
                <div class="card-header"><i class="bi bi-clipboard-x me-1" aria-hidden="true"></i>Other gaps</div>
                <div class="list-group list-group-flush">
                    <?php foreach ($otherGaps as $key => $g) : ?>
                    <a class="list-group-item list-group-item-action d-flex justify-content-between align-items-center <?= $selectedOther === $key ? 'active' : '' ?>"
                       href="?section=catalog&amp;gap=courses&amp;other=<?= $h($key) ?>"
                       hx-get="?section=catalog&amp;gap=courses&amp;other=<?= $h($key) ?>"
                       hx-target="#other-content" hx-swap="outerHTML" hx-push-url="true"
                        <?= $selectedOther === $key ? 'aria-current="true"' : '' ?>>
                        <span class="text-truncate me-2"><i class="bi <?= $h($g['icon']) ?> me-2" aria-hidden="true"></i><?= $h($g['label']) ?></span>
                        <span class="badge text-nowrap <?= $selectedOther === $key ? 'text-bg-light' : 'bg-secondary-subtle text-body-emphasis' ?>"><?= (int)$g['count'] ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Right: the selected gap's course list -->
        <div class="col-md-7 col-lg-8">
            <div class="card">
                <div class="card-header">
                    <i class="bi <?= $h($sel['icon']) ?> me-1" aria-hidden="true"></i><?= $h($sel['title']) ?>
                    <span class="badge bg-secondary-subtle text-body-emphasis ms-1"><?= (int)$sel['count'] ?></span>
                    <?php if ($sel['note'] !== '') : ?>
                    <div class="small fw-normal text-body-secondary mt-1"><?= $h($sel['note']) ?></div>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <?php if (empty($otherGapCourses)) : ?>
                        <p class="text-success-emphasis mb-0"><i class="bi bi-check-circle me-1" aria-hidden="true"></i><?= $h($sel['empty']) ?></p>
                    <?php else : ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($otherGapCourses as $c) :
                            $url = $sel['url'] === 'edit' ? $editUrl($c['course_id']) : $courseUrl($c['course_id']);
                            ?>
                        <a href="<?= $h($url) ?>" class="list-group-item list-group-item-action px-0 d-flex justify-content-between align-items-center">
                            <span class="text-truncate me-2"><?= $h($c['course_name'] ?: $c['course_id']) ?></span>
                            <?php if ($selectedOther === 'steward') : ?>
                                <span class="badge bg-danger-subtle text-danger-emphasis text-nowrap">no steward</span>
                            <?php elseif ($selectedOther === 'repo' && !empty($c['completion_model']) && $c['completion_model'] !== 'undefined') : ?>
                                <span class="badge bg-secondary-subtle text-body-emphasis text-nowrap"><?= $h($c['completion_model']) ?></span>
                            <?php elseif ($selectedOther === 'overdue') : ?>
                                <span class="small text-body-secondary text-nowrap"><?= $h($fmtDate($c['modified_at'] ?? null)) ?></span>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                        <?php if (count($otherGapCourses) >= 200) : ?>
                        <div class="list-group-item px-0 small text-body-secondary border-0">Showing the first 200 &mdash; fix these and refresh for more.</div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
};

// htmx: a taxonomy drill-down returns just the #taxonomy-content block, swapped in
// place — no full reload, no fragment jump. The plain href is the no-JS fallback.
if (!empty($_SERVER['HTTP_HX_REQUEST']) && $activeSection === 'catalog') {
    if (isset($_GET['tax'])) {
        $renderTaxonomyContent();
        exit;
    }
    if (isset($_GET['other'])) {
        $renderOtherGapsContent();
        exit;
    }
}

require_once 'includes/header.php';

/** KPI tiles: [label, value, icon, url, tone]. */
$kpis = [
    ['Active courses', $stats['active_courses'], 'bi-journal-bookmark-fill', $base . '/courses.php', 'primary'],
    ['Needs review', $stats['needing_review'], 'bi-inbox-fill', $base . '/catalog-manager.php?section=requests', 'warning'],
    ['Missing taxonomy', $stats['missing_taxonomy'], 'bi-tags-fill', $base . '/catalog-manager.php?section=catalog&gap=taxonomy#taxonomy-coverage', 'warning'],
    ['No steward', $stats['missing_steward'], 'bi-person-x-fill', $base . '/catalog-manager.php?section=catalog&gap=courses&other=steward', 'danger'],
    ['No repo', $stats['without_repo'], 'bi-github', $base . '/catalog-manager.php?section=catalog&gap=courses&other=repo', 'warning'],
    ['Open change reqs', $stats['open_change_requests'], 'bi-pencil-square', $base . '/catalog-manager.php?section=activity', 'info'],
    ['Urgent changes', $stats['urgent_change_requests'], 'bi-exclamation-triangle-fill', $base . '/catalog-manager.php?section=activity', 'danger'],
    ['Open reviews', $stats['open_resource_reviews'], 'bi-clipboard-check-fill', $base . '/catalog-manager.php?section=requests', 'info'],
];

// No rolled-up badge for Catalog gaps: summing taxonomy + no-repo + no-steward
// double-counts courses and is dominated by "no GitHub repo". The per-taxonomy and
// per-widget counts inside the section carry the real numbers.
$sectionCounts = [
    'requests' => (int)$stats['needing_review'] + (int)$stats['open_resource_reviews'] + (int)$stats['draft_courses'],
    'activity' => (int)$stats['open_change_requests'],
];
?>

<div class="container-fluid">
    <div class="row gx-0">
        <aside class="app-sidebar col-md-3 bg-body-tertiary border-end" id="curriculumSidebar">
            <div class="app-sidebar-inner p-4">
                <h2 class="h5 mb-3">Catalog sections</h2>
                <div class="list-group mb-4">
                    <?php foreach ($sections as $key => $section) :
                        $isActive = $key === $activeSection;
                        $sectionUrl = $base . '/catalog-manager.php' . ($key === 'overview' ? '' : '?section=' . $key);
                        ?>
                    <a href="<?= $h($sectionUrl) ?>"
                       class="list-group-item list-group-item-action d-flex justify-content-between align-items-center <?= $isActive ? 'active' : '' ?>"
                        <?= $isActive ? 'aria-current="page"' : '' ?>>
                        <span><i class="bi <?= $h($section['icon']) ?> me-2" aria-hidden="true"></i><?= $h($section['label']) ?></span>
                        <?php if (isset($sectionCounts[$key]) && $sectionCounts[$key] > 0) : ?>
                            <span class="badge <?= $isActive ? 'bg-light text-primary' : 'bg-secondary-subtle text-secondary-emphasis' ?> rounded-pill">
                                <?= number_format($sectionCounts[$key]) ?>
                            </span>
                        <?php endif; ?>
                    </a>
                    <?php endforeach; ?>
                </div>

                <h2 class="h6 mb-3">Related tools</h2>
                <div class="list-group list-group-flush small">
                    <a href="<?= $base ?>/courses.php" class="list-group-item list-group-item-action bg-transparent px-0">
                        <i class="bi bi-journal-bookmark me-2" aria-hidden="true"></i>Course catalog
                    </a>
                    <a href="<?= $base ?>/course-changes/" class="list-group-item list-group-item-action bg-transparent px-0">
                        <i class="bi bi-pencil-square me-2" aria-hidden="true"></i>Change requests
                    </a>
                    <a href="<?= RESOURCE_REVIEW_BASE_PATH ?>/" class="list-group-item list-group-item-action bg-transparent px-0">
                        <i class="bi bi-clipboard-check me-2" aria-hidden="true"></i>Resource reviews
                    </a>
                </div>
            </div>
        </aside>

        <main class="col p-3 p-md-4" id="main-content">
            <div class="bg-body-secondary-subtle p-3 p-md-4 mb-4 rounded">
                <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
                    <div class="d-flex align-items-start gap-3">
                        <button class="btn btn-outline-secondary app-sidebar-toggle" type="button"
                                data-sidebar-target="#curriculumSidebar" aria-expanded="true"
                                aria-controls="curriculumSidebar" aria-label="Toggle sidebar">
                            <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                        </button>
                        <div>
                            <h1 class="mb-2"><i class="bi bi-diagram-3-fill me-2" aria-hidden="true"></i>Catalog Manager<?= docInfoIcon('docs/guides/curriculum-manager.md', 'About the Catalog Manager') ?></h1>
                            <p class="text-body-secondary mb-0"><?= $h($sections[$activeSection]['description']) ?></p>
                        </div>
                    </div>
                    <div class="text-body-emphasis text-end">
                        <div class="fs-3 fw-bold"><?= number_format($stats['active_courses']) ?></div>
                        <div class="small text-body-secondary">active courses</div>
                    </div>
                </div>
            </div>

            <?php if ($activeSection === 'overview') : ?>
            <div class="row row-cols-2 row-cols-md-4 g-3 mb-4">
                <?php foreach ($kpis as [$label, $value, $icon, $url, $tone]) : ?>
                <div class="col">
                    <a href="<?= $h($url) ?>" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                        <div class="card-body text-center py-3">
                            <i class="bi <?= $h($icon) ?> fs-4 text-<?= $h($tone) ?>-emphasis d-block mb-1" aria-hidden="true"></i>
                            <div class="fs-4 fw-bold text-body"><?= number_format((int)$value) ?></div>
                            <div class="small text-body-secondary"><?= $h($label) ?></div>
                        </div>
                    </a>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

    <!-- ============================ CATALOG GAPS ============================ -->
    <?php if ($activeSection === 'catalog') : ?>
    <h2 class="h4 mb-3 text-body-secondary"><i class="bi bi-clipboard-x me-2" aria-hidden="true"></i>Catalog gaps</h2>
    <ul class="nav nav-tabs mb-4">
        <li class="nav-item">
            <a class="nav-link <?= $gapTab === 'taxonomy' ? 'active' : '' ?>" <?= $gapTab === 'taxonomy' ? 'aria-current="page"' : '' ?> href="?section=catalog&amp;gap=taxonomy">
                <i class="bi bi-tags-fill me-1" aria-hidden="true"></i>Taxonomy coverage
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $gapTab === 'courses' ? 'active' : '' ?>" <?= $gapTab === 'courses' ? 'aria-current="page"' : '' ?> href="?section=catalog&amp;gap=courses">
                <i class="bi bi-clipboard-x me-1" aria-hidden="true"></i>Other Gaps
            </a>
        </li>
    </ul>

        <?php if ($gapTab === 'taxonomy') : ?>
            <?php $renderTaxonomyContent(); ?>
        <?php else : ?>
            <?php $renderOtherGapsContent(); ?>
        <?php endif; ?>

    <!-- ===================== REQUESTS & REVIEWS ===================== -->
    <?php endif; ?>
    <?php if ($activeSection === 'requests') : ?>
    <h2 class="h4 mb-3 text-body-secondary"><i class="bi bi-inboxes me-2" aria-hidden="true"></i>Requests &amp; reviews</h2>
    <div class="row g-4 mb-5">

        <!-- Needing review/approval -->
        <div class="col-xl-4">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-inbox-fill me-1 text-warning-emphasis" aria-hidden="true"></i>New courses awaiting review
                        <span class="badge bg-warning-subtle text-warning-emphasis ms-1"><?= (int)$stats['needing_review'] ?></span>
                    </span>
                    <a href="<?= $base ?>/requested_courses.php" class="small text-decoration-none">All</a>
                </div>
                <div class="card-body">
                    <?php if (empty($needingReview)) : ?>
                        <p class="text-body-secondary mb-0">No pending course requests.</p>
                    <?php else : ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($needingReview as $c) : ?>
                        <a href="<?= $h($courseUrl($c['course_id'])) ?>" class="list-group-item list-group-item-action px-0">
                            <div class="d-flex justify-content-between align-items-center">
                                <span class="text-truncate me-2 fw-medium"><?= $h($c['course_name'] ?: $c['course_id']) ?></span>
                                <span class="small text-body-secondary text-nowrap"><?= $h($fmtDate($c['requested'])) ?></span>
                            </div>
                            <?php if (!empty($c['requested_by_name'])) : ?>
                            <div class="small text-body-secondary">by <?= $h($personName($c['requested_by_name'], $c['requested_by_idir'])) ?></div>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Open resource reviews -->
        <div class="col-xl-4">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-clipboard-check-fill me-1 text-info-emphasis" aria-hidden="true"></i>Open resource reviews
                        <span class="badge bg-info-subtle text-info-emphasis ms-1"><?= (int)$stats['open_resource_reviews'] ?></span>
                    </span>
                    <a href="<?= RESOURCE_REVIEW_BASE_PATH ?>/" class="small text-decoration-none">All</a>
                </div>
                <div class="card-body">
                    <?php if (empty($openReviews)) : ?>
                        <p class="text-body-secondary mb-0">No reviews in progress.</p>
                    <?php else : ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($openReviews as $r) : ?>
                        <a href="<?= RESOURCE_REVIEW_BASE_PATH ?>/view.php?id=<?= urlencode($r['review_id']) ?>" class="list-group-item list-group-item-action px-0">
                            <div class="d-flex justify-content-between align-items-center">
                                <span class="text-truncate me-2 fw-medium"><?= $h($r['resource_name']) ?></span>
                                <span class="small text-body-secondary text-nowrap"><?= $h($fmtDate($r['created_at'])) ?></span>
                            </div>
                            <div class="small text-body-secondary">
                                <?= $h($r['resource_type']) ?><?php if (!empty($r['course_name'])) :
                                    ?> · <?= $h($r['course_name']) ?><?php
                                endif; ?>
                            </div>
                        </a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Draft courses -->
        <div class="col-xl-4">
            <div class="card h-100">
                <div class="card-header">
                    <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>Draft courses in progress
                    <span class="badge bg-secondary-subtle text-body-emphasis ms-1"><?= (int)$stats['draft_courses'] ?></span>
                </div>
                <div class="card-body">
                    <?php
                    // Draft list reuses the recently-changed query scope; pull drafts directly.
                    $drafts = array_values(array_filter($recentlyChanged, fn ($c) => $c['status'] === 'Draft'));
                    ?>
                    <?php if ((int)$stats['draft_courses'] === 0) : ?>
                        <p class="text-body-secondary mb-0">No drafts open.</p>
                    <?php elseif (empty($drafts)) : ?>
                        <p class="text-body-secondary mb-0"><?= (int)$stats['draft_courses'] ?> draft<?= $stats['draft_courses'] === 1 ? '' : 's' ?> — see the catalog filtered by Draft status.</p>
                        <a href="<?= $base ?>/courses.php?status%5B%5D=Draft" class="small text-decoration-none">View drafts</a>
                    <?php else : ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($drafts as $c) : ?>
                        <a href="<?= $h($courseUrl($c['course_id'])) ?>" class="list-group-item list-group-item-action px-0 d-flex justify-content-between align-items-center">
                            <span class="text-truncate me-2"><?= $h($c['course_name'] ?: $c['course_id']) ?></span>
                            <span class="small text-body-secondary text-nowrap"><?= $h($fmtDate($c['modified_at'])) ?></span>
                        </a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- ===================== CHANGE ACTIVITY ===================== -->
    <?php endif; ?>
    <?php if ($activeSection === 'activity') : ?>
    <h2 class="h4 mb-3 text-body-secondary"><i class="bi bi-activity me-2" aria-hidden="true"></i>Change activity</h2>
    <div class="row g-4 mb-5">

        <!-- Change request summary -->
        <div class="col-xl-4">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-bar-chart-fill me-1" aria-hidden="true"></i>Change requests</span>
                    <a href="<?= $base ?>/course-changes/" class="small text-decoration-none">Open board</a>
                </div>
                <div class="card-body">
                    <div class="d-flex gap-3 mb-3">
                        <div>
                            <div class="fs-4 fw-bold text-body"><?= (int)$crSummary['open_total'] ?></div>
                            <div class="small text-body-secondary">open</div>
                        </div>
                        <div>
                            <div class="fs-4 fw-bold text-danger-emphasis"><?= (int)$crSummary['urgent_open'] ?></div>
                            <div class="small text-body-secondary">urgent</div>
                        </div>
                        <div>
                            <div class="fs-4 fw-bold text-success-emphasis"><?= (int)$crSummary['closed_total'] ?></div>
                            <div class="small text-body-secondary">closed</div>
                        </div>
                    </div>
                    <div class="small text-body-secondary mb-1">By progress</div>
                    <ul class="list-unstyled mb-3">
                        <?php foreach ($crSummary['progress'] as $state => $n) : ?>
                        <li class="d-flex justify-content-between border-bottom py-1">
                            <span><span class="badge bg-<?= $h($progressColor($state)) ?>-subtle text-<?= $h($progressColor($state)) ?>-emphasis"><?= $h($state) ?></span></span>
                            <span class="text-body-emphasis fw-medium"><?= (int)$n ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if (!empty($crByAssignee)) : ?>
                    <div class="small text-body-secondary mb-1">Open by assignee</div>
                    <ul class="list-unstyled mb-0">
                        <?php foreach ($crByAssignee as $row) : ?>
                        <li class="d-flex justify-content-between py-1">
                            <span class="text-truncate me-2"><?= $h($row['assignee']) ?></span>
                            <span class="text-body-emphasis fw-medium"><?= (int)$row['n'] ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Recent open change requests -->
        <div class="col-xl-4">
            <div class="card h-100">
                <div class="card-header">
                    <i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Recent open change requests
                </div>
                <div class="card-body">
                    <?php if (empty($recentCRs)) : ?>
                        <p class="text-body-secondary mb-0">No open change requests.</p>
                    <?php else : ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($recentCRs as $cr) : ?>
                        <a href="<?= $base ?>/course-changes/view.php?id=<?= urlencode($cr['changeid']) ?>" class="list-group-item list-group-item-action px-0">
                            <div class="d-flex justify-content-between align-items-center">
                                <span class="text-truncate me-2 fw-medium">
                                    <?php if ((int)$cr['urgent']) :
                                        ?><i class="bi bi-exclamation-triangle-fill text-danger-emphasis me-1" aria-hidden="true" title="Urgent"></i><?php
                                    endif; ?>
                                    <?= $h($cr['course_name'] ?: $cr['courseid']) ?>
                                </span>
                                <span class="badge bg-<?= $h($progressColor((string)$cr['progress'])) ?>-subtle text-<?= $h($progressColor((string)$cr['progress'])) ?>-emphasis text-nowrap"><?= $h($cr['progress']) ?></span>
                            </div>
                            <div class="small text-body-secondary">
                                <?= $h($cr['category']) ?><?php if (!empty($cr['scope'])) :
                                    ?> · <?= $h($cr['scope']) ?><?php
                                endif; ?> · updated <?= $h($fmtTs($cr['date_modified'])) ?>
                            </div>
                        </a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Recent committed course writes (audit log) -->
        <div class="col-xl-4">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-clock-history me-1" aria-hidden="true"></i>Recent course edits
                        <span class="badge bg-secondary-subtle text-body-emphasis ms-1" title="Committed writes from the audit log">audit</span>
                    </span>
                    <a href="<?= $base ?>/audit/?entity_type=courses" class="small text-decoration-none">Log</a>
                </div>
                <div class="card-body">
                    <?php if (empty($recentWrites)) : ?>
                        <p class="text-body-secondary mb-0">No course writes recorded yet.</p>
                    <?php else : ?>
                    <div class="list-group list-group-flush">
                        <?php
                        $actionTone = ['insert' => 'success', 'update' => 'primary', 'delete' => 'danger'];
                        foreach ($recentWrites as $w) :
                            $tone = $actionTone[$w['action']] ?? 'secondary';
                            ?>
                        <div class="list-group-item px-0">
                            <div class="d-flex justify-content-between align-items-center">
                                <span class="text-truncate me-2">
                                    <?php if (!empty($w['entity_id']) && !empty($w['course_name'])) : ?>
                                    <a href="<?= $h($courseUrl((string)$w['entity_id'])) ?>" class="text-decoration-none fw-medium"><?= $h($w['course_name']) ?></a>
                                    <?php else : ?>
                                    <span class="fw-medium"><?= $h($w['course_name'] ?: $w['entity_id']) ?></span>
                                    <?php endif; ?>
                                </span>
                                <span class="badge bg-<?= $h($tone) ?>-subtle text-<?= $h($tone) ?>-emphasis text-nowrap"><?= $h($w['action']) ?></span>
                            </div>
                            <div class="small text-body-secondary">
                                <?= $h($personName($w['actor_name'], $w['actor'])) ?> · <?= $h($fmtDate($w['created_at'])) ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Most recently changed courses -->
        <div class="col-xl-6">
            <div class="card h-100">
                <div class="card-header">
                    <i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Most recently changed courses
                </div>
                <div class="card-body">
                    <?php if (empty($recentlyChanged)) : ?>
                        <p class="text-body-secondary mb-0">No course edits recorded.</p>
                    <?php else : ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="text-body-secondary small">
                                <tr><th scope="col">Course</th><th scope="col">Status</th><th scope="col">Changed</th><th scope="col">By</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentlyChanged as $c) : ?>
                                <tr>
                                    <td><a href="<?= $h($courseUrl($c['course_id'])) ?>" class="text-decoration-none"><?= $h($c['course_name'] ?: $c['course_id']) ?></a></td>
                                    <td><span class="badge bg-secondary-subtle text-body-emphasis"><?= $h($c['status']) ?></span></td>
                                    <td class="small text-body-secondary text-nowrap"><?= $h($fmtDate($c['modified_at'])) ?></td>
                                    <td class="small text-body-secondary"><?= $h($personName($c['modified_by_name'], $c['modified_by_idir'])) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Spacer column to balance the row on xl -->
        <div class="col-xl-6 d-none d-xl-block">
            <div class="card h-100 border-0 bg-body-tertiary">
                <div class="card-body d-flex flex-column justify-content-center text-body-secondary">
                    <p class="mb-2"><i class="bi bi-info-circle me-1" aria-hidden="true"></i><strong>Recent course edits</strong> are committed writes from the audit log — what actually changed in the database.</p>
                    <p class="mb-0"><strong>Change requests</strong> are the workflow tickets in the change-request board; they may or may not have been actioned yet.</p>
                </div>
            </div>
        </div>
    </div>

    <!-- ===================== PARTNERS ===================== -->
    <?php endif; ?>
    <?php if ($activeSection === 'partners') : ?>
    <h2 class="h4 mb-3 text-body-secondary"><i class="bi bi-building me-2" aria-hidden="true"></i>Partners &amp; administrators</h2>
    <div class="row g-4 mb-4">

        <!-- Recent partners -->
        <div class="col-xl-4">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-building-add me-1" aria-hidden="true"></i>Most recent partners</span>
                    <a href="<?= $base ?>/partners/" class="small text-decoration-none">All</a>
                </div>
                <div class="card-body">
                    <?php if (empty($recentPartners)) : ?>
                        <p class="text-body-secondary mb-0">No partners on record.</p>
                    <?php else : ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($recentPartners as $p) : ?>
                        <div class="list-group-item px-0 d-flex justify-content-between align-items-center">
                            <span class="text-truncate me-2">
                                <span class="fw-medium"><?= $h($p['name']) ?></span>
                                <?php if ($p['status'] === 'inactive') :
                                    ?><span class="badge bg-secondary-subtle text-body-emphasis ms-1">inactive</span><?php
                                endif; ?>
                            </span>
                            <span class="text-nowrap small text-body-secondary">
                                <?php if (!empty($p['created_at'])) :
                                    ?><?= $h($fmtDate($p['created_at'])) ?> · <?php
                                endif; ?><?= (int)$p['course_count'] ?> courses
                            </span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Recent partner admins -->
        <div class="col-xl-4">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-person-badge me-1" aria-hidden="true"></i>New partner administrators</span>
                    <a href="<?= $base ?>/partners/" class="small text-decoration-none">Manage</a>
                </div>
                <div class="card-body">
                    <?php if (empty($recentAdmins)) : ?>
                        <p class="text-body-secondary mb-0">No partner administrators on record.</p>
                    <?php else : ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($recentAdmins as $a) : ?>
                        <div class="list-group-item px-0">
                            <div class="d-flex justify-content-between align-items-center">
                                <span class="text-truncate me-2 fw-medium">
                                    <?php if (!empty($a['idir'])) : ?>
                                    <a href="<?= $base ?>/person.php?id=<?= urlencode($a['idir']) ?>" class="text-decoration-none"><?= $h($a['name']) ?></a>
                                    <?php else : ?>
                                        <?= $h($a['name']) ?>
                                    <?php endif; ?>
                                </span>
                                <span class="small text-body-secondary text-nowrap"><?= $h($fmtDate($a['added_at'])) ?></span>
                            </div>
                            <div class="small text-body-secondary">
                                <?= $h($a['partner_name'] ?: 'Unknown partner') ?><?php if (!empty($a['role'])) :
                                    ?> · <?= $h($a['role']) ?><?php
                                endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Retired partner admins -->
        <div class="col-xl-4">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-person-dash me-1" aria-hidden="true"></i>Recently retired administrators</span>
                    <a href="<?= $base ?>/audit/?entity_type=partner_contacts" class="small text-decoration-none">Audit</a>
                </div>
                <div class="card-body">
                    <?php if (empty($retiredAdmins)) : ?>
                        <p class="text-body-secondary mb-0">No administrators removed recently.</p>
                    <?php else : ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($retiredAdmins as $a) : ?>
                        <div class="list-group-item px-0">
                            <div class="d-flex justify-content-between align-items-center">
                                <span class="text-truncate me-2 fw-medium"><?= $h($a['name'] ?: 'Unknown') ?></span>
                                <span class="small text-body-secondary text-nowrap"><?= $h($fmtDate($a['created_at'])) ?></span>
                            </div>
                            <div class="small text-body-secondary">
                                <?= $h($a['partner_name'] ?: 'Unknown partner') ?><?php if (!empty($a['role'])) :
                                    ?> · <?= $h($a['role']) ?><?php
                                endif; ?>
                                <?php if (!empty($a['actor'])) :
                                    ?> · by <?= $h($a['actor']) ?><?php
                                endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
        </main>
    </div>
</div>

<script>
(function () {
    var sidebar = document.getElementById('curriculumSidebar');
    var toggle = document.querySelector('.app-sidebar-toggle[data-sidebar-target="#curriculumSidebar"]');
    if (!sidebar || !toggle) return;

    if (window.matchMedia('(max-width: 767.98px)').matches) {
        sidebar.classList.add('app-sidebar-collapsed');
        toggle.setAttribute('aria-expanded', 'false');
    }

    toggle.addEventListener('click', function () {
        var collapsed = sidebar.classList.toggle('app-sidebar-collapsed');
        toggle.setAttribute('aria-expanded', String(!collapsed));
    });
})();
</script>

<?php require_once 'includes/footer.php'; ?>
