<?php

/**
 * Partners manage availability after approval; drafts still require review.
 * Unknown states remain unchanged rather than granting a route to approval.
 */
function hubResolveCourseStatus(string $currentStatus, mixed $requestedStatus): string
{
    $allowed = match ($currentStatus) {
        'Draft', 'Request', 'Requested' => ['Draft', 'Requested'],
        'Active', 'Inactive' => ['Active', 'Inactive'],
        default => [],
    };

    return in_array($requestedStatus, $allowed, true) ? $requestedStatus : $currentStatus;
}
