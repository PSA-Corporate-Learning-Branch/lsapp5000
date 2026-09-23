<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/analytics_pages.php';
require_once __DIR__ . '/../includes/analytics_jobs_service.php';

requireAuth();

$base = APP_BASE_PATH;
$aDb = getAnalyticsDb();
$state = analyticsPageState($_GET);
$range = $state['range'];
$status = analyticsSourceStatus($aDb, $state['sources']);
$source = $state['source'] !== '' ? $state['source'] : null;

$rows = analyticsMinistries($aDb, $range['from'], $range['to'], $source, $state['identifiable_from'], 80);
$known = array_values(array_filter($rows, fn($r) => $r['ministry'] !== null));
$unknown = array_values(array_filter($rows, fn($r) => $r['ministry'] === null));
$totalVisitors = array_sum(array_column($known, 'visitors'));
$visitorsAvailable = !array_filter($known, fn($r) => !$r['visitors_known']);
$totalHits = array_sum(array_column($rows, 'hits'));
$anyApprox = (bool)array_filter($rows, fn($r) => $r['visitors_approx']);
$resolver = analyticsResolverStatus($aDb);
$authenticatedSources = array_filter($state['sources'], fn($s) => !empty($s['authenticated']) && $s['log_dir'] !== '');

$page_title = 'Analytics — Ministries';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <?php analyticsRenderSidebar($base, 'ministries', $state, $status, $base . '/analytics/ministries.php'); ?>

        <div class="col p-4">
            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                <h1 class="h3 mb-1">Ministry participation</h1>
                <p class="text-body-secondary mb-0">
                    Which ministries the visitors to our content come from — <?= htmlspecialchars($range['label']) ?><?= $source ? ', ' . htmlspecialchars($state['sources'][$source]['label']) : '' ?>.
                    Ministry is looked up once per visitor in the demographic directory; the identifier is discarded once matched.
                </p>
            </div>
            <div class="card border-top-0 rounded-top-0">
                <?php if ($authenticatedSources === []) : ?>
                <div class="card-body">
                    <div class="alert alert-info mb-0">No authenticated (IDIR) log source is configured, so visitors cannot be matched to a ministry.</div>
                </div>
                <?php elseif ($known === []) : ?>
                <div class="card-body text-body-secondary">
                    No matched visitors in this range yet.
                    <?php if ($resolver['pending'] > 0) : ?>
                        <?= number_format($resolver['pending']) ?> visitor<?= $resolver['pending'] === 1 ? ' is' : 's are' ?> waiting to be matched by the background resolver.
                    <?php elseif ($resolver['total'] === 0) : ?>
                    Matching starts once authenticated traffic has been ingested.
                    <?php endif; ?>
                </div>
                <?php else : ?>
                <div class="table-responsive">
                    <table class="table table-hover table-striped align-middle mb-0" data-sortable>
                        <thead>
                            <tr>
                                <th scope="col" data-sort-key="ministry">Ministry</th>
                                <th scope="col" class="text-end" data-sort-key="visitors">Visitors<?= $anyApprox ? ' ' . analyticsApproxMark(true, $state['approx_note']) : '' ?></th>
                                <th scope="col" class="text-end" data-sort-key="share">Share</th>
                                <th scope="col" class="text-end" data-sort-key="hits">Hits</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($known as $r) : ?>
                            <tr>
                                <td><?= htmlspecialchars($r['ministry']) ?></td>
                                <td class="text-end" data-sort-value="<?= $r['visitors'] ?>"><?= analyticsVisitorsCell($r, $state['approx_note']) ?></td>
                                <td class="text-end" data-sort-value="<?= $totalVisitors > 0 ? round(1000 * $r['visitors'] / $totalVisitors) : 0 ?>">
                                    <?php if (!$visitorsAvailable) : ?>
                                    <span class="text-body-secondary">Unavailable</span>
                                    <?php else : ?>
                                        <?php $pct = $totalVisitors > 0 ? 100 * $r['visitors'] / $totalVisitors : 0; ?>
                                    <div class="d-flex align-items-center justify-content-end gap-2">
                                        <div class="progress flex-grow-1" style="height: 6px; max-width: 120px;" role="progressbar" aria-label="<?= round($pct) ?>% of matched visitors" aria-valuenow="<?= round($pct) ?>" aria-valuemin="0" aria-valuemax="100">
                                            <div class="progress-bar" style="width: <?= round($pct) ?>%"></div>
                                        </div>
                                        <span class="text-nowrap"><?= number_format($pct, 1) ?>%</span>
                                    </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end" data-sort-value="<?= $r['hits'] ?>"><?= number_format($r['hits']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr class="table-light">
                                <th scope="row">Matched total</th>
                                <th class="text-end"><?= $visitorsAvailable ? ($anyApprox ? '≈' : '') . number_format($totalVisitors) : 'Unavailable' ?></th>
                                <th></th>
                                <th class="text-end"><?= number_format(array_sum(array_column($known, 'hits'))) ?></th>
                            </tr>
                            <?php foreach ($unknown as $u) : ?>
                            <tr>
                                <td class="text-body-secondary">Unknown — anonymous, not yet matched, or not in the directory</td>
                                <td class="text-end text-body-secondary"><?= analyticsVisitorsCell($u, $state['approx_note']) ?></td>
                                <td></td>
                                <td class="text-end text-body-secondary"><?= number_format($u['hits']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tfoot>
                    </table>
                </div>
                <div class="card-footer small text-body-secondary">
                    Share is of matched visitors. <?= number_format($totalHits) ?> hits in range;
                    resolver: <?= number_format($resolver['resolved']) ?> matched, <?= number_format($resolver['not_found']) ?> not in directory, <?= number_format($resolver['pending']) ?> pending.
                    <?php if ($anyApprox) :
                        ?><br><?= htmlspecialchars($state['approx_note']) ?><?php
                    endif; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
