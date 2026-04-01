<?php

/**
 * Shared helpers for LearningHUB feed generation.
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
