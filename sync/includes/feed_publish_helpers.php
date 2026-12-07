<?php

/**
 * Shared helpers for LearningHUB feed generation.
 */

/**
 * Build the registration URL for a feed item.
 *
 * For PSA Learning System courses we normally generate an ELM deep-link from
 * elm_course_id. A course excluded from the sync (`hub_include_sync = 0`) uses
 * registration_link instead — for courses that should appear on the HUB but
 * where the public ELM URL must be suppressed (e.g. supervisor-restricted). So
 * does a sync-managed course with no elm_course_id yet (new courses default to
 * sync-managed, #575): a deep link needs the id.
 *
 * See docs/guides/data-sync.md § "How feed publishing decides what to include"
 * for the full model.
 */
function buildFeedRegistrationUrl(array $course): string
{
    // Sync-managed PSALS courses get a constructed ELM deep link. Excluded ones
    // (hub_include_sync = 0 — an INTEGER column; the old check compared against
    // the legacy string 'no' and so never matched) use the hand-entered
    // Registration Link, e.g. Annual Review linking to ELM search results
    // because org-specific variants exist. Same rule as legacy feed-create.php
    // (HubIncludeSync == 'no' → RegistrationLink).
    $elmId = trim((string)($course['elm_course_id'] ?? ''));
    if (($course['platform'] ?? '') === 'PSA Learning System' && (int) ($course['hub_include_sync'] ?? 0) === 1 && $elmId !== '') {
        return 'https://learning.gov.bc.ca/psc/CHIPSPLM/EMPLOYEE/ELM/c/LM_OD_EMPLOYEE_FL.LM_CRS_DTL_FL.GBL'
            . '?Page=LM_CRS_DTL_FL&Action=U&ForceSearch=Y&LM_CI_ID=' . urlencode($elmId);
    }

    return (string)($course['registration_link'] ?? '');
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
