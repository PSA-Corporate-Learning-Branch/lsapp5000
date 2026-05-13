<?php

/**
 * Shared helpers for LearningHUB feed generation.
 */

/**
 * Build the registration URL for a feed item.
 *
 * For PSA Learning System courses we normally generate an ELM deep-link from
 * ELMCourseID. `HubIncludeSync = 'No'` overrides that and forces fallback to
 * RegistrationLink — used for courses that should appear on the HUB but where
 * the public ELM URL must be suppressed (e.g. supervisor-restricted courses).
 *
 * See docs/guides/data-sync.md § "How feed publishing decides what to include"
 * for the full model.
 */
function buildFeedRegistrationUrl(array $course): string
{
    if (($course['Platform'] ?? '') === 'PSA Learning System' && strtolower((string)($course['HubIncludeSync'] ?? '')) !== 'no') {
        return 'https://learning.gov.bc.ca/psc/CHIPSPLM/EMPLOYEE/ELM/c/LM_OD_EMPLOYEE_FL.LM_CRS_DTL_FL.GBL'
            . '?Page=LM_CRS_DTL_FL&Action=U&ForceSearch=Y&LM_CI_ID=' . urlencode((string)($course['ELMCourseID'] ?? ''));
    }

    return (string)($course['RegistrationLink'] ?? '');
}

function formatFeedDate(?string $dateStr): string
{
    if (!$dateStr || trim($dateStr) === '') {
        return '';
    }
    $ts = strtotime(str_replace('  ', ' ', $dateStr));
    if ($ts === false) {
        return '';
    }
    return date('Y-m-d\TH:i:s', $ts);
}
