<?php

/**
 * Shared helpers for People API response shaping.
 *
 * Phase E (issue #83): both DB columns and the JSON response keys are
 * snake_case. The `$person` input is expected to already be snake_case
 * (e.g., from `SELECT * FROM _people`); a PascalCase fallback is kept
 * for any caller still going through the compatibility view.
 */

function filterPersonForResponse(array $person, bool $detail = false): array
{
    $pick = static fn(string $snake, string $pascal) => $person[$snake] ?? $person[$pascal] ?? null;

    $filtered = [
        'idir' => $pick('idir', 'IDIR'),
        'name' => $pick('name', 'Name'),
        'preferred_name' => $person['preferred_name'] ?? null,
        'first_name' => $person['first_name'] ?? null,
        'last_name' => $person['last_name'] ?? null,
        'email' => $pick('email', 'Email'),
        'status' => $pick('status', 'Status'),
        'title' => $pick('title', 'Title'),
        'role' => $pick('role', 'Role'),
        'team_name' => $person['team_name'] ?? null,
    ];

    $currentUser = function_exists('getAuthenticatedUser') ? getAuthenticatedUser() : null;
    $isSelf = $filtered['idir'] !== null
        && strtolower((string) $filtered['idir']) === strtolower((string) $currentUser);

    if ($detail && ($isSelf || (function_exists('isAdmin') && isAdmin()))) {
        $filtered['phone'] = $pick('phone', 'Phone');
        $filtered['pronouns'] = $pick('pronouns', 'Pronouns');
        $filtered['colors'] = $pick('colors', 'Colors');
    }

    if (function_exists('isAdmin') && isAdmin()) {
        $filtered['director'] = $pick('director', 'Director');
        $filtered['level3_branch'] = $person['level3_branch'] ?? null;
        $filtered['role_level'] = isset($person['role_level']) ? (int) $person['role_level'] : null;
    }

    if (function_exists('isSuperUser') && isSuperUser()) {
        $filtered['super'] = $pick('super', 'Super');
        $filtered['guid'] = $pick('guid', 'GUID');
        $filtered['audit_flag'] = $person['audit_flag'] ?? null;
        $filtered['last_audited_at'] = $person['last_audited_at'] ?? null;
        $filtered['level1_program'] = $person['level1_program'] ?? null;
        $filtered['level2_division'] = $person['level2_division'] ?? null;
        $filtered['jobcode_desc'] = $person['jobcode_desc'] ?? null;
        $filtered['github_handle'] = $person['github_handle'] ?? null;
        $filtered['contractor_org'] = $person['contractor_org'] ?? null;
        $filtered['profile_image'] = $person['profile_image'] ?? null;
        $filtered['istore'] = $pick('istore', 'iStore');
        $filtered['kepler'] = $person['kepler'] ?? null;
    }

    return $filtered;
}
