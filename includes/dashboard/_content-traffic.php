<?php

/**
 * Content traffic widget (#424, Phase 4).
 *
 * The last 30 days of front-end analytics at a glance: hits and unique
 * visitors per day across everything we serve, and the five busiest courses
 * (linking to their Front-end Stats tabs). Reads the analytics database only;
 * the main PDO is used just for course names.
 */

require_once __DIR__ . '/../analytics_db.php';
require_once __DIR__ . '/../analytics_chart.php';

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{enabled: bool, hits: int, visitors: int, visitors_approx: bool, series: array{labels: list<string>, hits: list<int>, visitors: list<int>, unit: string}, top: list<array{course_id: string, name: string, hits: int}>, unattributed_pct: ?int}
 */
function dashboardLoadContentTraffic(PDO $db, array $ctx): array
{
    $empty = ['enabled' => false, 'hits' => 0, 'visitors' => 0, 'visitors_approx' => false,
        'series' => ['labels' => [], 'hits' => [], 'visitors' => [], 'unit' => 'day'], 'top' => [], 'unattributed_pct' => null];
    $sources = analyticsLogSources();
    if (array_filter($sources, fn($s) => $s['log_dir'] !== '') === []) {
        return $empty;
    }
    $aDb = getAnalyticsDb();
    $range = analyticsRange('30d', null, null);
    $settings = analyticsLoadSettings();
    $idf = analyticsIdentifiableFrom(null, $settings['horizon_days']);
    $totals = analyticsOverviewTotals($aDb, $range['from'], $range['to'], $idf);
    $daily = analyticsOverviewDaily($aDb, $range['from'], $range['to'], null, $idf);
    $series = analyticsBucketSeries($daily);
    $topCourses = analyticsTopCourses($aDb, $range['from'], $range['to'], 5, $idf);
    $names = [];
    if ($topCourses !== []) {
        $ph = implode(',', array_fill(0, count($topCourses), '?'));
        $st = $db->prepare("SELECT course_id, course_name FROM courses WHERE course_id IN ($ph)");
        $st->execute(array_column($topCourses, 'course_id'));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $names[(string)$r['course_id']] = (string)$r['course_name'];
        }
    }
    $t = $totals['total'];
    return [
        'enabled' => true,
        'hits' => (int)$t['hits'],
        'visitors' => (int)$t['visitors'],
        'visitors_approx' => (bool)$t['visitors_approx'],
        'series' => $series,
        'top' => array_map(fn($c) => ['course_id' => $c['course_id'], 'name' => $names[$c['course_id']] ?? $c['course_id'], 'hits' => $c['hits']], $topCourses),
        'unattributed_pct' => (int)$t['hits'] > 0 ? (int)round(100 * (int)$t['unattributed'] / (int)$t['hits']) : null,
    ];
}

/**
 * @param array{enabled: bool, hits: int, visitors: int, visitors_approx: bool, series: array{labels: list<string>, hits: list<int>, visitors: list<int>, unit: string}, top: list<array{course_id: string, name: string, hits: int}>, unattributed_pct: ?int} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderContentTraffic(array $data, array $ctx): void
{
    if (!$data['enabled']) {
        return; // analytics not configured here — the widget stays quiet rather than nagging
    }
    $base = $ctx['base'];
    ?>
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="h6 mb-0"><i class="bi bi-graph-up me-1" aria-hidden="true"></i> Content Traffic <span class="text-body-secondary small fw-normal">(last 30 days)</span><?= docInfoIcon('docs/guides/analytics.md', 'About front-end analytics') ?></h2>
            <a href="<?= $base ?>/analytics/" class="small">All analytics</a>
        </div>
        <div class="card-body">
            <?php if ($data['hits'] === 0) : ?>
            <p class="text-body-secondary small mb-0">No traffic recorded yet — the log ingester runs every 5 minutes once sources are configured.</p>
            <?php else : ?>
            <div class="d-flex gap-4 mb-2 small">
                <span><strong><?= number_format($data['hits']) ?></strong> hits</span>
                <span><strong><?= $data['visitors_approx'] ? '≈' : '' ?><?= number_format($data['visitors']) ?></strong> unique visitors</span>
                <?php if ($data['unattributed_pct'] !== null) : ?>
                <span class="text-body-secondary"><?= $data['unattributed_pct'] ?>% not tied to a course</span>
                <?php endif; ?>
            </div>
                <?php analyticsRenderChart($data['series']['labels'], $data['series']['hits'], $data['series']['visitors'], $data['series']['unit'], 'content traffic'); ?>
                <?php if ($data['top'] !== []) : ?>
            <h3 class="h6 mt-3 mb-1">Busiest courses</h3>
            <ol class="small mb-0 ps-3">
                    <?php foreach ($data['top'] as $c) : ?>
                <li><a href="<?= $base ?>/course.php?id=<?= urlencode($c['course_id']) ?>&tab=stats"><?= htmlspecialchars($c['name']) ?></a> <span class="text-body-secondary">— <?= number_format($c['hits']) ?> hits</span></li>
                    <?php endforeach; ?>
            </ol>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php
}
