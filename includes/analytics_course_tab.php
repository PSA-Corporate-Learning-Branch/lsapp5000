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

require_once __DIR__ . '/analytics_course_report.php';

/**
 * @param array<string, mixed> $query  $_GET
 */
function analyticsRenderCourseTab(PDO $aDb, string $courseId, string $base, array $query, bool $canEditRules): void
{
    $range = analyticsRange((string)($query['range'] ?? '30d'), analyticsDateParam($query['from'] ?? null), analyticsDateParam($query['to'] ?? null));
    $rules = analyticsCourseRules($aDb, $courseId);
    $sources = analyticsLogSources();
    $status = analyticsSourceStatus($aDb, $sources);
    $anyEnabled = (bool)array_filter($status, fn($s) => $s['enabled']);
    $hostOptions = array_values(array_unique(array_filter(array_map(fn($s) => $s['host'], $sources))));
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

    <?php if ($rules === []) : ?>
    <div class="alert alert-warning">
        <strong>No content is attributed to this course yet.</strong>
        Traffic is tied to a course by folder or individual file rules. Rules are derived automatically from the course's
        Production/NIK path links, <em>Live path</em>, legacy content folder, and published course site — this course has none
        that point at a host we log<?= $canEditRules ? ', so add one below (any folder or file on ' . htmlspecialchars(implode(' or ', $hostOptions) ?: 'a logged host') . ')' : '' ?>.
    </div>
    <?php endif; ?>

    <?php analyticsRenderCourseReport($aDb, $courseId, $range); ?>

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
            <?php if ($snippet === null) : ?>
            <p class="small text-body-secondary mb-0">Drop-in tracking is not configured. An administrator must set the public beacon URL before snippets can be generated.</p>
            <?php else : ?>
            <p class="small text-body-secondary mb-2">
                Pages served from Kepler are counted automatically from the access logs. For this course's content on another host
                (LearningHUB, GitHub Pages, another gov site), paste this before <code>&lt;/body&gt;</code> — hits arrive tagged with this
                course's id and count here<?= $keyRules === [] ? ' once the next ingest registers the key' : '' ?>.
                Public beacon views are anonymous and do not supply unique learner or ministry counts.
                External reporting is course-level only. The referring hostname is collected when available;
                page URLs, titles, referrer paths and query strings are not sent.
            </p>
            <pre class="bg-body-tertiary border rounded p-2 small mb-2" style="white-space: pre-wrap; word-break: break-all;"><code><?= htmlspecialchars($snippet['script']) ?>
                <?= htmlspecialchars($snippet['noscript']) ?></code></pre>
            <p class="small text-body-secondary mb-0">The host page's Content-Security-Policy must allow <code>script-src</code> and <code>img-src</code> for <code><?= htmlspecialchars(parse_url($snippet['script_url'], PHP_URL_HOST) ?: 'this host') ?></code>.</p>
            <?php endif; ?>
        </div>
    </div>
    <?php
}
