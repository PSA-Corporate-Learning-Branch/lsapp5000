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
 */
function formatClassDateRange(?string $startDate, ?string $endDate): string
{
    $startDate = trim((string)$startDate);
    $effectiveEndDate = classEffectiveEndDate($startDate, $endDate);

    if ($startDate === '' || $effectiveEndDate === null) {
        return 'TBD';
    }

    if ($effectiveEndDate === $startDate) {
        return date('D M j', strtotime($startDate));
    }

    return date('D M j', strtotime($startDate)) . ' - ' . date('D M j', strtotime($effectiveEndDate));
}
