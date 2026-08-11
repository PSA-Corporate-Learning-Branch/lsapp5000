<?php

declare(strict_types=1);

/**
 * Shared, side-effect-free helpers for the ELM/PeopleSoft sync pipeline.
 *
 * Extracted from the procedural sync scripts (process.php, elm-course-sync.php)
 * so the pure transformation logic is unit-testable and strict-typed. The
 * scripts themselves stay thin: they require this file and call these helpers.
 */

/**
 * Slugify a course name for URLs / identifiers: lowercase, non-alphanumerics
 * collapsed to single dashes, trimmed of leading/trailing dashes.
 */
function generateSlug(string $text): string
{
    $text = strtolower($text);
    $text = preg_replace('/[^a-z0-9-]+/', '-', $text) ?? '';
    $text = preg_replace('/-+/', '-', $text) ?? '';
    return trim($text, '-');
}

/**
 * Canonicalise an ELM delivery-method label (Stage 2 / elm-course-sync).
 * Returns '' for an empty/blank input.
 */
function normalizeDeliveryMethod(?string $method): string
{
    $value = trim((string) $method);
    if ($value === '') {
        return '';
    }

    $normalized = strtolower($value);

    if (strpos($normalized, 'curated pathway') !== false) {
        return 'Curated Pathway';
    }

    if (strpos($normalized, 'virtual') !== false || strpos($normalized, 'online') !== false) {
        return 'Virtual';
    }

    if (
        strpos($normalized, 'moodle') !== false ||
        strpos($normalized, 'elearn') !== false ||
        strpos($normalized, 'self-paced') !== false ||
        strpos($normalized, 'self directed') !== false
    ) {
        return 'eLearning';
    }

    if (strpos($normalized, 'class') !== false || strpos($normalized, 'person') !== false) {
        return 'Classroom';
    }

    if (strpos($normalized, 'webinar') !== false) {
        return 'Webinar';
    }

    if (strpos($normalized, 'blend') !== false) {
        return 'Blended';
    }

    return ucwords($normalized);
}

/**
 * Canonicalise an ELM delivery-method label (Stage 1 / process.php).
 * Distinct mapping/order from normalizeDeliveryMethod() by design — kept as a
 * separate stage-1 transform. Returns '' for an empty/blank input.
 */
function convertDeliveryMethod(?string $method): string
{
    $value = trim($method ?? '');
    if ($value === '') {
        return '';
    }

    $normalized = strtolower($value);

    if (strpos($normalized, 'curated pathway') !== false) {
        return 'Curated Pathway';
    }

    if (strpos($normalized, 'webinar') !== false) {
        return 'Webinar';
    }

    if (strpos($normalized, 'virtual') !== false) {
        return 'Virtual';
    }

    if (
        strpos($normalized, 'moodle') !== false ||
        strpos($normalized, 'self-directed') !== false ||
        strpos($normalized, 'self-paced') !== false ||
        strpos($normalized, 'scheduled learning activities') !== false ||
        strpos($normalized, 'elearn') !== false
    ) {
        return 'eLearning';
    }

    if (strpos($normalized, 'blended') !== false) {
        return 'Blended';
    }

    return ucwords($normalized);
}

/**
 * Collapse runs of the given characters (default: control + whitespace bytes
 * \x00-\x20) to a single replacement, then trim them from both ends.
 *
 * $what is a regex character-class fragment. Both the collapse and the
 * end-trim use it as a regex: the original passed it to trim(), whose second
 * argument is a *character list* — "\x00-\x20" read as the five literal
 * characters `\` `x` `0` `-` `2`, silently eating them off course names
 * ("Coaching Essentials Part 2" → "Coaching Essentials Part ") (#397).
 */
function trim_all(string $str, ?string $what = null, string $with = ' '): string
{
    $what = $what ?? "\\x00-\\x20";
    $str = (string) preg_replace("/[{$what}]+/", $with, $str);
    return (string) preg_replace("/^[{$what}]+|[{$what}]+\$/", '', $str);
}

/**
 * Strict change detection for sync field comparison. Intentionally `mixed`:
 * it compares native-int DB ids against int feed ids AND string text fields,
 * using `!==` so type AND value must match.
 */
function hasFieldChanged(mixed $oldValue, mixed $newValue): bool
{
    return $oldValue !== $newValue;
}

/**
 * Render a field value for the sync change log: `(null)` for null, the value
 * as a string otherwise, truncated to 97 chars + ellipsis past 100.
 *
 * Casting to string before strlen()/substr() is load-bearing: change-log
 * values include native-int columns (delivery_method_id, topic_id, …), which
 * would fatal under declare(strict_types=1) if passed to strlen() raw.
 */
function formatSyncChangeValue(int|float|string|null $value): string
{
    if ($value === null) {
        return '(null)';
    }
    $str = (string) $value;
    return strlen($str) > 100 ? substr($str, 0, 97) . '...' : $str;
}
