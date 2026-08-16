<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/analytics_pages.php';

requireAuth();

$base = APP_BASE_PATH;
$aDb = getAnalyticsDb();
$state = analyticsPageState($_GET);
$range = $state['range'];
$status = analyticsSourceStatus($aDb, $state['sources']);
$anyEnabled = (bool)array_filter($status, fn($s) => $s['enabled']);

$idf = $state['identifiable_from'];
$totals = analyticsOverviewTotals($aDb, $range['from'], $range['to'], $idf);
$daily = analyticsOverviewDaily($aDb, $range['from'], $range['to'], $state['source'] !== '' ? $state['source'] : null, $idf);
$series = analyticsBucketSeries($daily, $state['source'] !== ''
    ? analyticsMonthUniques($aDb, 'source', $state['source'], $range['from'], $range['to'])
    : analyticsMonthUniques($aDb, 'site', '', $range['from'], $range['to']));
$topCourses = analyticsTopCourses($aDb, $range['from'], $range['to'], 15, $idf);
$courseNames = analyticsCourseNames($db, array_column($topCourses, 'course_id'));
$topPages = analyticsTopPages($aDb, $range['from'], $range['to'], ['source' => $state['source']], 'hits', 'desc', 10, 0, $idf);
$pageCourseNames = analyticsCourseNames($db, array_column($topPages['rows'], 'course_id'));
$clients = analyticsClientBreakdown($aDb, $range['from'], $range['to'], $state['source'] !== '' ? $state['source'] : null);

$shown = $state['source'] !== '' ? ($totals['by_source'][$state['source']] ?? ['hits' => 0, 'page_hits' => 0, 'download_hits' => 0, 'visitors' => 0, 'visitors_approx' => false, 'unattributed' => 0, 'courses' => 0]) : $totals['total'];

$page_title = 'Analytics';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <?php analyticsRenderSidebar($base, 'index', $state, $status, $base . '/analytics/index.php'); ?>

        <div class="col p-4">
            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                <h1 class="h3 mb-1">Front-end Analytics<?= docInfoIcon('docs/guides/analytics.md', 'About front-end analytics') ?></h1>
                <p class="text-body-secondary mb-0">Traffic to the learning content we serve — <?= htmlspecialchars($range['label']) ?><?= $state['source'] !== '' ? ', ' . htmlspecialchars($state['sources'][$state['source']]['label']) : '' ?>.</p>
            </div>
            <div class="card border-top-0 rounded-top-0 mb-3">
                <div class="card-body">
                    <?php if (!$anyEnabled) : ?>
                    <div class="alert alert-info mb-3">
                        <strong>Not collecting yet.</strong> Set <code>ANALYTICS_LOG_SOURCES</code> in <code>config.local.php</code>
                        (a <code>log_dir</code> per IIS site) and run <code>php tools/migrate_analytics.php</code>. The <code>analytics_ingest</code>
                        scheduled task then tails the logs every 5 minutes.
                    </div>
                    <?php endif; ?>

                    <div class="row g-3 mb-3">
                        <div class="col-6 col-lg-2"><div class="card h-100"><div class="card-body py-2">
                            <div class="text-body-secondary small">Hits</div>
                            <div class="fs-4 fw-semibold"><?= number_format($shown['hits']) ?></div>
                        </div></div></div>
                        <div class="col-6 col-lg-2"><div class="card h-100"><div class="card-body py-2">
                            <div class="text-body-secondary small">Page views</div>
                            <div class="fs-4 fw-semibold"><?= number_format($shown['page_hits']) ?></div>
                        </div></div></div>
                        <div class="col-6 col-lg-2"><div class="card h-100"><div class="card-body py-2">
                            <div class="text-body-secondary small">Downloads</div>
                            <div class="fs-4 fw-semibold"><?= number_format($shown['download_hits']) ?></div>
                        </div></div></div>
                        <div class="col-6 col-lg-2"><div class="card h-100"><div class="card-body py-2">
                            <div class="text-body-secondary small">Unique visitors</div>
                            <div class="fs-4 fw-semibold"><?= analyticsApproxMark((bool)$shown['visitors_approx'], $state['approx_note']) ?><?= number_format((int)$shown['visitors']) ?></div>
                        </div></div></div>
                        <div class="col-6 col-lg-2"><div class="card h-100"><div class="card-body py-2">
                            <div class="text-body-secondary small">Courses with traffic</div>
                            <div class="fs-4 fw-semibold"><?= number_format($shown['courses']) ?></div>
                        </div></div></div>
                        <div class="col-6 col-lg-2"><div class="card h-100"><div class="card-body py-2">
                            <div class="text-body-secondary small">Unattributed</div>
                            <div class="fs-4 fw-semibold"><?= $shown['hits'] > 0 ? round(100 * $shown['unattributed'] / $shown['hits']) . '%' : '—' ?></div>
                            <div class="text-body-secondary small"><a href="unattributed.php?<?= htmlspecialchars(analyticsQs($state)) ?>">review</a></div>
                        </div></div></div>
                    </div>

                    <?php analyticsRenderChart($series['labels'], $series['hits'], $series['visitors'], $series['unit'], 'site-wide traffic'); ?>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-lg-6">
                    <div class="card h-100">
                        <div class="card-header">Top courses</div>
                        <?php if ($topCourses === []) : ?>
                        <div class="card-body text-body-secondary">No attributed traffic in this range.</div>
                        <?php else : ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0">
                                <thead><tr><th scope="col">Course</th><th scope="col" class="text-end">Hits</th><th scope="col" class="text-end">Visitors</th><th scope="col" class="text-end">Pages</th></tr></thead>
                                <tbody>
                                <?php foreach ($topCourses as $c) : ?>
                                    <tr>
                                        <td><a href="<?= $base ?>/course.php?id=<?= urlencode($c['course_id']) ?>&tab=stats&<?= htmlspecialchars(analyticsQs($state, ['source' => null])) ?>"><?= htmlspecialchars($courseNames[$c['course_id']] ?? $c['course_id']) ?></a></td>
                                        <td class="text-end"><?= number_format($c['hits']) ?></td>
                                        <td class="text-end"><?= $c['visitors_approx'] ? '≈' : '' ?><?= number_format($c['visitors']) ?></td>
                                        <td class="text-end"><?= number_format($c['pages']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="card h-100">
                        <div class="card-header d-flex justify-content-between">
                            <span>Top pages</span>
                            <a href="pages.php?<?= htmlspecialchars(analyticsQs($state)) ?>" class="small">All pages</a>
                        </div>
                        <?php if ($topPages['rows'] === []) : ?>
                        <div class="card-body text-body-secondary">No hits in this range.</div>
                        <?php else : ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0">
                                <thead><tr><th scope="col">Page</th><th scope="col" class="text-end">Hits</th><th scope="col" class="text-end">Visitors</th></tr></thead>
                                <tbody>
                                <?php foreach ($topPages['rows'] as $p) : ?>
                                    <tr>
                                        <td class="text-break">
                                            <span class="text-body-secondary small"><?= htmlspecialchars($p['host']) ?></span><br>
                                            <?= htmlspecialchars($p['path']) ?>
                                            <?php if ($p['course_id']) : ?>
                                            <div class="small"><a href="<?= $base ?>/course.php?id=<?= urlencode($p['course_id']) ?>&tab=stats"><?= htmlspecialchars($pageCourseNames[$p['course_id']] ?? $p['course_id']) ?></a></div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end"><?= number_format((int)$p['hits']) ?></td>
                                        <td class="text-end"><?= !empty($p['visitors_approx']) ? '≈' : '' ?><?= number_format((int)$p['visitors']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="row g-3 mt-0">
                <?php foreach (['browser' => 'Browsers', 'os' => 'Operating systems', 'device' => 'Devices'] as $k => $title) : ?>
                <div class="col-md-4">
                    <div class="card h-100">
                        <div class="card-header"><?= $title ?></div>
                        <?php if ($clients[$k] === []) : ?>
                        <div class="card-body text-body-secondary small">No data.</div>
                        <?php else :
                            $tot = array_sum(array_column($clients[$k], 'hits')); ?>
                        <table class="table table-sm mb-0">
                            <tbody>
                            <?php foreach ($clients[$k] as $row) : ?>
                                <tr>
                                    <td><?= htmlspecialchars(ucfirst($row['label'])) ?></td>
                                    <td class="text-end text-nowrap"><?= number_format($row['hits']) ?> <span class="text-body-secondary small">(<?= $tot > 0 ? round(100 * $row['hits'] / $tot) : 0 ?>%)</span></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <?php if (count($totals['by_source']) > 1 && $state['source'] === '') : ?>
            <div class="card mt-3">
                <div class="card-header">By source</div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th scope="col">Source</th><th scope="col" class="text-end">Hits</th><th scope="col" class="text-end">Page views</th><th scope="col" class="text-end">Downloads</th><th scope="col" class="text-end">Visitors</th><th scope="col" class="text-end">Unattributed</th></tr></thead>
                        <tbody>
                        <?php foreach ($totals['by_source'] as $key => $t) : ?>
                            <tr>
                                <td><a href="index.php?<?= htmlspecialchars(analyticsQs($state, ['source' => $key])) ?>"><?= htmlspecialchars($state['sources'][$key]['label'] ?? $key) ?></a></td>
                                <td class="text-end"><?= number_format($t['hits']) ?></td>
                                <td class="text-end"><?= number_format($t['page_hits']) ?></td>
                                <td class="text-end"><?= number_format($t['download_hits']) ?></td>
                                <td class="text-end"><?= !empty($t['visitors_approx']) ? '≈' : '' ?><?= number_format((int)$t['visitors']) ?></td>
                                <td class="text-end"><?= $t['hits'] > 0 ? round(100 * $t['unattributed'] / $t['hits']) . '%' : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
