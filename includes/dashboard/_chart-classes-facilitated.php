<?php

/**
 * Classes facilitated chart widget (#264).
 *
 * Extracted from index.php: the query and series maths at 219-245 and the card
 * at 1078-1087, which sat ~830 lines apart with the `if ($fcTotal > 0)` guard
 * stranded at the render end.
 *
 * Deliberate changes from the original:
 *   - The col-lg-6 wrapper is gone. The card shared that column with the top
 *     facilitators leaderboard; both are width-6 widgets now, so the dispatcher
 *     supplies the column and the row's g-4 the spacing.
 *   - The zero-fill/niceMax/total loop defers to dashboardMonthlySeries(), which
 *     this chart and the service requests chart duplicated line for line.
 *
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{months: list<string>, values: list<int>, niceMax: int, total: int}
 */
function dashboardLoadChartClassesFacilitated(PDO $db, array $ctx): array
{
    $fcRaw = $db->query("
        SELECT strftime('%Y-%m', c.start_date) as month, COUNT(DISTINCT c.class_id) as class_count
        FROM classes c
        JOIN classes_people cp ON cp.class_id = c.class_id
        WHERE cp.role = 'Facilitator' AND cp.ended_at IS NULL
          AND c.status IN ('Active', 'Closed')
          AND c.start_date >= date('now', '-11 months', 'start of month')
          AND c.start_date < date('now', '+1 month', 'start of month')
        GROUP BY strftime('%Y-%m', c.start_date)
        ORDER BY month
    ")->fetchAll(PDO::FETCH_ASSOC);

    return dashboardMonthlySeries($fcRaw, 'month', 'class_count');
}

/**
 * @param array{months: list<string>, values: list<int>, niceMax: int, total: int} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderChartClassesFacilitated(array $data, array $ctx): void
{
    if ($data['total'] <= 0) {
        return;
    }
    ?>
    <div class="card">
        <div class="card-header">
            <h2 class="h6 mb-0"><i class="bi bi-graph-up me-1" aria-hidden="true"></i> Classes Facilitated <span class="text-body-secondary small fw-normal">(<?= number_format($data['total']) ?>)</span><?= docInfoIcon('docs/guides/analytics-and-reports.md', 'About analytics and reports') ?></h2>
        </div>
        <div class="card-body">
            <?php renderLineChart($data['months'], $data['values'], $data['niceMax'], $data['total'], 'classes facilitated', 'classes'); ?>
        </div>
    </div>
    <?php
}
