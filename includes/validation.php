<?php

/**
 * Input Validation Helpers
 *
 * Reusable validation functions that return field-specific error messages.
 * These complement sanitizeText() (which normalizes) — validation checks
 * that values meet business rules before storage.
 *
 * Usage:
 *   $errors = requireFields($data, ['name' => 'Name', 'email' => 'Email']);
 *   // returns ['Name is required.'] if $data['name'] is empty
 */

/**
 * Check that required fields are present and non-empty.
 *
 * @param array $data        Associative array of field values
 * @param array $fields      Map of field_key => display label
 * @return string[] Array of error messages (empty = all present)
 */
function requireFields(array $data, array $fields): array
{
    $errors = [];
    foreach ($fields as $key => $label) {
        $value = $data[$key] ?? '';
        if (is_string($value)) {
            $value = trim($value);
        }
        if ($value === '' || $value === null) {
            $errors[] = "$label is required.";
        }
    }
    return $errors;
}

/**
 * Validate and cast an integer value with optional min/max bounds.
 *
 * @return int|null Clean integer, or null if invalid
 */
function validateInt(mixed $value, ?int $min = null, ?int $max = null): ?int
{
    if ($value === '' || $value === null) {
        return null;
    }
    $filtered = filter_var($value, FILTER_VALIDATE_INT);
    if ($filtered === false) {
        return null;
    }
    if ($min !== null && $filtered < $min) {
        return null;
    }
    if ($max !== null && $filtered > $max) {
        return null;
    }
    return $filtered;
}

/**
 * Validate an email address.
 *
 * @return string|null Cleaned email, or null if invalid
 */
function validateEmail(string $value): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $filtered = filter_var($value, FILTER_VALIDATE_EMAIL);
    return $filtered !== false ? $filtered : null;
}

/**
 * Validate a URL is a safe external HTTP(S) link.
 * Wraps isSafeExternalUrl() from helpers.php.
 *
 * @return string|null Trimmed URL, or null if invalid
 */
function validateUrl(string $value): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    return isSafeExternalUrl($value) ? $value : null;
}

/**
 * Validate an integer range pair (min/max enrollment, etc.).
 *
 * @return string[] Array of error messages
 */
function validateIntRange(int $min, int $max, string $minLabel, string $maxLabel): array
{
    $errors = [];
    if ($min < 0) {
        $errors[] = "$minLabel cannot be negative.";
    }
    if ($max < 0) {
        $errors[] = "$maxLabel cannot be negative.";
    }
    if ($max > 0 && $min > 0 && $max < $min) {
        $errors[] = "$maxLabel must be greater than or equal to $minLabel.";
    }
    return $errors;
}
