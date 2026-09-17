<?php

/**
 * Course-scoped traffic report shared by LSApp and LearningHUB.
 * Callers must authorize access to the course before opening the analytics DB.
 * Collection settings, attribution controls and tracking snippets belong to LSApp.
 */

require_once __DIR__ . '/analytics_pages.php';

/**
 * @param array{from: string, to: string, preset: string, label: string} $range
 */
function analyticsRenderCourseReport(PDO $aDb, string $courseId, array $range): void
{
    $settings = analyticsLoadSettings();
    $identifiableFrom = analyticsIdentifiableFrom(null, $settings['horizon_days']);
    $summary = analyticsCourseSummary($aDb, $courseId, $range['from'], $range['to'], $identifiableFrom);
    $daily = analyticsCourseDaily($aDb, $courseId, $range['from'], $range['to'], $identifiableFrom);
    $series = analyticsBucketSeries($daily, analyticsMonthUniques($aDb, 'course', $courseId, $range['from'], $range['to']));
    $topPages = analyticsCourseTopPages($aDb, $courseId, $range['from'], $range['to'], 25, $identifiableFrom);
    $referrers = analyticsCourseReferrers($aDb, $courseId, $range['from'], $range['to'], 10);
    $ministries = analyticsCourseMinistries($aDb, $courseId, $range['from'], $range['to'], 20, $identifiableFrom);
    $approxNote = 'Unique visitors before ' . date('j M Y', strtotime($identifiableFrom)) . ' are counted per period from frozen rollups (visitor keys are removed after '
        . $settings['horizon_days'] . ' days), so people who return across periods count more than once — read ≈ figures as an upper bound.';
    $pageHosts = array_unique(array_column($topPages, 'host'));
    $hasMinistries = (bool)array_filter($ministries, fn($m) => $m['ministry'] !== null);
    $beaconQuery = $aDb->prepare("SELECT 1 FROM hits WHERE course_id = ? AND via = 'beacon' LIMIT 1");
    $beaconQuery->execute([$courseId]);
    $hasBeacon = (bool)$beaconQuery->fetchColumn();
    $downloadsUnavailable = $hasBeacon && $topPages === [] && $summary['download_hits'] === 0;
    ?>
    <?php if ($hasBeacon) : ?>
    <div class="alert alert-info">
        <strong>This course uses beacon tracking.</strong>
        Beacon views contribute to the totals, traffic chart and ministry participation.
        Individual page addresses, downloads and referrers are not collected by the beacon;
        those details below are available only for content measured through access logs.
    </div>
    <?php endif; ?>
    <?php if ($summary['hits'] === 0) : ?>
    <div class="alert alert-info">
        <strong>No recorded traffic in this date range.</strong>
        Activity appears after content is linked to this course and its traffic is processed. Try a longer date range to see earlier activity.
    </div>
    <?php endif; ?>

    <div class="row g-3 mb-3">
        <div class="col-6 col-md-3">
            <div class="card h-100"><div class="card-body py-2">
                <div class="text-body-secondary small">Page hits</div>
                <div class="fs-4 fw-semibold"><?= number_format($summary['page_hits']) ?></div>
            </div></div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card h-100"><div class="card-body py-2">
                <div class="text-body-secondary small">Downloads</div>
                <div class="fs-4 fw-semibold"><?= $downloadsUnavailable ? '&mdash;' : number_format($summary['download_hits']) ?></div>
                <div class="text-body-secondary small"><?= $hasBeacon ? ($downloadsUnavailable ? 'Not measured by the beacon' : 'Access-log downloads only') : 'PDF, Office, media' ?></div>
            </div></div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card h-100"><div class="card-body py-2">
                <div class="text-body-secondary small">Unique visitors</div>
                <div class="fs-4 fw-semibold"><?= analyticsVisitorsCell($summary, $approxNote) ?></div>
                <?php if ($summary['visitors_approx']) : ?>
                <div class="text-body-secondary small">approximate beyond <?= htmlspecialchars(date('j M', strtotime($identifiableFrom))) ?></div>
                <?php elseif ($summary['anonymous_hits'] > 0) : ?>
                <div class="text-body-secondary small">+ <?= number_format($summary['anonymous_hits']) ?> anonymous hit<?= $summary['anonymous_hits'] === 1 ? '' : 's' ?></div>
                <?php endif; ?>
            </div></div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card h-100"><div class="card-body py-2">
                <div class="text-body-secondary small">Active days</div>
                <div class="fs-4 fw-semibold"><?= number_format($summary['active_days']) ?></div>
                <?php if ($summary['last_hit']) : ?>
                <div class="text-body-secondary small">last <?= htmlspecialchars(date('j M Y', strtotime($summary['last_hit']))) ?></div>
                <?php endif; ?>
            </div></div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span>Traffic — <?= htmlspecialchars($range['label']) ?></span>
            <span class="text-body-secondary small"><?= number_format($summary['hits']) ?> hits</span>
        </div>
        <div class="card-body">
            <?php analyticsRenderChart($series['labels'], $series['hits'], $series['visitors'], $series['unit'], 'course traffic'); ?>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-7">
            <div class="card h-100">
                <div class="card-header">Pages in this course</div>
                <?php if ($topPages === []) : ?>
                <div class="card-body text-body-secondary">
                    <?= $hasBeacon ? 'Beacon views are reported at course level, so there is no page breakdown for those views.' : 'No hits in this range.' ?>
                </div>
                <?php else : ?>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0" data-sortable>
                        <thead>
                            <tr>
                                <th scope="col" data-sort-key="path">Page</th>
                                <th scope="col" class="text-end" data-sort-key="hits">Hits</th>
                                <th scope="col" class="text-end" data-sort-key="visitors">Visitors</th>
                                <th scope="col" class="text-end" data-sort-key="last">Last hit</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($topPages as $p) : ?>
                            <tr>
                                <td class="text-break">
                                    <a href="https://<?= htmlspecialchars($p['host'] . $p['path']) ?>" target="_blank" rel="noopener" class="text-decoration-none">
                                        <?= htmlspecialchars($p['path']) ?><i class="bi bi-box-arrow-up-right ms-1 small opacity-50" aria-hidden="true"></i>
                                    </a>
                                    <?php if ($p['hit_type'] === 'download') :
                                        ?><span class="badge bg-secondary-subtle text-secondary-emphasis ms-1">download</span><?php
                                    endif; ?>
                                    <?php if (count($pageHosts) > 1) :
                                        ?><div class="text-body-secondary small"><?= htmlspecialchars($p['host']) ?></div><?php
                                    endif; ?>
                                </td>
                                <td class="text-end" data-sort-value="<?= $p['hits'] ?>"><?= number_format($p['hits']) ?></td>
                                <td class="text-end" data-sort-value="<?= $p['visitors'] ?>"><?= analyticsVisitorsCell($p, $approxNote) ?></td>
                                <td class="text-end text-nowrap" data-sort-value="<?= htmlspecialchars($p['last_hit']) ?>"><?= htmlspecialchars(date('j M', strtotime($p['last_hit']))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="card mb-3">
                <div class="card-header">Ministries</div>
                <?php if (!$hasMinistries) : ?>
                <div class="card-body text-body-secondary small">
                    <?php if ($summary['visitors'] > 0) : ?>
                    Ministry participation appears here once visitors have been matched to the demographic directory
                    (this happens in the background after their first visit; the identifier is discarded once matched).
                    <?php else : ?>
                    Ministry participation appears here for authenticated (IDIR) visitors.
                    <?php endif; ?>
                </div>
                <?php else : ?>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th scope="col">Ministry</th><th scope="col" class="text-end">Visitors</th><th scope="col" class="text-end">Hits</th></tr></thead>
                        <tbody>
                        <?php foreach ($ministries as $m) : ?>
                            <tr>
                                <td><?= $m['ministry'] !== null ? htmlspecialchars($m['ministry']) : '<span class="text-body-secondary">Unknown / not yet matched</span>' ?></td>
                                <td class="text-end"><?= analyticsVisitorsCell($m, $approxNote) ?></td>
                                <td class="text-end"><?= number_format($m['hits']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                    <?php if (!empty($ministries[0]['visitors_approx'])) : ?>
                <div class="card-footer small text-body-secondary">≈ visitors per ministry for this course are counted within the last <?= (int)$settings['horizon_days'] ?> days only.</div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <div class="card">
                <div class="card-header">Referrers</div>
                <?php if ($referrers === []) : ?>
                <div class="card-body text-body-secondary small">No referrer information in this range.</div>
                <?php else : ?>
                <ul class="list-group list-group-flush small">
                    <?php foreach ($referrers as $r) : ?>
                    <li class="list-group-item d-flex justify-content-between gap-2">
                        <span class="text-break"><?= htmlspecialchars($r['referrer_host'] . ($r['referrer_path'] ?? '')) ?></span>
                        <span class="text-nowrap"><?= number_format($r['hits']) ?></span>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php
}
