<?php

/**
 * Shared 12-month line chart for the dashboard's activity widgets (#264).
 *
 * Lifted verbatim out of index.php's render flow, where it was declared at
 * top level between two of the sections that call it. PHP early-binds
 * unconditional top-level functions, so that worked by luck: the moment either
 * chart widget became conditional, the definition would only exist when that
 * branch ran, and turning the facilitators chart off would fatal the service
 * requests chart with "Call to undefined function renderLineChart()".
 *
 * Living here behind require_once, it is bound before any widget dispatches and
 * cannot be redeclared by two widget files including it.
 *
 * Pure presentation: months/values in, inline SVG out. No database, no colour
 * decisions beyond var(--bs-primary), so it follows the active colour mode.
 *
 * @param list<string> $months  'Y-m' keys, oldest first
 * @param list<int> $values     One count per month, same order
 * @param int $niceMax          Y-axis ceiling, rounded up to a multiple of 10
 * @param int $total            Sum of $values, for the accessible label
 * @param string $label         e.g. 'classes facilitated'
 * @param string $unit          e.g. 'classes'
 */
function renderLineChart(array $months, array $values, int $niceMax, int $total, string $label, string $unit): void
{
    $lW = 400;
    $lH = 160;
    $lML = 36;
    $lMR = 8;
    $lMT = 14;
    $lMB = 30;
    $lSvgW = $lW + $lML + $lMR;
    $lSvgH = $lH + $lMT + $lMB;
    $lCount = count($values);
    ?>
    <svg viewBox="0 0 <?= $lSvgW ?> <?= $lSvgH ?>" class="w-100"
         role="img" aria-label="Line chart of <?= $label ?>. Total: <?= number_format($total) ?> <?= $unit ?> over 12 months.">
        <?php for ($g = 0; $g <= 4; $g++) :
            $yVal = ($niceMax / 4) * $g;
            $yPos = $lMT + $lH - ($lH * ($yVal / $niceMax));
            ?>
        <line x1="<?= $lML ?>" y1="<?= $yPos ?>" x2="<?= $lML + $lW ?>" y2="<?= $yPos ?>"
              stroke="currentColor" stroke-opacity="0.1" />
        <text x="<?= $lML - 4 ?>" y="<?= $yPos + 4 ?>" text-anchor="end"
              fill="currentColor" font-size="9" opacity="0.5"><?= number_format($yVal) ?></text>
        <?php endfor; ?>

        <path d="<?php
            $points = [];
        foreach ($values as $idx => $val) {
            $x = $lML + ($lCount > 1 ? $idx / ($lCount - 1) * $lW : $lW / 2);
            $y = $lMT + $lH - ($niceMax > 0 ? ($val / $niceMax) * $lH : 0);
            $points[] = round($x) . ',' . round($y);
        }
            echo 'M' . $points[0];
        for ($i = 1; $i < count($points); $i++) {
            echo ' L' . $points[$i];
        }
            echo ' L' . round($lML + $lW) . ',' . round($lMT + $lH);
            echo ' L' . round($lML) . ',' . round($lMT + $lH) . ' Z';
        ?>" fill="var(--bs-primary)" fill-opacity="0.1" />

        <polyline points="<?= implode(' ', $points) ?>"
                  fill="none" stroke="var(--bs-primary)" stroke-width="2" stroke-linejoin="round" />

        <?php foreach ($values as $idx => $val) :
            $x = $lML + ($lCount > 1 ? $idx / ($lCount - 1) * $lW : $lW / 2);
            $y = $lMT + $lH - ($niceMax > 0 ? ($val / $niceMax) * $lH : 0);
            $monthLabel = date('M', strtotime($months[$idx] . '-01'));
            $isCurrentMonth = ($months[$idx] === date('Y-m'));
            ?>
        <circle cx="<?= round($x) ?>" cy="<?= round($y) ?>" r="3"
                fill="var(--bs-primary)" opacity="<?= $isCurrentMonth ? '1' : '0.6' ?>">
            <title><?= date('M Y', strtotime($months[$idx] . '-01')) ?>: <?= $val ?> <?= $unit ?></title>
        </circle>
            <?php if ($val > 0) : ?>
        <text x="<?= round($x) ?>" y="<?= round($y) - 7 ?>" text-anchor="middle"
              fill="currentColor" font-size="8" opacity="0.7"><?= $val ?></text>
            <?php endif; ?>
        <text x="<?= round($x) ?>" y="<?= $lMT + $lH + 11 ?>" text-anchor="middle"
              fill="currentColor" font-size="8"
              opacity="<?= $isCurrentMonth ? '0.9' : '0.5' ?>"
              font-weight="<?= $isCurrentMonth ? 'bold' : 'normal' ?>"><?= substr($monthLabel, 0, 1) ?></text>
            <?php if ($idx === 0 || date('Y', strtotime($months[$idx] . '-01')) !== date('Y', strtotime($months[$idx - 1] . '-01'))) : ?>
        <text x="<?= round($x) ?>" y="<?= $lMT + $lH + 22 ?>" text-anchor="middle"
              fill="currentColor" font-size="8" opacity="0.4"><?= date('Y', strtotime($months[$idx] . '-01')) ?></text>
            <?php endif; ?>
        <?php endforeach; ?>
    </svg>
    <?php
}

/**
 * Bucket a `SELECT month, count` result set into a dense 12-month series,
 * zero-filling months with no rows. Both activity charts did this inline with
 * identical loops.
 *
 * @param list<array<string, mixed>> $rows Each with a 'Y-m' month key and a count
 * @return array{months: list<string>, values: list<int>, niceMax: int, total: int}
 */
function dashboardMonthlySeries(array $rows, string $monthKey, string $countKey): array
{
    $byMonth = [];
    for ($i = -11; $i <= 0; $i++) {
        $byMonth[date('Y-m', strtotime("first day of $i months"))] = 0;
    }
    foreach ($rows as $row) {
        $month = (string)($row[$monthKey] ?? '');
        if (isset($byMonth[$month])) {
            $byMonth[$month] = (int)$row[$countKey];
        }
    }
    $values = array_values($byMonth);
    $max = max(1, max($values));

    return [
        'months'  => array_keys($byMonth),
        'values'  => $values,
        'niceMax' => (int)(ceil($max / 10) * 10),
        'total'   => array_sum($values),
    ];
}
