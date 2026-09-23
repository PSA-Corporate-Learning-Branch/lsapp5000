<?php

/**
 * Two-series SVG line chart for analytics pages (#424).
 *
 * A generalized cousin of renderLineChart() in dashboard_chart.php: arbitrary
 * bucket labels (days, ISO weeks, months) instead of a fixed 12-month axis, and
 * an optional second series (unique visitors) drawn against the first (hits).
 * Pure presentation: labels/values in, inline SVG plus a collapsed data table
 * out. Colours come from Bootstrap CSS variables so it follows the colour mode.
 *
 * @param list<string> $labels   Bucket keys, oldest first ('Y-m-d' for day/week, 'Y-m' for month)
 * @param list<int> $hits        One value per bucket
 * @param list<int|null>|null $visitors Optional second series, same length
 * @param string $unit           'day' | 'week' | 'month' — how to format labels
 * @param string $what           Subject for the accessible label, e.g. 'course traffic'
 */
function analyticsRenderChart(array $labels, array $hits, ?array $visitors, string $unit, string $what): void
{
    $count = count($labels);
    if ($count === 0) {
        echo '<p class="text-body-secondary small mb-0">No data in this range.</p>';
        return;
    }
    $w = 400;
    $h = 150;
    $ml = 38;
    $mr = 10;
    $mt = 12;
    $mb = 26;
    $svgW = $w + $ml + $mr;
    $svgH = $h + $mt + $mb;

    $max = max(1, max($hits ?: [0]), ($visitors !== null && $visitors !== []) ? max($visitors) : 0);
    // Nice ceiling: 1-2-5 × 10^n.
    $pow = 10 ** max(0, (int)floor(log10($max)));
    $niceMax = $max;
    foreach ([1, 2, 5, 10] as $m) {
        if ($m * $pow >= $max) {
            $niceMax = $m * $pow;
            break;
        }
    }
    $niceMax = max(4, (int)$niceMax);
    $totalHits = array_sum($hits);
    $ticks = 4;

    $x = fn(int $i): float => $ml + ($count > 1 ? $i / ($count - 1) * $w : $w / 2);
    $y = fn(int $v): float => $mt + $h - ($v / $niceMax) * $h;
    $fmt = function (string $label) use ($unit): string {
        $ts = strtotime($unit === 'month' ? $label . '-01' : $label);
        if ($ts === false) {
            return $label;
        }
        return match ($unit) {
            'month' => date('M Y', $ts),
            'week' => 'wk of ' . date('j M', $ts),
            default => date('j M', $ts),
        };
    };
    // Sparse x labels: at most ~8, always first and last.
    $step = max(1, (int)ceil($count / 8));

    $points = [];
    foreach ($hits as $i => $v) {
        $points[] = round($x($i), 1) . ',' . round($y((int)$v), 1);
    }
    $vpoints = [];
    $segment = [];
    if ($visitors !== null) {
        foreach ($visitors as $i => $v) {
            if ($v === null) {
                if ($segment !== []) {
                    $vpoints[] = implode(' ', $segment);
                    $segment = [];
                }
                continue;
            }
            $segment[] = round($x($i), 1) . ',' . round($y($v), 1);
        }
    }
    if ($segment !== []) {
        $vpoints[] = implode(' ', $segment);
    }
    $visitorLabel = static fn(?int $value): string => $value === null ? 'Unavailable' : number_format($value);
    $unitLabel = ['day' => 'per day', 'week' => 'per week', 'month' => 'per month'][$unit] ?? '';
    ?>
    <svg viewBox="0 0 <?= $svgW ?> <?= $svgH ?>" class="w-100 analytics-chart" role="img"
         aria-label="Line chart of <?= htmlspecialchars($what) ?> <?= $unitLabel ?>. Total <?= number_format($totalHits) ?> hits over <?= $count ?> <?= $unit ?><?= $count === 1 ? '' : 's' ?>.">
        <?php for ($g = 0; $g <= $ticks; $g++) :
            $yVal = ($niceMax / $ticks) * $g;
            $yPos = $mt + $h - ($h * ($yVal / $niceMax));
            ?>
        <line x1="<?= $ml ?>" y1="<?= round($yPos, 1) ?>" x2="<?= $ml + $w ?>" y2="<?= round($yPos, 1) ?>" stroke="currentColor" stroke-opacity="0.1" />
        <text x="<?= $ml - 4 ?>" y="<?= round($yPos + 3, 1) ?>" text-anchor="end" fill="currentColor" font-size="8" opacity="0.55"><?= number_format($yVal) ?></text>
        <?php endfor; ?>

        <path d="M<?= implode(' L', $points) ?> L<?= round($x($count - 1), 1) ?>,<?= $mt + $h ?> L<?= $ml ?>,<?= $mt + $h ?> Z" fill="var(--bs-primary)" fill-opacity="0.08" />
        <polyline points="<?= implode(' ', $points) ?>" fill="none" stroke="var(--bs-primary)" stroke-width="2" stroke-linejoin="round" />
        <?php foreach ($vpoints as $segmentPoints) : ?>
        <polyline points="<?= $segmentPoints ?>" fill="none" stroke="var(--bs-success)" stroke-width="1.5" stroke-dasharray="4 3" stroke-linejoin="round" />
        <?php endforeach; ?>

        <?php foreach ($hits as $i => $v) : ?>
        <circle cx="<?= round($x($i), 1) ?>" cy="<?= round($y((int)$v), 1) ?>" r="<?= $count > 60 ? 1.5 : 2.5 ?>" fill="var(--bs-primary)">
            <title><?= htmlspecialchars($fmt($labels[$i])) ?>: <?= number_format((int)$v) ?> hits<?= $visitors !== null ? ', ' . $visitorLabel($visitors[$i]) . ' visitors' : '' ?></title>
        </circle>
            <?php if ($i === 0 || $i === $count - 1 || ($i % $step === 0 && $count - 1 - $i >= $step)) : ?>
        <text x="<?= round($x($i), 1) ?>" y="<?= $mt + $h + 12 ?>" text-anchor="<?= $i === 0 ? 'start' : ($i === $count - 1 ? 'end' : 'middle') ?>"
              fill="currentColor" font-size="7.5" opacity="0.6"><?= htmlspecialchars($fmt($labels[$i])) ?></text>
            <?php endif; ?>
        <?php endforeach; ?>
    </svg>
    <div class="d-flex gap-3 small text-body-secondary mt-1">
        <span><span class="d-inline-block align-middle me-1" style="width:14px;height:3px;background:var(--bs-primary)"></span>Hits <?= $unitLabel ?></span>
        <?php if ($visitors !== null) : ?>
        <span><span class="d-inline-block align-middle me-1" style="width:14px;height:0;border-top:2px dashed var(--bs-success)"></span>Unique visitors <?= $unit === 'day' ? 'per day' : '(max daily, ' . $unitLabel . ')' ?></span>
        <?php endif; ?>
    </div>
    <?php if ($visitors !== null && in_array(null, $visitors, true)) : ?>
    <p class="small text-body-secondary">Visitor counts are unavailable for some periods because identifying data was removed. Gaps are omitted from the visitor line; hit counts remain available.</p>
    <?php endif; ?>
    <details class="small mt-2">
        <summary class="text-body-secondary">Data table</summary>
        <div class="table-responsive" style="max-height: 16rem;">
            <table class="table table-sm table-striped mb-0">
                <thead><tr><th scope="col"><?= ucfirst($unit) ?></th><th scope="col" class="text-end">Hits</th><?= $visitors !== null ? '<th scope="col" class="text-end">Visitors</th>' : '' ?></tr></thead>
                <tbody>
                <?php foreach ($labels as $i => $l) : ?>
                    <tr><td><?= htmlspecialchars($fmt($l)) ?></td><td class="text-end"><?= number_format((int)$hits[$i]) ?></td><?= $visitors !== null ? '<td class="text-end">' . $visitorLabel($visitors[$i]) . '</td>' : '' ?></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </details>
    <?php
}
