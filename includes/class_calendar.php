<?php

/**
 * Return the class end date, defaulting blank/missing end dates to the start date.
 */
function classEffectiveEndDate(?string $startDate, ?string $endDate): ?string
{
    $startDate = trim((string)$startDate);
    $endDate = trim((string)$endDate);

    if ($startDate === '') {
        return null;
    }

    return $endDate !== '' ? $endDate : $startDate;
}

/**
 * Determine whether a class overlaps an inclusive date window.
 */
function classOverlapsDateRange(?string $startDate, ?string $endDate, string $rangeStart, string $rangeEnd): bool
{
    $startDate = trim((string)$startDate);
    $effectiveEndDate = classEffectiveEndDate($startDate, $endDate);

    if ($startDate === '' || $effectiveEndDate === null) {
        return false;
    }

    return $startDate <= $rangeEnd && $effectiveEndDate >= $rangeStart;
}

/**
 * Expand a class date span to inclusive Y-m-d dates within the requested window.
 *
 * @return list<string>
 */
function classDatesWithinRange(?string $startDate, ?string $endDate, string $rangeStart, string $rangeEnd): array
{
    if (!classOverlapsDateRange($startDate, $endDate, $rangeStart, $rangeEnd)) {
        return [];
    }

    $effectiveEndDate = classEffectiveEndDate($startDate, $endDate);
    if ($effectiveEndDate === null) {
        return [];
    }

    $cursor = max((string)$startDate, $rangeStart);
    $last = min($effectiveEndDate, $rangeEnd);
    $dates = [];

    while ($cursor <= $last) {
        $dates[] = $cursor;
        $cursor = date('Y-m-d', strtotime($cursor . ' +1 day'));
    }

    return $dates;
}

/**
 * Format a compact class date label for list/table views.
 *
 * Dates in the current year are shown without a year (e.g. "Mon Apr 28"). Dates
 * in any other year get a two-digit year suffix (e.g. "Mon Apr 28 '27") so
 * out-of-year classes are unambiguous at a glance. A same-year span shows the
 * year once (at the end); a span crossing a year boundary shows each end's year.
 */
function formatClassDateRange(?string $startDate, ?string $endDate): string
{
    $startDate = trim((string)$startDate);
    $effectiveEndDate = classEffectiveEndDate($startDate, $endDate);

    if ($startDate === '' || $effectiveEndDate === null) {
        return 'TBD';
    }

    $currentYear = (int)date('Y');
    $startTs = (int)strtotime($startDate);
    $endTs = (int)strtotime($effectiveEndDate);

    // Append " 'YY" only when the given date is outside the current year.
    $yearSuffix = static fn (int $ts): string =>
        (int)date('Y', $ts) === $currentYear ? '' : " '" . date('y', $ts);

    if ($effectiveEndDate === $startDate) {
        return date('D M j', $startTs) . $yearSuffix($startTs);
    }

    if (date('Y', $startTs) === date('Y', $endTs)) {
        return date('D M j', $startTs) . ' - ' . date('D M j', $endTs) . $yearSuffix($endTs);
    }

    return date('D M j', $startTs) . $yearSuffix($startTs)
        . ' - ' . date('D M j', $endTs) . $yearSuffix($endTs);
}
