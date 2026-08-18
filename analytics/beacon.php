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
// Hold only a validated http(s) URL. This value is echoed back into the form
// and pasted into the snippet the operator copies, so raw request text should
// never reach either: an unusable value is dropped rather than reflected.
$fallbackRaw = trim((string)($_GET['fallback'] ?? ''));
$fallback = $fallbackRaw !== '' ? (validateUrl($fallbackRaw) ?? '') : '';
$snippet = analyticsBeaconSnippet($siteKeyValid ? $siteKeyInput : 'SITE-KEY', $fallback !== '' ? $fallback : null);
$sites = analyticsBeaconSites($aDb, $range['from'], $range['to']);
$hosts = analyticsBeaconHosts($aDb, $range['from'], $range['to']);
$courseNames = analyticsCourseNames($db, array_column($sites, 'course_id'));
$publicHost = null;
// Read the source registry directly rather than through $state: the hosts are
// configuration, not page state, and taking them off a $_GET-derived array
// makes them look request-influenced to a reader and to the taint scanners.
foreach (analyticsLogSources() as $s) {
    if (empty($s['authenticated']) && $s['host'] !== '') {
        $publicHost = $s['host'];
        break;
    }
}

// Display-only example of the public collector URL, shown as the field's
// placeholder. Built from the CONFIGURED public host — never from the request —
// and validated as a whole, so what reaches the page can only be a well-formed
// http(s) URL. The server never fetches this; it is a hint for the operator.
$collectorExample = 'https://public-host' . $base . '/analytics/collect.php';
if ($publicHost !== null && $publicHost !== '') {
    $candidate = validateUrl('https://' . $publicHost . $base . '/analytics/collect.php');
    if ($candidate !== null) {
        $collectorExample = $candidate;
    }
}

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
                    a one-line drop-in reports each page view to <code><?= htmlspecialchars($snippet['collect_url']) ?></code> — a write-nothing
                    pixel whose access-log line becomes the hit, so beacon traffic gets exactly the same filtering, attribution and privacy treatment.
                </p>
            </div>
            <div class="card border-top-0 rounded-top-0 mb-3">
                <div class="card-body">
                    <h2 class="h6">Get a snippet</h2>
                    <form method="get" action="beacon.php" class="row g-2 align-items-end mb-3">
                        <input type="hidden" name="range" value="<?= htmlspecialchars($range['preset']) ?>">
                        <div class="col-md-4">
                            <label for="b-site" class="form-label small mb-1">Site key</label>
                            <input type="text" id="b-site" name="site" class="form-control form-control-sm" value="<?= htmlspecialchars($siteKeyInput) ?>" placeholder="a course id, or a short name for a non-course site" pattern="[A-Za-z0-9._:-]{1,80}">
                            <div class="form-text">Use the <strong>course id</strong> so hits count on that course's Front-end Stats tab (every course accepts its own id automatically). Any other key just labels the traffic here.</div>
                        </div>
                        <div class="col-md-5">
                            <label for="b-fallback" class="form-label small mb-1">Optional public fallback collector</label>
                            <input type="url" id="b-fallback" name="fallback" class="form-control form-control-sm" value="<?= htmlspecialchars($fallback) ?>" placeholder="<?= htmlspecialchars($collectorExample) ?>">
                            <div class="form-text">Retried anonymously when the intranet collector is unreachable (learner off-network). Needs the collector junctioned onto the public host.</div>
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
                    <ul class="small text-body-secondary mb-0">
                        <li>The script sends the page URL, referrer and title as an image request; on-network visitors are identified by IIS exactly like intranet traffic (the IDIR never reaches the page or the script).</li>
                        <li>The host page's Content-Security-Policy must allow <code>script-src</code> and <code>img-src</code> for <code><?= htmlspecialchars(parse_url($snippet['script_url'], PHP_URL_HOST) ?: 'this host') ?></code>.</li>
                        <li>Beacon hits appear here and on the course tab a few minutes after the next ingest.</li>
                    </ul>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-lg-7">
                    <div class="card h-100">
                        <div class="card-header">Site keys seen — <?= htmlspecialchars($range['label']) ?></div>
                        <?php if ($sites === []) : ?>
                        <div class="card-body text-body-secondary">No beacon traffic in this range.</div>
                        <?php else : ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0" data-sortable>
                                <thead><tr><th scope="col" data-sort-key="key">Site key</th><th scope="col">Counts on</th><th scope="col" class="text-end" data-sort-key="hits">Hits</th><th scope="col" class="text-end" data-sort-key="visitors">Visitors</th><th scope="col" class="text-end" data-sort-key="hosts">Hosts</th><th scope="col" class="text-end" data-sort-key="last">Last hit</th></tr></thead>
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
                                        <td class="text-end" data-sort-value="<?= htmlspecialchars((string)(int)$s['visitors']) ?>"><?= htmlspecialchars(number_format((int)$s['visitors'])) ?></td>
                                        <td class="text-end" data-sort-value="<?= htmlspecialchars((string)(int)$s['hosts']) ?>"><?= htmlspecialchars(number_format((int)$s['hosts'])) ?></td>
                                        <td class="text-end text-nowrap" data-sort-value="<?= htmlspecialchars($s['last_hit']) ?>"><?= htmlspecialchars(date('j M', strtotime($s['last_hit']))) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="col-lg-5">
                    <div class="card h-100">
                        <div class="card-header">Hosts reporting</div>
                        <?php if ($hosts === []) : ?>
                        <div class="card-body text-body-secondary">—</div>
                        <?php else : ?>
                        <div class="table-responsive">
                            <table class="table table-sm mb-0">
                                <thead><tr><th scope="col">Host</th><th scope="col" class="text-end">Hits</th><th scope="col" class="text-end">Pages</th></tr></thead>
                                <tbody>
                                <?php foreach ($hosts as $h) : ?>
                                    <tr><td class="text-break"><?= htmlspecialchars($h['host']) ?></td><td class="text-end"><?= htmlspecialchars(number_format((int)$h['hits'])) ?></td><td class="text-end"><?= htmlspecialchars(number_format((int)$h['pages'])) ?></td></tr>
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
