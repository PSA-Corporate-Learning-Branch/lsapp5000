<?php

/**
 * Scheduler — cron expression matching and next-run computation.
 *
 * Pure functions with no side effects. Used by tools/run_scheduler.php
 * and settings/scheduler.php.
 */

/**
 * Check if a 5-field cron expression is due at a given time.
 *
 * Supports: * (any), N (exact), and * /N (step) syntax.
 * Fields: minute hour day-of-month month day-of-week (0=Sunday)
 */
function isDue(string $schedule, \DateTimeImmutable $now): bool
{
    $fields = preg_split('/\s+/', trim($schedule));
    if (count($fields) !== 5) {
        return false;
    }

    $checks = [
        (int)$now->format('i'), // minute 0-59
        (int)$now->format('G'), // hour 0-23
        (int)$now->format('j'), // day of month 1-31
        (int)$now->format('n'), // month 1-12
        (int)$now->format('w'), // day of week 0-6 (Sunday=0)
    ];

    for ($i = 0; $i < 5; $i++) {
        if (!fieldMatches($fields[$i], $checks[$i])) {
            return false;
        }
    }

    return true;
}

/**
 * Check if a single cron field matches a value.
 */
function fieldMatches(string $field, int $value): bool
{
    if ($field === '*') {
        return true;
    }

    // Step: */N
    if (str_starts_with($field, '*/')) {
        $step = (int)substr($field, 2);
        return $step > 0 && ($value % $step) === 0;
    }

    // Exact value
    return (int)$field === $value;
}

/**
 * Compute the next time a cron schedule will be due after the given time.
 *
 * Brute-force minute-by-minute scan. Adequate for admin UI display
 * since the worst case (yearly schedule) scans ~525,600 iterations
 * in under 100ms.
 */
function nextRunTime(string $schedule, \DateTimeImmutable $after): \DateTimeImmutable
{
    // Start from the next minute
    $candidate = $after->modify('+1 minute');
    // Zero out seconds
    $candidate = $candidate->setTime(
        (int)$candidate->format('G'),
        (int)$candidate->format('i'),
        0
    );

    // Scan up to 1 year ahead
    $limit = 366 * 24 * 60;
    for ($i = 0; $i < $limit; $i++) {
        if (isDue($schedule, $candidate)) {
            return $candidate;
        }
        $candidate = $candidate->modify('+1 minute');
    }

    // Fallback: shouldn't happen for valid schedules
    return $after->modify('+1 day');
}
