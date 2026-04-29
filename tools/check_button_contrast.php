<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Verify every Bootstrap button state pair in assets/css/basic.css clears
 * WCAG 2.1 AA (4.5:1) for normal text. Disabled states are exempt per
 * WCAG and not asserted here, but we still report their ratios.
 *
 * Mirrors the palette table written in basic.css. If you add or change
 * colours there, update the table here too — there's no parser, just a
 * literal mirror.
 *
 * Exit code: 0 on pass, 1 on any failure.
 */

$AA_MIN = 4.5;

function relativeLuminance(string $hex): float
{
    $hex = ltrim($hex, '#');
    if (strlen($hex) === 3) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    [$r, $g, $b] = [
        hexdec(substr($hex, 0, 2)),
        hexdec(substr($hex, 2, 2)),
        hexdec(substr($hex, 4, 2)),
    ];
    $channel = function (int $c): float {
        $s = $c / 255;
        return $s <= 0.03928 ? $s / 12.92 : pow(($s + 0.055) / 1.055, 2.4);
    };
    return 0.2126 * $channel($r) + 0.7152 * $channel($g) + 0.0722 * $channel($b);
}

function contrast(string $fg, string $bg): float
{
    $l1 = relativeLuminance($fg);
    $l2 = relativeLuminance($bg);
    [$light, $dark] = $l1 > $l2 ? [$l1, $l2] : [$l2, $l1];
    return ($light + 0.05) / ($dark + 0.05);
}

/**
 * Surface = the colour the button sits ON (used only for outline-button
 * idle text, where bg is transparent). Light mode body bg = #fff,
 * dark mode body bg = #212529.
 */
const SURFACES = [
    'light' => '#ffffff',
    'dark'  => '#212529',
];

/**
 * Each entry: [variant, mode, [state => [fg, bg]]]
 * For outline-* idle, bg = the surface (transparent over body).
 */
$tests = [
    // ---- Light mode: solid ----
    ['btn-primary',   'light', ['idle' => ['#fff', '#0a58ca'], 'hover' => ['#fff', '#084298'], 'active' => ['#fff', '#084298']]],
    ['btn-secondary', 'light', ['idle' => ['#fff', '#5c636a'], 'hover' => ['#fff', '#4d5459'], 'active' => ['#fff', '#4d5459']]],
    ['btn-success',   'light', ['idle' => ['#fff', '#146c43'], 'hover' => ['#fff', '#0f5132'], 'active' => ['#fff', '#0f5132']]],
    ['btn-danger',    'light', ['idle' => ['#fff', '#b02a37'], 'hover' => ['#fff', '#842029'], 'active' => ['#fff', '#842029']]],
    ['btn-warning',   'light', ['idle' => ['#000', '#ffc107'], 'hover' => ['#000', '#ffca2c'], 'active' => ['#000', '#ffcd39']]],
    ['btn-info',      'light', ['idle' => ['#000', '#0dcaf0'], 'hover' => ['#000', '#3dd5f3'], 'active' => ['#000', '#6edff6']]],

    // ---- Light mode: outline (idle = text on white surface) ----
    ['btn-outline-primary',   'light', ['idle' => ['#0a58ca', '#ffffff'], 'hover' => ['#fff', '#0a58ca'], 'active' => ['#fff', '#0a58ca']]],
    ['btn-outline-secondary', 'light', ['idle' => ['#5c636a', '#ffffff'], 'hover' => ['#fff', '#5c636a'], 'active' => ['#fff', '#5c636a']]],
    ['btn-outline-success',   'light', ['idle' => ['#146c43', '#ffffff'], 'hover' => ['#fff', '#146c43'], 'active' => ['#fff', '#146c43']]],
    ['btn-outline-danger',    'light', ['idle' => ['#b02a37', '#ffffff'], 'hover' => ['#fff', '#b02a37'], 'active' => ['#fff', '#b02a37']]],
    ['btn-outline-warning',   'light', ['idle' => ['#664d03', '#ffffff'], 'hover' => ['#000', '#ffc107'], 'active' => ['#000', '#ffc107']]],
    ['btn-outline-info',      'light', ['idle' => ['#087990', '#ffffff'], 'hover' => ['#000', '#0dcaf0'], 'active' => ['#000', '#0dcaf0']]],

    // ---- Dark mode: solid ----
    ['btn-primary',   'dark', ['idle' => ['#000', '#6ea8fe'], 'hover' => ['#000', '#8bb9fe'], 'active' => ['#000', '#9ec5fe']]],
    ['btn-secondary', 'dark', ['idle' => ['#000', '#adb5bd'], 'hover' => ['#000', '#bdc4cb'], 'active' => ['#000', '#c5cbd1']]],
    ['btn-success',   'dark', ['idle' => ['#000', '#75b798'], 'hover' => ['#000', '#8cc4a8'], 'active' => ['#000', '#a3cfbb']]],
    ['btn-danger',    'dark', ['idle' => ['#000', '#ea868f'], 'hover' => ['#000', '#ed9aa2'], 'active' => ['#000', '#f1aeb5']]],
    ['btn-warning',   'dark', ['idle' => ['#000', '#ffda6a'], 'hover' => ['#000', '#ffdf80'], 'active' => ['#000', '#ffe388']]],
    ['btn-info',      'dark', ['idle' => ['#000', '#6edff6'], 'hover' => ['#000', '#85e4f8'], 'active' => ['#000', '#9eeaf9']]],

    // ---- Dark mode: outline (idle = text on dark surface) ----
    ['btn-outline-primary',   'dark', ['idle' => ['#6ea8fe', '#212529'], 'hover' => ['#000', '#6ea8fe'], 'active' => ['#000', '#6ea8fe']]],
    ['btn-outline-secondary', 'dark', ['idle' => ['#adb5bd', '#212529'], 'hover' => ['#000', '#adb5bd'], 'active' => ['#000', '#adb5bd']]],
    ['btn-outline-success',   'dark', ['idle' => ['#75b798', '#212529'], 'hover' => ['#000', '#75b798'], 'active' => ['#000', '#75b798']]],
    ['btn-outline-danger',    'dark', ['idle' => ['#ea868f', '#212529'], 'hover' => ['#000', '#ea868f'], 'active' => ['#000', '#ea868f']]],
    ['btn-outline-warning',   'dark', ['idle' => ['#ffda6a', '#212529'], 'hover' => ['#000', '#ffda6a'], 'active' => ['#000', '#ffda6a']]],
    ['btn-outline-info',      'dark', ['idle' => ['#6edff6', '#212529'], 'hover' => ['#000', '#6edff6'], 'active' => ['#000', '#6edff6']]],
];

$failures = 0;
$pass = 0;

printf("%-26s %-6s %-7s  %-7s %-7s  %s\n", 'variant', 'mode', 'state', 'fg', 'bg', 'ratio');
echo str_repeat('-', 78) . "\n";

foreach ($tests as [$variant, $mode, $states]) {
    foreach ($states as $state => [$fg, $bg]) {
        $ratio = contrast($fg, $bg);
        $ok = $ratio >= $AA_MIN;
        $marker = $ok ? 'OK' : 'FAIL';
        printf("%-26s %-6s %-7s  %-7s %-7s  %5.2f:1  %s\n", $variant, $mode, $state, $fg, $bg, $ratio, $marker);
        if ($ok) {
            $pass++;
        } else {
            $failures++;
        }
    }
}

echo str_repeat('-', 78) . "\n";
echo "Pass: $pass    Fail: $failures    Threshold: WCAG AA (>= {$AA_MIN}:1)\n";

exit($failures === 0 ? 0 : 1);
