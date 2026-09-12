<?php

/**
 * "Front-end Stats" tab body for course.php (#424).
 *
 * A function with explicit inputs rather than a scope-coupled partial, so
 * course.php stays a dispatcher and static analysis sees every variable.
 * Reads only the analytics database; the range comes from the query string
 * (range=30d|90d|365d|all|custom&from&to) so the no-JS GET form and the htmx
 * tab swap share one URL shape.
 */

require_once __DIR__ . '/analytics_db.php';
require_once __DIR__ . '/analytics_chart.php';
// analyticsVisitorsCell() lives here: the course tab renders the same three
// visitor states (exact / approximate / unknown) as the sub-app pages and must
// agree with them.
require_once __DIR__ . '/analytics_pages.php';

/**
 * @param array<string, mixed> $query  $_GET
 */
function analyticsRenderCourseTab(PDO $aDb, string $courseId, string $base, array $query, bool $canEditRules): void
{
    $range = analyticsRange((string)($query['range'] ?? '30d'), analyticsDateParam($query['from'] ?? null), analyticsDateParam($query['to'] ?? null));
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
    $rules = analyticsCourseRules($aDb, $courseId);
    $sources = analyticsLogSources();
    $status = analyticsSourceStatus($aDb, $sources);
    $anyEnabled = (bool)array_filter($status, fn($s) => $s['enabled']);
    $hostOptions = array_values(array_unique(array_filter(array_map(fn($s) => $s['host'], $sources))));
    $hasMinistries = (bool)array_filter($ministries, fn($m) => $m['ministry'] !== null);
    $pathRules = array_values(array_filter($rules, fn($r) => $r['host'] !== '*'));
    $keyRules = array_values(array_filter($rules, fn($r) => $r['host'] === '*'));
    $snippet = analyticsBeaconSnippet($courseId);
    $tabUrl = 'course.php?id=' . urlencode($courseId) . '&tab=stats';
    $rangeQs = '&range=' . urlencode($range['preset']) . ($range['preset'] === 'custom' ? '&from=' . urlencode($range['from']) . '&to=' . urlencode($range['to']) : '');
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h2 class="h5 mb-0">Front-end Stats<?= docInfoIcon('docs/guides/analytics.md', 'About front-end analytics') ?></h2>
        <form method="get" action="course.php" class="d-flex flex-wrap align-items-center gap-2"
              hx-get="course.php" hx-target="#course-main-tabs" hx-swap="outerHTML" hx-push-url="true" hx-trigger="change from:#stats-range, submit">
            <input type="hidden" name="id" value="<?= htmlspecialchars($courseId) ?>">
            <input type="hidden" name="tab" value="stats">
            <label for="stats-range" class="visually-hidden">Date range</label>
            <select id="stats-range" name="range" class="form-select form-select-sm w-auto">
                <?php foreach (['30d' => 'Last 30 days', '90d' => 'Last 90 days', '365d' => 'Last 12 months', 'all' => 'All time', 'custom' => 'Custom…'] as $k => $label) : ?>
                <option value="<?= $k ?>" <?= $range['preset'] === $k ? 'selected' : '' ?>><?= $label ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($range['preset'] === 'custom') : ?>
            <label for="stats-from" class="visually-hidden">From</label>
            <input type="date" id="stats-from" name="from" value="<?= htmlspecialchars($range['from']) ?>" class="form-control form-control-sm w-auto">
            <label for="stats-to" class="visually-hidden">To</label>
            <input type="date" id="stats-to" name="to" value="<?= htmlspecialchars($range['to']) ?>" class="form-control form-control-sm w-auto">
            <?php endif; ?>
            <button type="submit" class="btn btn-sm btn-outline-secondary">Apply</button>
        </form>
    </div>

    <?php if (!$anyEnabled) : ?>
    <div class="alert alert-info">
        <strong>Analytics is not collecting yet.</strong> No IIS log source is configured
        (<code>ANALYTICS_LOG_SOURCES</code> in <code>config.local.php</code>). Once it is, this tab shows traffic to this
        course's content: hits and unique visitors over time, the pages within the course, referrers, and ministry participation.
    </div>
    <?php endif; ?>

    <?php if ($pathRules === []) : ?>
    <div class="alert alert-warning">
        <strong>No content is attributed to this course yet.</strong>
        Traffic is tied to a course by folder or individual file rules. Rules are derived automatically from the course's
        Production/NIK path links, <em>Live path</em>, legacy content folder, and published course site — this course has none
        that point at a host we log<?= $canEditRules ? ', so add one below (any folder or file on ' . htmlspecialchars(implode(' or ', $hostOptions) ?: 'a logged host') . ')' : '' ?>.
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
                <div class="fs-4 fw-semibold"><?= number_format($summary['download_hits']) ?></div>
                <div class="text-body-secondary small">PDF, Office, media</div>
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
                <div class="card-body text-body-secondary">No hits in this range.</div>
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
                                    <?php if (count($hostOptions) > 1) :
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

    <div class="card mt-3">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span>Where this traffic is counted from</span>
            <a href="<?= $base ?>/analytics/attribution.php?course_id=<?= urlencode($courseId) ?>" class="small">All rules</a>
        </div>
        <div class="card-body">
            <p class="text-body-secondary small mb-2">
                Add as many folders or individual files as this course needs, including locations on different hosts.
                File rules match exactly; folder rules include their contents. Exact files take priority, then the longest folder match wins. Auto rules come from the course record and refresh on every ingest; manual rules are kept as-is.
            </p>
            <?php if ($rules !== []) : ?>
            <ul class="list-unstyled mb-3">
                <?php foreach ($rules as $rule) : ?>
                <li class="d-flex align-items-center gap-2 py-1 border-bottom">
                    <?php if ($rule['host'] === '*') : ?>
                    <code class="text-break">beacon data-site="<?= htmlspecialchars($rule['path_prefix']) ?>"</code>
                    <?php else : ?>
                    <code class="text-break">https://<?= htmlspecialchars($rule['host'] . $rule['path_prefix']) ?></code>
                    <?php endif; ?>
                    <?php if ($rule['host'] !== '*') : ?>
                    <span class="badge bg-light text-dark"><?= $rule['match_type'] === 'exact' ? 'File only' : 'Folder and contents' ?></span>
                    <?php endif; ?>
                    <span class="badge <?= $rule['origin'] === 'manual' ? 'bg-primary-subtle text-primary-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' ?>"><?= htmlspecialchars($rule['origin']) ?></span>
                    <?php if ($canEditRules && $rule['origin'] === 'manual') : ?>
                    <form method="post" action="<?= $base ?>/analytics/course-paths.php" class="ms-auto">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= (int)$rule['id'] ?>">
                        <input type="hidden" name="course_id" value="<?= htmlspecialchars($courseId) ?>">
                        <input type="hidden" name="return" value="<?= htmlspecialchars($tabUrl . $rangeQs) ?>">
                        <button type="submit" class="btn btn-sm btn-link text-danger p-0" aria-label="Remove rule <?= htmlspecialchars($rule['host'] . $rule['path_prefix']) ?>">Remove</button>
                    </form>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
            <?php if ($canEditRules && $hostOptions !== []) : ?>
            <form method="post" action="<?= $base ?>/analytics/course-paths.php" class="row g-2 align-items-end">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="course_id" value="<?= htmlspecialchars($courseId) ?>">
                <input type="hidden" name="return" value="<?= htmlspecialchars($tabUrl . $rangeQs) ?>">
                <div class="col-sm-4">
                    <label for="rule-host" class="form-label small mb-1">Host</label>
                    <select id="rule-host" name="host" class="form-select form-select-sm">
                        <?php foreach ($hostOptions as $h) : ?>
                        <option value="<?= htmlspecialchars($h) ?>"><?= htmlspecialchars($h) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-6">
                    <label for="rule-match" class="form-label small mb-1">Include</label>
                    <select id="rule-match" name="match_type" class="form-select form-select-sm mb-2">
                        <option value="prefix">Folder and contents</option>
                        <option value="exact">File only</option>
                    </select>
                    <label for="rule-prefix" class="form-label small mb-1">Folder or file path</label>
                    <input type="text" id="rule-prefix" name="prefix" class="form-control form-control-sm" placeholder="/learning/course/ or /resources/guide.pdf" required>
                </div>
                <div class="col-sm-2">
                    <button type="submit" class="btn btn-sm btn-outline-primary w-100">Add rule</button>
                </div>
            </form>
            <p class="small text-body-secondary mt-2 mb-0">A file rule does not narrow other folder rules for this course. Default pages such as index.html share their counts with the folder URL; query strings are ignored.</p>
            <?php endif; ?>
        </div>
    </div>

    <div class="card mt-3">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span>Content hosted elsewhere? Drop-in tracking</span>
            <a href="<?= $base ?>/analytics/beacon.php" class="small">Beacon traffic</a>
        </div>
        <div class="card-body">
            <p class="small text-body-secondary mb-2">
                Pages served from Kepler are counted automatically from the access logs. For this course's content on another host
                (LearningHUB, GitHub Pages, another gov site), paste this before <code>&lt;/body&gt;</code> — hits arrive tagged with this
                course's id and count here<?= $keyRules === [] ? ' once the next ingest registers the key' : '' ?>. On-network visitors are
                identified the same way as intranet traffic; off-network the request fails silently and nothing is counted.
                External reporting is course-level only: page URLs, titles and referrers are not collected.
            </p>
            <pre class="bg-body-tertiary border rounded p-2 small mb-2" style="white-space: pre-wrap; word-break: break-all;"><code><?= htmlspecialchars($snippet['script']) ?>
    <?= htmlspecialchars($snippet['noscript']) ?></code></pre>
            <p class="small text-body-secondary mb-0">The host page's Content-Security-Policy must allow <code>script-src</code> and <code>img-src</code> for <code><?= htmlspecialchars(parse_url($snippet['script_url'], PHP_URL_HOST) ?: 'this host') ?></code>.</p>
        </div>
    </div>
    <?php
}
