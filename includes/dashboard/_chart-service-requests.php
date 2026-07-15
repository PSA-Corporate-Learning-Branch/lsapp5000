<?php

/**
 * Service request volume chart widget (#264).
 *
 * Extracted from index.php lines 248-272 (the $srRaw query and its zero-fill)
 * and 1138-1147 (the card).
 *
 * The GROUP BY substr(date_requested, 1, 7) is the most expensive scan on the
 * pre-#264 page: date_requested is a text column, so the substr makes the
 * grouping unindexable and every request paid for it whether or not this chart
 * was on screen. That cost is now this widget's alone — which is the point, so
 * the query is preserved verbatim rather than optimized here.
 *
 * Deliberate changes from the original:
 *   - The outer col-lg-6 is gone; the dispatcher supplies the grid column.
 *   - The zero-fill/niceMax/total loop (258-272) is now dashboardMonthlySeries(),
 *     shared with the facilitators chart, which had the identical loop.
 */

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{months: list<string>, values: list<int>, niceMax: int, total: int}
 */
function dashboardLoadChartServiceRequests(PDO $db, array $ctx): array
{
    $srRaw = $db->query("
        SELECT substr(date_requested, 1, 7) as month, COUNT(*) as request_count
        FROM classes_changes
        WHERE date_requested IS NOT NULL AND date_requested != ''
        AND date_requested >= date('now', '-11 months', 'start of month')
        AND date_requested < date('now', '+1 month', 'start of month')
        GROUP BY substr(date_requested, 1, 7)
        ORDER BY month
    ")->fetchAll();

    return dashboardMonthlySeries($srRaw, 'month', 'request_count');
}

/**
 * @param array{months: list<string>, values: list<int>, niceMax: int, total: int} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderChartServiceRequests(array $data, array $ctx): void
{
    if ($data['total'] <= 0) {
        return;
    }
    ?>
    <div class="card">
        <div class="card-header">
            <h2 class="h6 mb-0"><i class="bi bi-graph-up me-1" aria-hidden="true"></i> Service Requests <span class="text-body-secondary small fw-normal">(<?= number_format($data['total']) ?>)</span><?= docInfoIcon('docs/guides/analytics-and-reports.md', 'About analytics and reports') ?></h2>
        </div>
        <div class="card-body">
            <?php renderLineChart($data['months'], $data['values'], $data['niceMax'], $data['total'], 'service requests', 'requests'); ?>
        </div>
    </div>
    <?php
}
