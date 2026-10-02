<?php

/**
 * Request-boundary presentation for course.php section actions (#509).
 *
 * Section actions return an outcome status, never a Bootstrap class; the page
 * picks the alert here. Deletes and removals confirm in warning — every
 * destructive action on the page reads the same.
 */
function courseActionAlertType(string $action, string $status): string
{
    return match ($status) {
        'success' => str_starts_with($action, 'delete_') || str_starts_with($action, 'remove_') ? 'warning' : 'success',
        'unchanged' => 'info',
        'incomplete' => 'warning',
        'not_found' => 'warning',
        default => 'danger',
    };
}
