<?php

/** Validation shared by wizard steps and the final submission guard. */

const ELM_DESCRIPTION_MAX_LENGTH = 254;

/** @param list<array<string,mixed>> $platforms */
function courseRequestPlatformIsValid(mixed $platformId, array $platforms): bool
{
    // Registration platform is optional; a selected value must be a real lookup ID.
    return is_string($platformId)
        && ($platformId === '' || in_array($platformId, array_column($platforms, 'id'), true));
}

/** @param array<string,mixed> $draft */
function courseRequestDescriptionError(array $draft): ?string
{
    if (($draft['platform_id'] ?? '') !== 'psa-learning-system') {
        return null;
    }
    // Match textarea maxlength and EasyMDE's JS length (UTF-16 code units),
    // not UTF-8 bytes. Normalize HTTP form CRLF to the editor's LF first.
    $description = str_replace(["\r\n", "\r"], "\n", (string)($draft['course_description'] ?? ''));
    $length = strlen(mb_convert_encoding($description, 'UTF-16LE', 'UTF-8')) / 2;
    return $length > ELM_DESCRIPTION_MAX_LENGTH
        ? 'Course description must be 254 characters or fewer for PSA Learning System courses, including spaces.'
        : null;
}
