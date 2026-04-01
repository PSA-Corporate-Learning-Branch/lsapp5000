<?php

/**
 * Shared helpers for People API response shaping.
 */

function filterPersonForResponse(array $person, bool $detail = false): array
{
    $filtered = [
        'IDIR' => $person['IDIR'] ?? null,
        'Name' => $person['Name'] ?? null,
        'preferred_name' => $person['preferred_name'] ?? null,
        'first_name' => $person['first_name'] ?? null,
        'last_name' => $person['last_name'] ?? null,
        'Email' => $person['Email'] ?? null,
        'Status' => $person['Status'] ?? null,
        'Title' => $person['Title'] ?? null,
        'Role' => $person['Role'] ?? null,
        'team_name' => $person['team_name'] ?? null,
    ];

    $currentUser = function_exists('getAuthenticatedUser') ? getAuthenticatedUser() : null;
    $isSelf = isset($person['IDIR']) && strtolower((string) $person['IDIR']) === strtolower((string) $currentUser);

    if ($detail && ($isSelf || (function_exists('isAdmin') && isAdmin()))) {
        $filtered['Phone'] = $person['Phone'] ?? null;
        $filtered['Pronouns'] = $person['Pronouns'] ?? null;
        $filtered['Colors'] = $person['Colors'] ?? null;
    }

    if (function_exists('isAdmin') && isAdmin()) {
        $filtered['Director'] = $person['Director'] ?? null;
        $filtered['level3_branch'] = $person['level3_branch'] ?? null;
        $filtered['role_level'] = isset($person['role_level']) ? (int) $person['role_level'] : null;
    }

    if (function_exists('isSuperUser') && isSuperUser()) {
        $filtered['Super'] = $person['Super'] ?? null;
        $filtered['GUID'] = $person['GUID'] ?? null;
        $filtered['audit_flag'] = $person['audit_flag'] ?? null;
        $filtered['last_audited_at'] = $person['last_audited_at'] ?? null;
        $filtered['level1_program'] = $person['level1_program'] ?? null;
        $filtered['level2_division'] = $person['level2_division'] ?? null;
        $filtered['jobcode_desc'] = $person['jobcode_desc'] ?? null;
        $filtered['github_handle'] = $person['github_handle'] ?? null;
        $filtered['contractor_org'] = $person['contractor_org'] ?? null;
        $filtered['profile_image'] = $person['profile_image'] ?? null;
        $filtered['iStore'] = $person['iStore'] ?? null;
        $filtered['kepler'] = $person['kepler'] ?? null;
    }

    return $filtered;
}
