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
 * Render the shared people-assignment picker (issue #108).
 *
 * Progressive enhancement: a text input drives an htmx typeahead
 * (components/people-search.php) whose results set a hidden `people.id` field.
 * Without JS, a `<noscript>` `<select>` of scoped people (option value =
 * people.id) is the fallback — placed AFTER the hidden field and given the same
 * name so PHP's last-duplicate-scalar-wins makes the chosen id win, while the
 * inert noscript never submits when JS is on. Either way the consuming form
 * handler reads the hidden `{name}` (a people.id) first, then `{name}_q` (a typed
 * idir) as a legacy fallback — pass whichever is non-empty to resolvePersonId().
 *
 * No native `required` is ever emitted on the text input or hidden field: the
 * search box is not the value (the chip / hidden field is), so a native required
 * there would block valid submits (an empty search box after a pick) and is not
 * honored on hidden inputs. Requiredness is enforced server-side and, for no-JS,
 * via `required` on the `<noscript>` `<select>` (which has an empty placeholder
 * option) — but only when the picker has no external alternative path.
 *
 * When `allow_external` is true an "Add someone external" disclosure exposes
 * `{name}_ext_name` / `{name}_ext_email`; the handler should call
 * findOrCreateExternalPerson() when no existing person was picked.
 *
 * @param PDO   $db
 * @param array $opts {
 *   name: string (required) — POST field carrying the chosen people.id,
 *   scope?: 'active'|'all'|'branch:<x>' (default 'active'),
 *   allow_external?: bool (default false),
 *   preselected?: array{id:int,name:string}|null,
 *   label?: string,
 *   placeholder?: string,
 *   required?: bool (default false),
 *   search_url?: string,
 * }
 * @return string HTML to drop inside an existing <form>.
 */
function peoplePickerField(PDO $db, array $opts): string
{
    $name = (string)($opts['name'] ?? '');
    if ($name === '') {
        throw new InvalidArgumentException('peoplePickerField requires a "name".');
    }
    $scope = (string)($opts['scope'] ?? 'active');
    $allowExternal = (bool)($opts['allow_external'] ?? false);
    $label = (string)($opts['label'] ?? 'Person');
    $placeholder = (string)($opts['placeholder'] ?? 'Type a name…');
    $required = (bool)($opts['required'] ?? false);
    $preselected = $opts['preselected'] ?? null;
    $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
    $searchUrl = (string)($opts['search_url'] ?? ($base . '/components/people-search.php'));

    $slug = preg_replace('/[^A-Za-z0-9_-]/', '-', $name);
    $valueId = "pp-{$slug}-value";
    $chipId = "pp-{$slug}-chip";
    $resultsId = "pp-{$slug}-results";
    $selectId = "pp-{$slug}-select";

    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);

    $preId = $preselected['id'] ?? '';
    $chipHtml = '';
    if ($preselected && !empty($preselected['id'])) {
        $chipHtml = peoplePickerChip($name, (int)$preselected['id'], (string)($preselected['name'] ?? ''), $searchUrl);
    }

    // No-JS fallback options (people.id values). includeExternal mirrors the
    // typeahead so an existing external person is re-selectable without JS too.
    $options = searchAssignablePeople($db, '', $scope, $allowExternal, 1000);

    $star = $required ? ' <span class="text-danger" aria-hidden="true">*</span>' : '';

    $html = '<div class="people-picker" id="pp-' . $e($slug) . '-wrap" data-field="' . $e($name) . '">';
    $html .= '<label class="form-label" for="pp-' . $e($slug) . '-q">' . $e($label) . $star . '</label>';
    // Hidden id (set by the htmx choose round-trip). MUST stay before the
    // noscript <select> so the select's value wins via last-duplicate-scalar.
    $html .= '<input type="hidden" name="' . $e($name) . '" id="' . $valueId . '" value="' . $e($preId) . '">';
    $html .= '<div id="' . $chipId . '" class="mb-1">' . $chipHtml . '</div>';
    // htmx typeahead — NO list=/<datalist> (that caused the double dropdown).
    $html .= peoplePickerSearchInput($name, $slug, $scope, $allowExternal, $searchUrl, $placeholder, false);
    $html .= '<div id="' . $resultsId . '" class="list-group people-picker-results mt-1"'
        . ' role="listbox" aria-label="People matching your search"></div>';

    // No-JS fallback: inert text when JS is on; a real control when JS is off.
    $selRequired = ($required && !$allowExternal) ? ' required' : '';
    $html .= '<noscript>';
    $html .= '<label class="form-label" for="' . $selectId . '">' . $e($label) . $star . '</label>';
    $html .= '<select name="' . $e($name) . '" id="' . $selectId . '" class="form-select"' . $selRequired . '>';
    $html .= '<option value="">Choose a person…</option>';
    foreach ($options as $p) {
        $html .= '<option value="' . $e((string)$p['id']) . '">' . $e($p['name'])
            . ($p['title'] ? ' — ' . $e($p['title']) : '') . '</option>';
    }
    $html .= '</select></noscript>';

    if ($allowExternal) {
        $html .= '<details class="mt-2"><summary class="small text-body-secondary">Add someone external</summary>';
        $html .= '<div class="row g-2 mt-1">';
        $html .= '<div class="col"><input type="text" class="form-control form-control-sm" name="'
            . $e($name) . '_ext_name" aria-label="External person full name" placeholder="Full name" autocomplete="off"></div>';
        $html .= '<div class="col"><input type="email" class="form-control form-control-sm" name="'
            . $e($name) . '_ext_email" aria-label="External person email" placeholder="Email" autocomplete="off"></div>';
        $html .= '</div><div class="form-text">Use this only for people who are not in the directory.</div>';
        $html .= '</details>';
    }

    $html .= '</div>';
    return $html;
}

/**
 * Render the people picker's htmx search input (issue #108).
 *
 * Single source of truth for the typeahead text box, so the search endpoint can
 * re-emit it (cleared, via hx-swap-oob) after a pick without the markup drifting.
 * The hx-get URL carries field/scope/allow_external/placeholder so the endpoint
 * can faithfully reconstruct it. Never carries a native `required` (see
 * peoplePickerField docblock).
 */
function peoplePickerSearchInput(
    string $name,
    string $slug,
    string $scope,
    bool $allowExternal,
    string $searchUrl,
    string $placeholder,
    bool $oob = false
): string {
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
    $hxGet = $e($searchUrl) . '?field=' . urlencode($name)
        . '&scope=' . urlencode($scope)
        . '&allow_external=' . ($allowExternal ? '1' : '0')
        . '&placeholder=' . urlencode($placeholder);
    return '<input type="text" class="form-control" id="pp-' . $e($slug) . '-q" name="' . $e($name) . '_q"'
        . ' value="" placeholder="' . $e($placeholder) . '" autocomplete="off"'
        . ' aria-autocomplete="list" aria-controls="pp-' . $e($slug) . '-results"'
        . ' hx-get="' . $hxGet . '" hx-trigger="keyup changed delay:250ms"'
        . ' hx-target="#pp-' . $e($slug) . '-results" hx-swap="innerHTML"'
        . ($oob ? ' hx-swap-oob="true"' : '')
        . '>';
}

/**
 * Render the "chosen person" chip for the people picker (issue #108).
 *
 * Carries a "change" control that clears the selection via htmx. Shared by the
 * initial render (preselected) and the search endpoint's choose response. When
 * $autofocus is true (choose response) the change button takes focus so a
 * keyboard/SR user is not dumped to <body> after the result button is swapped out.
 */
function peoplePickerChip(string $name, int $personId, string $personName, string $searchUrl, bool $autofocus = false): string
{
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
    $slug = preg_replace('/[^A-Za-z0-9_-]/', '-', $name);
    $clear = $e($searchUrl) . '?action=clear&field=' . urlencode($name);
    return '<span class="badge text-bg-primary-subtle border border-primary-subtle d-inline-flex align-items-center gap-1">'
        . '<i class="bi bi-person-fill" aria-hidden="true"></i>' . $e($personName)
        . ' <button type="button" class="btn btn-sm btn-link p-0 lh-1 text-primary-emphasis" aria-label="Change person"'
        . ($autofocus ? ' autofocus' : '')
        . ' hx-get="' . $clear . '" hx-target="#pp-' . $e($slug) . '-wrap" hx-swap="none">'
        . '<i class="bi bi-x-circle" aria-hidden="true"></i></button></span>';
}
