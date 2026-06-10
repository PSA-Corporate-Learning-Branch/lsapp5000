<?php

/**
 * Curriculum Manager Dashboard
 *
 * A single pane for curriculum curation: catalog gaps (missing taxonomy,
 * stewards, repos, descriptions), pending course requests, change-request
 * workload, recent committed writes (audit log), open resource reviews, and
 * partner/administrator churn. Admin-only, read-only — all data comes from
 * includes/curriculum_dashboard_service.php.
 */

require_once __DIR__ . '/includes/auth.php';
$page_title = 'Curriculum Manager';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/curriculum_dashboard_service.php';

requireAuth(1);

$base = APP_BASE_PATH;

// --- Gather data -----------------------------------------------------------
$stats              = cmDashboardStats($db);
$missingTaxonomy    = cmCoursesMissingTaxonomy($db, 25);
$taxCoverage        = cmTaxonomyCoverageCounts($db);
$missingSteward     = cmCoursesMissingSteward($db, 25);
$withoutRepo        = cmCoursesWithoutRepo($db, 25);
$missingDescription = cmCoursesMissingDescription($db, 15);
$staleCourses       = cmStaleCourses($db, 12, 15);
$needingReview      = cmCoursesNeedingReview($db, 25);
$openReviews        = cmOpenResourceReviews($db, 15);
$recentlyChanged    = cmRecentlyChangedCourses($db, 12);
$recentWrites       = cmRecentCourseWrites($db, 15);
$crSummary          = cmChangeRequestSummary($db);
$recentCRs          = cmRecentChangeRequests($db, 12);
$crByAssignee       = cmChangeRequestsByAssignee($db);
$recentPartners     = cmRecentPartners($db, 10);
$recentAdmins       = cmRecentPartnerAdmins($db, 10);
$retiredAdmins      = cmRetiredPartnerAdmins($db, 10);

require_once 'includes/header.php';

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

/** KPI tiles: [label, value, icon, url, tone]. */
$kpis = [
    ['Active courses', $stats['active_courses'], 'bi-journal-bookmark-fill', $base . '/courses.php', 'primary'],
    ['Needs review', $stats['needing_review'], 'bi-inbox-fill', $base . '/requested_courses.php', 'warning'],
    ['Missing taxonomy', $stats['missing_taxonomy'], 'bi-tags-fill', '#missing-taxonomy', 'warning'],
    ['No steward', $stats['missing_steward'], 'bi-person-x-fill', '#missing-steward', 'danger'],
    ['No repo', $stats['without_repo'], 'bi-github', '#without-repo', 'warning'],
    ['Open change reqs', $stats['open_change_requests'], 'bi-pencil-square', $base . '/course-changes/', 'info'],
    ['Urgent changes', $stats['urgent_change_requests'], 'bi-exclamation-triangle-fill', $base . '/course-changes/', 'danger'],
    ['Open reviews', $stats['open_resource_reviews'], 'bi-clipboard-check-fill', RESOURCE_REVIEW_BASE_PATH . '/', 'info'],
];
?>

<div class="container-fluid p-4" id="main-content">
    <!-- Page header -->
    <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
            <div>
                <h1 class="mb-2"><i class="bi bi-diagram-3-fill me-2" aria-hidden="true"></i>Curriculum Manager</h1>
                <p class="text-body-secondary mb-0">Catalog health at a glance — gaps to close, requests to triage, and recent activity.</p>
            </div>
            <div class="text-body-emphasis text-end">
                <div class="fs-3 fw-bold"><?= number_format($stats['active_courses']) ?></div>
                <div class="small text-body-secondary">active courses</div>
            </div>
        </div>
    </div>

    <!-- KPI strip -->
    <div class="row row-cols-2 row-cols-md-4 row-cols-xl-8 g-3 mb-5">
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

    <!-- ============================ CATALOG GAPS ============================ -->
    <h2 class="h4 mb-3 text-body-secondary"><i class="bi bi-clipboard-x me-2" aria-hidden="true"></i>Catalog gaps</h2>
    <div class="row g-4 mb-5">

        <!-- Missing taxonomy -->
        <div class="col-xl-6" id="missing-taxonomy">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-tags-fill me-1 text-warning-emphasis" aria-hidden="true"></i>Courses missing taxonomy terms
                        <span class="badge bg-warning-subtle text-warning-emphasis ms-1"><?= (int)$stats['missing_taxonomy'] ?></span>
                    </span>
                </div>
                <div class="card-body">
                    <!-- Coverage breakdown -->
                    <?php
                    $total = max(1, (int)$taxCoverage['total']);
                    $dims = [
                        'Topic' => $taxCoverage['topic'],
                        'Audience' => $taxCoverage['audience'],
                        'Delivery method' => $taxCoverage['delivery'],
                        'Platform' => $taxCoverage['platform'],
                    ];
                    ?>
                    <div class="mb-3 small">
                        <?php foreach ($dims as $label => $missing) :
                            $pct = round(($missing / $total) * 100);
                            ?>
                        <div class="d-flex align-items-center mb-1">
                            <div class="text-body-secondary" style="width: 8rem;"><?= $h($label) ?></div>
                            <div class="progress flex-grow-1 me-2" role="progressbar"
                                 aria-label="<?= $h($label) ?> missing" aria-valuenow="<?= (int)$missing ?>"
                                 aria-valuemin="0" aria-valuemax="<?= $total ?>" style="height: .5rem;">
                                <div class="progress-bar bg-warning" style="width: <?= $pct ?>%"></div>
                            </div>
                            <div class="text-body-emphasis" style="width: 3.5rem;"><?= (int)$missing ?> open</div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if (empty($missingTaxonomy)) : ?>
                        <p class="text-success-emphasis mb-0"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>Every active course is fully tagged.</p>
                    <?php else : ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($missingTaxonomy as $c) : ?>
                        <a href="<?= $h($editUrl($c['course_id'])) ?>" class="list-group-item list-group-item-action px-0 d-flex justify-content-between align-items-center">
                            <span class="text-truncate me-2"><?= $h($c['course_name'] ?: $c['course_id']) ?></span>
                            <span class="text-nowrap">
                                <?php if ((int)$c['missing_topic']) :
                                    ?><span class="badge bg-secondary-subtle text-body-emphasis">topic</span><?php
                                endif; ?>
                                <?php if ((int)$c['missing_audience']) :
                                    ?><span class="badge bg-secondary-subtle text-body-emphasis">audience</span><?php
                                endif; ?>
                                <?php if ((int)$c['missing_delivery']) :
                                    ?><span class="badge bg-secondary-subtle text-body-emphasis">delivery</span><?php
                                endif; ?>
                                <?php if ((int)$c['missing_platform']) :
                                    ?><span class="badge bg-secondary-subtle text-body-emphasis">platform</span><?php
                                endif; ?>
                            </span>
                        </a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Missing steward -->
        <div class="col-xl-6" id="missing-steward">
            <div class="card h-100">
                <div class="card-header">
                    <i class="bi bi-person-x-fill me-1 text-danger-emphasis" aria-hidden="true"></i>Courses without a Course Steward
                    <span class="badge bg-danger-subtle text-danger-emphasis ms-1"><?= (int)$stats['missing_steward'] ?></span>
                </div>
                <div class="card-body">
                    <?php if (empty($missingSteward)) : ?>
                        <p class="text-success-emphasis mb-0"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>Every active course has a steward.</p>
                    <?php else : ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($missingSteward as $c) : ?>
                        <a href="<?= $h($courseUrl($c['course_id'])) ?>" class="list-group-item list-group-item-action px-0 d-flex justify-content-between align-items-center">
                            <span class="text-truncate me-2"><?= $h($c['course_name'] ?: $c['course_id']) ?></span>
                            <span class="badge bg-danger-subtle text-danger-emphasis text-nowrap">no steward</span>
                        </a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Without repo -->
        <div class="col-xl-4" id="without-repo">
            <div class="card h-100">
                <div class="card-header">
                    <i class="bi bi-github me-1" aria-hidden="true"></i>Courses without a GitHub repo
                    <span class="badge bg-warning-subtle text-warning-emphasis ms-1"><?= (int)$stats['without_repo'] ?></span>
                </div>
                <div class="card-body">
                    <?php if (empty($withoutRepo)) : ?>
                        <p class="text-success-emphasis mb-0"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>Every active course has a repo.</p>
                    <?php else : ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($withoutRepo as $c) : ?>
                        <a href="<?= $h($courseUrl($c['course_id'])) ?>" class="list-group-item list-group-item-action px-0 d-flex justify-content-between align-items-center">
                            <span class="text-truncate me-2"><?= $h($c['course_name'] ?: $c['course_id']) ?></span>
                            <?php if (!empty($c['course_model']) && $c['course_model'] !== 'catalog') : ?>
                            <span class="badge bg-secondary-subtle text-body-emphasis text-nowrap"><?= $h($c['course_model']) ?></span>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Missing description -->
        <div class="col-xl-4">
            <div class="card h-100">
                <div class="card-header">
                    <i class="bi bi-card-text me-1" aria-hidden="true"></i>Courses without a description
                    <span class="badge bg-secondary-subtle text-body-emphasis ms-1"><?= count($missingDescription) ?></span>
                </div>
                <div class="card-body">
                    <?php if (empty($missingDescription)) : ?>
                        <p class="text-success-emphasis mb-0"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>All active courses describe themselves.</p>
                    <?php else : ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($missingDescription as $c) : ?>
                        <a href="<?= $h($editUrl($c['course_id'])) ?>" class="list-group-item list-group-item-action px-0 text-truncate"><?= $h($c['course_name'] ?: $c['course_id']) ?></a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Stale courses -->
        <div class="col-xl-4">
            <div class="card h-100">
                <div class="card-header">
                    <i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>Overdue for review
                    <span class="badge bg-secondary-subtle text-body-emphasis ms-1"><?= count($staleCourses) ?></span>
                    <div class="small fw-normal text-body-secondary mt-1">Active, not edited in 12+ months</div>
                </div>
                <div class="card-body">
                    <?php if (empty($staleCourses)) : ?>
                        <p class="text-success-emphasis mb-0"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>Nothing is stale right now.</p>
                    <?php else : ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($staleCourses as $c) : ?>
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

    <!-- ===================== REQUESTS & REVIEWS ===================== -->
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
</div>

<?php require_once 'includes/footer.php'; ?>
