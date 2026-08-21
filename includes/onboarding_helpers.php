<?php

/**
 * Shared helpers for onboarding and access request creation.
 */

function buildOnboardingProfile(string $idir, array $apiRecord): array
{
    return [
        'idir' => $idir,
        'name' => extractDisplayName($apiRecord),
        'email' => extractEmail($apiRecord),
        'title' => sanitizeText($apiRecord['position_title'] ?? ''),
        'phone' => trim((string)($apiRecord['phone'] ?? '')),
        'department' => sanitizeText($apiRecord['Organization'] ?? ''),
        'first_name' => extractFirstName($apiRecord),
        'last_name' => extractLastName($apiRecord),
        'level1_program' => trim((string)($apiRecord['level1_program'] ?? '')),
        'division' => sanitizeText($apiRecord['level2_division'] ?? ''),
        'branch' => sanitizeText($apiRecord['level3_branch'] ?? ''),
        'guid' => trim((string)($apiRecord['GUID'] ?? '')),
        'api_response_json' => json_encode($apiRecord, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ];
}

function onboardingProfileHasRequiredFields(array $profile): bool
{
    return trim((string)($profile['name'] ?? '')) !== '' && trim((string)($profile['email'] ?? '')) !== '';
}

function shouldAutoApproveOnboarding(array $profile): bool
{
    return ($profile['division'] ?? '') === 'Corporate Learning';
}

/**
 * Where an already-onboarded person belongs when they land on onboarding.php.
 *
 * Partner administrators hold a people row (#453) but no standing in the
 * internal app, so sending them to the app base would only bounce off
 * requireAuth() a second time. Pure so the choice is testable without a session
 * or a redirect — CLI drops headers, so the redirect itself is unobservable.
 *
 * @param array<string, mixed> $person A people row, or any subset carrying account_type.
 */
function onboardingDestinationFor(array $person, string $appBase, string $hubBase): string
{
    return ($person['account_type'] ?? 'staff') === 'partner'
        ? rtrim($hubBase, '/') . '/'
        : rtrim($appBase, '/') . '/';
}
