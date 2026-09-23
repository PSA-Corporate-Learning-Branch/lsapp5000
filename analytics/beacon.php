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

$siteKeyInput = trim((string)($_GET['site'] ?? ''));
$siteKeyValid = $siteKeyInput !== '' && preg_match('/^[A-Za-z0-9._:-]{1,80}$/', $siteKeyInput) === 1;
$snippet = analyticsBeaconSnippet($siteKeyValid ? $siteKeyInput : 'SITE-KEY');
$sites = analyticsBeaconSites($aDb, $range['from'], $range['to']);
$courseNames = analyticsCourseNames($db, array_column($sites, 'course_id'));

$page_title = 'Analytics — Beacon';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <?php analyticsRenderSidebar($base, 'beacon', $state, $status, $base . '/analytics/beacon.php'); ?>

        <div class="col p-4">
            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                <h1 class="h3 mb-1">Beacon (drop-in tracking)</h1>
                <p class="text-body-secondary mb-0">
                    Content served from Kepler is counted from the access logs with nothing added to it. For content hosted elsewhere,
                    a drop-in reports each page view to the public collector — a write-nothing
                    pixel whose access-log line becomes the hit, so beacon traffic gets exactly the same filtering, attribution and privacy treatment.
                </p>
            </div>
            <div class="card border-top-0 rounded-top-0 mb-3">
                <div class="card-body">
                    <?php if ($snippet === null) : ?>
                    <p class="mb-0">Drop-in tracking is not configured. An administrator must set the public beacon URL before snippets can be generated.</p>
                    <?php else : ?>
                    <h2 class="h6">Get a snippet</h2>
                    <form method="get" action="beacon.php" class="row g-2 align-items-end mb-3">
                        <input type="hidden" name="range" value="<?= htmlspecialchars($range['preset']) ?>">
                        <div class="col-md-4">
                            <label for="b-site" class="form-label small mb-1">Site key</label>
                            <input type="text" id="b-site" name="site" class="form-control form-control-sm" value="<?= htmlspecialchars($siteKeyInput) ?>" placeholder="a course id, or a short name for a non-course site" pattern="[A-Za-z0-9._:-]{1,80}">
                            <div class="form-text">Use the <strong>course id</strong> so hits count on that course's Front-end Stats tab (every course accepts its own id automatically). Other keys must first be registered as course attribution rules.</div>
                        </div>
                        <div class="col-md-3">
                            <button type="submit" class="btn btn-sm btn-primary">Generate</button>
                        </div>
                    </form>
                        <?php if ($siteKeyInput !== '' && !$siteKeyValid) : ?>
                    <div class="alert alert-warning small py-2">Site keys may contain letters, digits, dots, dashes, underscores and colons (max 80).</div>
                        <?php endif; ?>
                    <p class="small text-body-secondary mb-1">Paste before <code>&lt;/body&gt;</code> on every page to track<?= $siteKeyValid ? '' : ' (replace <code>SITE-KEY</code>)' ?>:</p>
                    <pre class="bg-body-tertiary border rounded p-2 small mb-2" style="white-space: pre-wrap; word-break: break-all;"><code><?= htmlspecialchars($snippet['script']) ?>
                        <?= htmlspecialchars($snippet['noscript']) ?></code></pre>
                    <p class="small text-body-secondary">External access is counted by course. The referring hostname is collected when available; page URLs, titles, referrer paths and query strings are not sent. Only registered site keys are accepted.</p>
                    <ul class="small text-body-secondary mb-0">
                        <li>Public beacon views are anonymous: they do not identify learners or supply ministry participation. Both the script and collector must be publicly accessible without a login prompt.</li>
                        <li>The host page's Content-Security-Policy must allow <code>script-src</code> and <code>img-src</code> for <code><?= htmlspecialchars(parse_url($snippet['script_url'], PHP_URL_HOST) ?: 'this host') ?></code>.</li>
                        <li>Beacon hits appear here and on the course tab a few minutes after the next ingest.</li>
                    </ul>
                    <?php endif; ?>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-12">
                    <div class="card h-100">
                        <div class="card-header">Site keys seen — <?= htmlspecialchars($range['label']) ?></div>
                        <?php if ($sites === []) : ?>
                        <div class="card-body text-body-secondary">No beacon traffic in this range.</div>
                        <?php else : ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0" data-sortable>
                                <thead><tr><th scope="col" data-sort-key="key">Site key</th><th scope="col">Counts on</th><th scope="col" class="text-end" data-sort-key="hits">Hits</th><th scope="col" class="text-end" data-sort-key="visitors">Visitors</th><th scope="col" class="text-end" data-sort-key="last">Last hit</th></tr></thead>
                                <tbody>
                                <?php foreach ($sites as $s) : ?>
                                    <tr>
                                        <td><code><?= $s['site_key'] !== null ? htmlspecialchars($s['site_key']) : '<span class="text-body-secondary">(none)</span>' ?></code></td>
                                        <td><?php if ($s['course_id']) :
                                            ?><a href="<?= $base ?>/course.php?id=<?= htmlspecialchars(urlencode($s['course_id'])) ?>&tab=stats"><?= htmlspecialchars($courseNames[$s['course_id']] ?? $s['course_id']) ?></a><?php
                                            else :
                                                ?><span class="text-body-secondary">— (not a course)</span><?php
                                            endif; ?></td>
                                        <td class="text-end" data-sort-value="<?= htmlspecialchars((string)(int)$s['hits']) ?>"><?= htmlspecialchars(number_format((int)$s['hits'])) ?></td>
                                        <td class="text-end" data-sort-value="<?= htmlspecialchars((string)(int)$s['visitors']) ?>"><?= $s['visitors_known'] ? htmlspecialchars(number_format((int)$s['visitors'])) : 'Unavailable' ?></td>
                                        <td class="text-end text-nowrap" data-sort-value="<?= htmlspecialchars($s['last_hit']) ?>"><?= htmlspecialchars(date('j M', strtotime($s['last_hit']))) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
