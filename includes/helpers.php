<?php

/**
 * Generic helper functions used across the application.
 *
 * Auto-loaded via config.php.
 */

/**
 * Resolve a class location for display.
 *
 * For webinars, parses the WebinarLink to detect the platform (Teams, Zoom, etc.)
 * and returns that instead of the physical venue. For classroom/other delivery
 * methods, returns the venue name and city.
 *
 * @param array $class Class record with DeliveryMethod, WebinarLink, and either snake_case venues fields (venue_name, city) from a JOIN or the classes snapshot columns (VenueName, VenueCity)
 * @return string Display-ready location string
 */
/**
 * Short display name: first name + last initial.
 * e.g., "Allan Haggett" → "Allan H.", "Barb Quelch" → "Barb Q."
 *
 * @param array $person Person record (uses displayName() then truncates)
 * @return string
 */
function shortName(array $person): string
{
    $full = displayName($person);
    $parts = explode(' ', $full);
    if (count($parts) < 2) {
        return $full;
    }
    $last = array_pop($parts);
    return implode(' ', $parts) . ' ' . mb_substr($last, 0, 1) . '.';
}

function classLocation(array $class): string
{
    $method = strtolower($class['delivery_method'] ?? $class['DeliveryMethod'] ?? '');
    $link = $class['webinar_link'] ?? $class['WebinarLink'] ?? '';

    if (str_contains($method, 'webinar') || str_contains($method, 'virtual')) {
        if ($link) {
            if (str_contains($link, 'teams.microsoft.com')) {
                return 'Microsoft Teams';
            }
            if (str_contains($link, 'zoom.us')) {
                return 'Zoom';
            }
            if (str_contains($link, 'unite.gov.bc.ca')) {
                return 'Skype for Business';
            }
            return 'Online';
        }
        return 'Online (no link)';
    }

    if (str_contains($method, 'elearning') || str_contains($method, 'e-learning')) {
        return 'Self-paced';
    }

    $venue = $class['venue_name'] ?? $class['VenueName'] ?? '';
    $city = $class['venue_city'] ?? $class['city'] ?? $class['VenueCity'] ?? '';

    if ($venue && $city) {
        return $venue . ', ' . $city;
    }
    return $venue ?: $city ?: 'TBD';
}

/**
 * Validate that a URL is an absolute HTTP(S) link.
 *
 * Rejects active-content or local schemes such as javascript:, data:, and file:.
 */
/**
 * Prefix a CSV cell value to prevent formula injection in spreadsheet apps.
 */
function csvSafe(string $value): string
{
    if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value)) {
        return "\t" . $value;
    }
    return $value;
}

/**
 * Apply csvSafe() to every value in an array (for use with fputcsv rows).
 */
function csvSafeRow(array $row): array
{
    return array_map(fn($v) => is_string($v) ? csvSafe($v) : $v, $row);
}

/**
 * Render a small info-icon link to an in-app documentation page.
 *
 * $docPath is a path under the docs/ tree, e.g. "docs/guides/open-access.md".
 * The link opens the documentation viewer in a new tab so users don't lose their place.
 */
function docInfoIcon(string $docPath, string $label = 'View documentation'): string
{
    $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
    $url = $base . '/documentation/github-doc.php?path=' . urlencode($docPath);
    $labelEsc = htmlspecialchars($label, ENT_QUOTES);
    return '<a href="' . $url . '" target="_blank" rel="noopener"'
        . ' class="doc-info-icon text-body-secondary text-decoration-none ms-1 align-middle"'
        . ' title="' . $labelEsc . '" aria-label="' . $labelEsc . '">'
        . '<i class="bi bi-info-circle" aria-hidden="true"></i>'
        . '</a>';
}

/**
 * If a course's effective date is a valid ISO (Y-m-d) date still in the future,
 * return it; otherwise return null. Null covers empty values, today/past dates,
 * and any legacy free-text that can't be parsed as a real date — i.e. "no
 * pending-effective gate applies". Used to keep activation, HUB publishing, and
 * the course-page banner consistent on what counts as "not yet effective".
 */
function pendingEffectiveDate(?string $effectiveDate): ?string
{
    $value = trim((string)$effectiveDate);
    if ($value === '') {
        return null;
    }
    $parsed = DateTime::createFromFormat('!Y-m-d', $value);
    if (!$parsed || $parsed->format('Y-m-d') !== $value) {
        return null;
    }
    return $parsed > new DateTime('today') ? $value : null;
}

function isSafeExternalUrl(string $url): bool
{
    $url = trim($url);
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
        return false;
    }

    $parts = parse_url($url);
    $scheme = strtolower($parts['scheme'] ?? '');
    $host = $parts['host'] ?? '';

    if (!in_array($scheme, ['http', 'https'], true)) {
        return false;
    }

    return $host !== '';
}

/**
 * Announce a status message to assistive technology after an htmx in-place swap
 * (WCAG 4.1.3 Status Messages).
 *
 * htmx DOM swaps update content without a page load, so a screen-reader user is
 * not told what changed unless focus moves there (and even then, only the
 * focused element is read). This emits an out-of-band update that htmx swaps
 * into the persistent polite live region `#a11y-live` (rendered once in
 * includes/footer.php), so the change is announced without stealing focus.
 *
 * Call it ONLY inside an htmx response branch (i.e. when `$_SERVER['HTTP_HX_REQUEST']`
 * is set) — htmx scans the whole response for `hx-swap-oob` elements. The live
 * region is polite, so the announcement queues after any focus-move speech
 * (e.g. the tab that htmx re-focuses after the swap). Echoes nothing meaningful
 * on a non-htmx render, so guard the call site rather than relying on this.
 */
function htmxAnnounce(string $message): void
{
    echo '<span hx-swap-oob="innerHTML:#a11y-live">'
        . htmlspecialchars($message, ENT_QUOTES)
        . '</span>';
}

/**
 * Pick the Bootstrap background class for an enrollment progress bar.
 *
 * Past or far-out classes can be shown neutral via $isUpcoming; otherwise the color
 * reflects health: below min = danger, within 10% of max above min = warning,
 * else success.
 *
 * @param int  $enrollment Enrolled + reserved seats
 * @param int  $min        Minimum enrollment (0 if unset)
 * @param int  $max        Maximum enrollment (0 if unset)
 * @param bool $isUpcoming Whether the class is within the upcoming window
 * @return string Bootstrap bg-* class
 */
function enrollmentProgressClass(int $enrollment, int $min, int $max, bool $isUpcoming): string
{
    if (!$isUpcoming) {
        return 'bg-primary';
    }
    if ($min && $enrollment < $min) {
        return 'bg-danger';
    }
    if ($min && $max && $enrollment < $min + (int)ceil($max * 0.1)) {
        return 'bg-warning';
    }
    return 'bg-success';
}
