<?php

/**
 * Request-boundary presentation for course.php section actions (#509).
 *
 * Section actions return an outcome status, never a Bootstrap class; the page
 * picks the alert here. Deletes confirm in warning, matching the original
 * notes and links behaviour.
 */
function courseActionAlertType(string $action, string $status): string
{
    return match ($status) {
        'success' => str_starts_with($action, 'delete_') ? 'warning' : 'success',
        'unchanged' => 'info',
        'not_found' => 'warning',
        default => 'danger',
    };
}
