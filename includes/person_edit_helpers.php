<?php

/**
 * Shared helpers for profile editing rules.
 */

function resolveEditablePersonFields(array $postData, array $currentPerson, bool $isAdmin, bool $isSuper): array
{
    $notificationMode = $postData['email_notification_mode'] ?? ($currentPerson['email_notification_mode'] ?? 'instant');
    if (!in_array($notificationMode, ['instant', 'daily_digest'], true)) {
        $notificationMode = 'instant';
    }

    $resolved = [
        'name' => sanitizeText($postData['name'] ?? ''),
        'preferred_name' => sanitizeText($postData['preferred_name'] ?? '') ?: null,
        'email' => trim((string)($postData['email'] ?? '')),
        'title' => sanitizeText($postData['title'] ?? ''),
        'phone' => trim((string)($postData['phone'] ?? '')),
        'pronouns' => sanitizeText($postData['pronouns'] ?? ''),
        'github_handle' => trim((string)($postData['github_handle'] ?? '')) ?: null,
        'status' => $postData['status'] ?? 'Active',
        'role' => $postData['role'] ?? '',
        'director' => sanitizeText($postData['director'] ?? ''),
        'role_level' => isset($postData['role_level']) ? (int) $postData['role_level'] : null,
        'contractor_org' => trim((string)($postData['contractor_org'] ?? '')) ?: null,
        'email_notification_mode' => $notificationMode,
    ];

    if (!$isAdmin) {
        // Read snake_case (Phase E migrated callers) with PascalCase fallback
        // for any straggler that still passes view-shaped rows.
        $resolved['name'] = $currentPerson['name'] ?? $currentPerson['Name'] ?? $resolved['name'];
        $resolved['email'] = $currentPerson['email'] ?? $currentPerson['Email'] ?? $resolved['email'];
        $resolved['title'] = $currentPerson['title'] ?? $currentPerson['Title'] ?? $resolved['title'];
        $resolved['status'] = null;
        $resolved['role'] = null;
        $resolved['director'] = null;
        $resolved['role_level'] = null;
        $resolved['contractor_org'] = null;
    }

    if (!$isSuper) {
        $resolved['role_level'] = null;
    }

    return $resolved;
}

function validateProfilePhotoDimensions(?array $imageInfo, int $maxDimension = 6000, int $maxPixels = 25000000): ?string
{
    if (!$imageInfo) {
        return 'Could not read image dimensions.';
    }

    $width = (int)($imageInfo[0] ?? 0);
    $height = (int)($imageInfo[1] ?? 0);
    if ($width > $maxDimension || $height > $maxDimension || ($width * $height) > $maxPixels) {
        return 'Image dimensions are too large.';
    }

    return null;
}
