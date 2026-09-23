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
 * Build a standardized person array from an associative array created by
 * database query where the fields are aliased/prefixed (eg assignee_name,
 * assignee_idir). This then allows the result to be passed to functions
 * that expect the people table columns as the keys.
 *
 * @param array<string>     $person    A fetched row containing prefixed person columns
 * @param string            $prefix The alias prefix used in the SELECT (e.g. 'assignee_')
 * @return array<string>            Person array with the expected keys/column names
 */
function personFromPrefix(array $person, string $prefix): array
{
    return [
        'name'           => $person[$prefix . 'name'] ?? '',
        'preferred_name' => $person[$prefix . 'preferred_name'] ?? '',
        'last_name'      => $person[$prefix . 'last_name'] ?? '',
        'idir'           => $person[$prefix . 'idir'] ?? ''
    ];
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
 * Render a small "get help" (?) icon next to a UI element that, on click, shows
 * an in-place preview of what the thing is, with a link to the full docs.
 *
 * $docPath is a path under the docs/ tree, e.g. "docs/guides/open-access.md".
 *
 * Uses the native HTML Popover API — no JavaScript and no Bootstrap needed. The
 * trigger is a <button popovertarget>; the platform handles opening, Escape and
 * click-away dismissal, one-open-at-a-time, and (with CSS anchor positioning)
 * placing the preview beside the icon. The preview is a phrasing-level <span> so
 * it is valid inside headings, labels, legends and summaries.
 *
 * Progressive enhancement: this works with the Popover API alone (JavaScript can
 * be off entirely). On the rare browser without Popover API support,
 * assets/js/doc-help.js turns the button back into a plain link to the
 * documentation page using data-doc-help-url. If no blurb is registered for
 * $docPath, the icon renders as a plain link to the docs.
 */
/**
 * Render a small info icon next to a single filter term (a topic, a status, a
 * delivery method) that reveals a one-line description of what that term means
 * (#450).
 *
 * The sibling of docInfoIcon(): same native Popover API, same styling. The
 * difference is where the words come from — the description is passed in (from
 * a taxonomy row, or the hard-coded registry in course_filter_help.php) rather
 * than looked up by docs path. $docPath is optional and only adds the "read the
 * full guide" link beneath it.
 *
 * Progressive enhancement, in three tiers:
 *   1. Popover API (all current browsers) — click opens the description.
 *   2. No Popover API — the description is also in the title attribute, so it
 *      still appears on hover. With $docPath set the icon carries
 *      data-doc-help-url, so doc-help.js rewrites it into a plain link to that
 *      page; without one there is nothing to link to, so the attribute is
 *      omitted and doc-help.js leaves the button alone.
 *   3. No CSS at all — the description is plain text in the document.
 *
 * PLACEMENT: render this as a SIBLING of the term's <label>, never inside it.
 * A <button> inside <label for="..."> toggles the associated checkbox on every
 * click, so putting the icon in the label would make reading the description
 * silently change the filter. (Same family of mistake as #389, where a button
 * inside <summary> tripped axe's nested-interactive rule.)
 *
 * Returns an empty string when there is no description, so callers can render
 * unconditionally over a mixed set of terms.
 */
function termInfoIcon(string $term, string $text, string $docPath = ''): string
{
    $text = trim($text);
    if ($text === '') {
        return '';
    }

    static $seq = 0;
    // Per-request token, for the same reason docInfoIcon() has one: an htmx
    // partial is a separate request with its own counter, so without this its
    // ids would collide with the page it is swapped into.
    static $token = null;
    if ($token === null) {
        $token = bin2hex(random_bytes(3));
    }

    $seq++;
    $id = 'term-help-' . $token . '-' . $seq;

    // A distinct accessible name per icon. Thirty-seven buttons all called
    // "Get help" is a screen-reader list of identical rows; "About Leadership"
    // is navigable.
    $label = 'About ' . $term;
    $labelEsc = htmlspecialchars($label, ENT_QUOTES);
    $termEsc = htmlspecialchars($term, ENT_QUOTES);
    $textEsc = htmlspecialchars($text, ENT_QUOTES);

    // When a docs page is supplied the icon carries data-doc-help-url, exactly
    // like docInfoIcon(): on a browser with no Popover API, doc-help.js then
    // rewrites the button into a plain link to that page instead of leaving an
    // inert control. Without a docs page there is nothing to link to, so the
    // attribute is omitted and doc-help.js leaves the button alone — the title
    // attribute carries the description in that case.
    $docAttr = '';
    $moreLink = '';
    // A "?" promises somewhere to go; an "i" just labels a description. Pick the
    // glyph from whether there is actually a guide behind it.
    $glyph = $docPath !== '' ? 'bi-question-circle' : 'bi-info-circle';
    if ($docPath !== '') {
        $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
        $url = $base . '/documentation/github-doc.php?path=' . urlencode($docPath);
        $urlEsc = htmlspecialchars($url, ENT_QUOTES);
        $docAttr = ' data-doc-help-url="' . $urlEsc . '"';
        $moreLink = '<a class="doc-help-pop__more" href="' . $urlEsc . '" target="_blank" rel="noopener">'
            . '<i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Read the full guide'
            . '<span class="doc-help-pop__newtab">Opens in a new tab</span></a>';
    }

    $button = '<button type="button" popovertarget="' . $id . '"'
        . ' class="doc-info-icon term-info-icon text-body-secondary align-middle"'
        . $docAttr
        . ' title="' . $textEsc . '" aria-label="' . $labelEsc . '">'
        . '<i class="bi ' . $glyph . '" aria-hidden="true"></i>'
        . '</button>';

    $popover = '<span popover id="' . $id . '" class="doc-help-pop">'
        . '<span class="doc-help-pop__title">' . $termEsc . '</span>'
        . '<span class="doc-help-pop__text">' . $textEsc . '</span>'
        . $moreLink
        . '</span>';

    return $button . $popover;
}

function docInfoIcon(string $docPath, string $label = 'Get help'): string
{
    static $seq = 0;
    // Per-request random token so ids stay unique even when an htmx partial (a
    // separate request, with its own counter) is swapped into a page that
    // already has help icons — otherwise popovertarget/getElementById collide.
    static $token = null;
    if ($token === null) {
        $token = bin2hex(random_bytes(3));
    }

    $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
    $url = $base . '/documentation/github-doc.php?path=' . urlencode($docPath);
    $urlEsc = htmlspecialchars($url, ENT_QUOTES);
    $labelEsc = htmlspecialchars($label, ENT_QUOTES);

    $entry = function_exists('docHelpEntry') ? docHelpEntry($docPath) : null;

    // No preview available: fall back to a plain link to the documentation page.
    if ($entry === null) {
        return '<a href="' . $urlEsc . '" target="_blank" rel="noopener"'
            . ' class="doc-info-icon text-body-secondary text-decoration-none ms-1 align-middle"'
            . ' title="' . $labelEsc . '" aria-label="' . $labelEsc . '">'
            . '<i class="bi bi-question-circle" aria-hidden="true"></i>'
            . '</a>';
    }

    $seq++;
    $id = 'doc-help-' . $token . '-' . $seq;
    $titleEsc = htmlspecialchars($entry['title'], ENT_QUOTES);
    $blurbEsc = htmlspecialchars($entry['blurb'], ENT_QUOTES);

    // Trigger. type="button" so it never submits a surrounding form;
    // data-doc-help-url is the no-Popover-API fallback used by doc-help.js, which
    // also positions the preview beside this button (see doc-help.js).
    $button = '<button type="button" popovertarget="' . $id . '"'
        . ' class="doc-info-icon text-body-secondary ms-1 align-middle"'
        . ' data-doc-help-url="' . $urlEsc . '"'
        . ' title="' . $labelEsc . '" aria-label="' . $labelEsc . '">'
        . '<i class="bi bi-question-circle" aria-hidden="true"></i>'
        . '</button>';

    // Preview: phrasing-content only so the element is valid wherever the icon
    // is placed. Shown in the top layer, so it is never clipped by overflow.
    $popover = '<span popover id="' . $id . '" class="doc-help-pop">'
        . '<span class="doc-help-pop__title">' . $titleEsc . '</span>'
        . '<span class="doc-help-pop__text">' . $blurbEsc . '</span>'
        . '<a class="doc-help-pop__more" href="' . $urlEsc . '" target="_blank" rel="noopener">'
        . '<i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Read the full guide'
        . '<span class="doc-help-pop__newtab">Opens in a new tab</span></a>'
        . '</span>';

    return $button . $popover;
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
 * Server output is a native `<select>` of scoped people (option value =
 * people.id) + an "Add" submit button, wrapped in a `<people-picker>` custom
 * element. With JS, assets/js/people-picker.js upgrades it into a searchable
 * combobox that adds the chosen person in ONE click by submitting the
 * surrounding form (htmx does the partial swap when the form is hx-post).
 * With JS off, the native `<select>` + Add button is a fully working picker —
 * the form submits the same `people.id` either way.
 *
 * The consuming `<form>` supplies the action + CSRF (and any extra required
 * fields, e.g. a role select). For a no-reload add, give the form hx-post +
 * hx-target to a section the page re-renders as an htmx fragment (see course.php
 * / class.php). The handler reads `{name}` (a people.id) — pass it through
 * resolvePersonId(), which also accepts a legacy idir.
 *
 * When `allow_external` is true an "Add someone external" disclosure exposes
 * `{name}_ext_name` / `{name}_ext_email` with its own submit; the handler should
 * call findOrCreateExternalPerson() when no existing person was picked.
 *
 * Option meanings: name (required) — POST field carrying the chosen people.id;
 * scope — 'active' | 'all' | 'branch:<x>' (default 'active'); allow_external —
 * show the external-person disclosure (default false); label/placeholder — combobox
 * text; required — visible/native required (default false); submit_label — Add
 * button text (default 'Add'); selected — a people.id to pre-select (current
 * assignee on an edit form); auto_submit — submit the form on selection (default
 * true; set false to embed in a wizard step / edit form); show_submit — render the
 * picker's own Add button (default true; set false when the parent form has its
 * own submit); id_suffix — disambiguate ids for repeated-name pickers (one per
 * row); label_sr_only — render the label visually hidden (compact repeated rows).
 *
 * @param PDO $db
 * @param array{
 *     name?: string,
 *     scope?: string,
 *     allow_external?: bool,
 *     label?: string,
 *     placeholder?: string,
 *     required?: bool,
 *     submit_label?: string,
 *     selected?: int|string,
 *     auto_submit?: bool,
 *     show_submit?: bool,
 *     id_suffix?: int|string,
 *     label_sr_only?: bool,
 *     clearable?: bool
 * } $opts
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
    $submitLabel = (string)($opts['submit_label'] ?? 'Add');
    // Embedded mode: when the picker lives inside a larger form (a wizard step or
    // an edit form) the surrounding form owns the submit. auto_submit=false stops
    // the combobox from submitting on selection; show_submit=false drops the
    // picker's own Add button so only the parent's Continue/Save button remains.
    $autoSubmit = (bool)($opts['auto_submit'] ?? true);
    $showSubmit = (bool)($opts['show_submit'] ?? true);
    $selectedId = (string)($opts['selected'] ?? '');
    // id_suffix disambiguates the element ids when several pickers share one name
    // (repeated rows, e.g. team_members[]). label_sr_only keeps the label for
    // assistive tech but visually hidden, for compact repeated rows.
    $idSuffix = (string)($opts['id_suffix'] ?? '');
    $labelSrOnly = (bool)($opts['label_sr_only'] ?? false);

    $slug = preg_replace('/[^A-Za-z0-9_-]/', '-', $name . ($idSuffix !== '' ? "-{$idSuffix}" : ''));
    $selectId = "pp-{$slug}-select";

    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);

    // Scoped candidates rendered as <option>s — these are both the no-JS control
    // and the data the JS combobox filters client-side (no search endpoint).
    $options = searchAssignablePeople($db, '', $scope, $allowExternal, 1000);

    // A pre-selected person (e.g. the current assignee on an edit form) may fall
    // outside the scope (inactive, etc.); make sure they still appear and select.
    if ($selectedId !== '' && ctype_digit($selectedId)) {
        $inList = false;
        foreach ($options as $p) {
            if ((string)$p['id'] === $selectedId) {
                $inList = true;
                break;
            }
        }
        if (!$inList) {
            $sel = $db->prepare('SELECT id, idir, name, preferred_name, last_name, title, is_external '
                . 'FROM people WHERE id = ?');
            $sel->execute([(int)$selectedId]);
            $row = $sel->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                array_unshift($options, [
                    'id' => (int)$row['id'],
                    'idir' => (string)$row['idir'],
                    'name' => displayName($row),
                    'title' => $row['title'] !== null ? (string)$row['title'] : null,
                    'is_external' => (int)$row['is_external'],
                ]);
            }
        }
    }

    $star = $required ? ' <span class="text-danger" aria-hidden="true">*</span>' : '';
    // Native required is safe to enforce only when there's no external alternative.
    $selRequired = ($required && !$allowExternal) ? ' required' : '';
    $autoAttr = $autoSubmit ? '' : ' data-autosubmit="off"';
    // A not-required picker can be cleared back to "unassigned": the native
    // <select> already offers the empty option, but the JS combobox only wrote a
    // value on choose(), so clearing the text left the old id selected and it got
    // re-submitted. data-clearable tells people-picker.js to expose a clear
    // affordance and reset the <select> to '' when emptied (#293). Defaults to
    // the field's required intent (not the <select>'s native attribute, which is
    // dropped for external-capable pickers); callers with their own remove UI
    // (the multi-picker rows) pass clearable=false to suppress it.
    $clearable = array_key_exists('clearable', $opts) ? (bool)$opts['clearable'] : !$required;
    $clearAttr = $clearable ? ' data-clearable="1"' : '';

    $labelClass = $labelSrOnly ? 'form-label visually-hidden' : 'form-label';
    $html = '<people-picker class="people-picker d-block mb-1" data-placeholder="' . $e($placeholder) . '"'
        . $autoAttr . $clearAttr . '>';
    $html .= '<label class="' . $labelClass . '" for="' . $selectId . '">' . $e($label) . $star . '</label>';
    $html .= '<div class="input-group input-group-sm">';
    $html .= '<select name="' . $e($name) . '" id="' . $selectId . '" class="form-select"' . $selRequired
        . ' aria-label="' . $e($label) . '">';
    $html .= '<option value="">Choose a person…</option>';
    foreach ($options as $p) {
        $isSel = ($selectedId !== '' && (string)$p['id'] === $selectedId) ? ' selected' : '';
        $html .= '<option value="' . $e((string)$p['id']) . '"' . $isSel . '>' . $e($p['name'])
            . ($p['title'] ? ' — ' . $e($p['title']) : '') . '</option>';
    }
    $html .= '</select>';
    if ($showSubmit) {
        $html .= '<button type="submit" class="btn btn-outline-success" data-pp-add>' . $e($submitLabel) . '</button>';
    }
    $html .= '</div>';

    if ($allowExternal) {
        $html .= '<details class="mt-2"><summary class="small text-body-secondary">Add someone external</summary>';
        $html .= '<div class="row g-2 mt-1">';
        $html .= '<div class="col"><input type="text" class="form-control form-control-sm" name="'
            . $e($name) . '_ext_name" aria-label="External person full name" placeholder="Full name" autocomplete="off"></div>';
        $html .= '<div class="col"><input type="email" class="form-control form-control-sm" name="'
            . $e($name) . '_ext_email" aria-label="External person email" placeholder="Email" autocomplete="off"></div>';
        $html .= '</div><div class="form-text mb-1">Use this only for people who are not in the directory.</div>';
        $html .= '<button type="submit" class="btn btn-sm btn-outline-success">Add external person</button>';
        $html .= '</details>';
    }

    $html .= '</people-picker>';
    return $html;
}

/**
 * Searchable documentation-page picker, mirroring peoplePickerField(): a native
 * <select> of all mirrored docs (the no-JS fallback) wrapped in a <doc-picker>
 * element that assets/js/doc-picker.js upgrades into a filterable combobox.
 * Submits the chosen github_docs.path as the field named by $opts['name'].
 *
 * @param array{name?:string,label?:string,placeholder?:string,submit_label?:string,exclude?:list<string>} $opts
 */
function docPickerField(PDO $db, array $opts): string
{
    $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
    $name = (string)($opts['name'] ?? 'doc_path');
    $label = (string)($opts['label'] ?? 'Documentation page');
    $placeholder = (string)($opts['placeholder'] ?? 'Search documentation…');
    $submitLabel = (string)($opts['submit_label'] ?? 'Add');
    $exclude = array_map('strval', (array)($opts['exclude'] ?? []));
    $excludeSet = array_flip($exclude);
    $selectId = 'doc-picker-' . substr(md5($name . '|' . implode(',', $exclude)), 0, 8);

    // Archived pages (docs/archive/…) are invisible in-app — never offer them.
    $rows = $db->query(
        "SELECT path, title FROM github_docs WHERE path NOT LIKE 'docs/archive/%' ORDER BY title COLLATE NOCASE"
    )->fetchAll(PDO::FETCH_ASSOC);

    $html = '<doc-picker class="doc-picker d-block" data-placeholder="' . $e($placeholder) . '">';
    $html .= '<label class="form-label visually-hidden" for="' . $selectId . '">' . $e($label) . '</label>';
    $html .= '<div class="input-group input-group-sm">';
    $html .= '<select name="' . $e($name) . '" id="' . $selectId . '" class="form-select" aria-label="' . $e($label) . '" required>';
    $html .= '<option value="">Choose a documentation page…</option>';
    foreach ($rows as $row) {
        $path = (string)$row['path'];
        if (isset($excludeSet[$path])) {
            continue;
        }
        // Include the path (docs/ stripped) so the combobox filters on filename too.
        $rel = preg_replace('#^docs/#', '', $path) ?? $path;
        $optLabel = (string)$row['title'] . ' — ' . $rel;
        $html .= '<option value="' . $e($path) . '">' . $e($optLabel) . '</option>';
    }
    $html .= '</select>';
    $html .= '<button type="submit" class="btn btn-outline-success">' . $e($submitLabel) . '</button>';
    $html .= '</div></doc-picker>';
    return $html;
}

/**
 * Render a multi-person picker: a set of embedded people-picker rows plus an
 * "add another" control, for assigning several staff to one thing (e.g. a class's
 * facilitators). Each row submits `{name}[]` carrying a people.id; resolve the
 * array with resolvePersonId() per token (setClassFacilitators() already does).
 *
 * The `<people-multi>` custom element (assets/js/people-picker.js) wires Add
 * (clone the pristine row template) and Remove (drop a row). With JS off, the
 * pre-rendered rows (one per current assignee + `blank_rows` empties) are working
 * native selects; Add/Remove are inert and empty rows are simply ignored on save.
 *
 * Option meanings: name (required) — base POST field, rows post `{name}[]`; scope —
 * picker scope (default 'active'); selected_ids — people.ids to pre-fill, one row
 * each; label — group label above the rows; row_label — per-row sr-only label
 * (default 'Person'); add_label — Add button text (default 'Add person');
 * blank_rows — empty rows appended after the pre-filled ones (default 1).
 *
 * @param PDO $db
 * @param array{
 *     name?: string,
 *     scope?: string,
 *     selected_ids?: list<int|string>,
 *     label?: string,
 *     row_label?: string,
 *     add_label?: string,
 *     blank_rows?: int
 * } $opts
 * @return string HTML to drop inside an existing <form>.
 */
function peopleMultiPickerField(PDO $db, array $opts): string
{
    $name = (string)($opts['name'] ?? '');
    if ($name === '') {
        throw new InvalidArgumentException('peopleMultiPickerField requires a "name".');
    }
    $scope = (string)($opts['scope'] ?? 'active');
    $label = (string)($opts['label'] ?? '');
    $rowLabel = (string)($opts['row_label'] ?? 'Person');
    $addLabel = (string)($opts['add_label'] ?? 'Add person');
    $blankRows = max(0, (int)($opts['blank_rows'] ?? 1));
    $selectedIds = $opts['selected_ids'] ?? [];

    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);

    // One row = an embedded picker (no auto-submit, no own button) + a remove button.
    $row = function (string $suffix, $selected) use ($db, $name, $scope, $rowLabel, $e): string {
        $picker = peoplePickerField($db, [
            'name' => $name . '[]',
            'scope' => $scope,
            'label' => $rowLabel,
            'label_sr_only' => true,
            'id_suffix' => $suffix,
            'selected' => $selected,
            'auto_submit' => false,
            'show_submit' => false,
            'clearable' => false, // each row has its own remove button (below)
        ]);
        return '<div class="pm-row d-flex gap-2 align-items-start mb-1">'
            . '<div class="flex-grow-1">' . $picker . '</div>'
            . '<button type="button" class="btn btn-sm btn-outline-danger pm-remove" data-pm-remove'
            . ' aria-label="Remove ' . $e($rowLabel) . '">&times;</button>'
            . '</div>';
    };

    $html = '<people-multi class="people-multi d-block mb-2" data-name="' . $e($name) . '">';
    if ($label !== '') {
        $html .= '<label class="form-label">' . $e($label) . '</label>';
    }
    $html .= '<div class="pm-rows">';
    $i = 0;
    foreach ($selectedIds as $sid) {
        $html .= $row('row' . $i, $sid);
        $i++;
    }
    for ($b = 0; $b < $blankRows; $b++) {
        $html .= $row('row' . $i, '');
        $i++;
    }
    $html .= '</div>';
    // Pristine row template — a custom element inside <template> is inert until
    // cloned into the live DOM, so each added row's picker enhances fresh.
    $html .= '<template class="pm-template">' . $row('tpl', '') . '</template>';
    $html .= '<button type="button" class="btn btn-sm btn-outline-secondary" data-pm-add>'
        . '<i class="bi bi-plus" aria-hidden="true"></i> ' . $e($addLabel) . '</button>';
    $html .= '</people-multi>';
    return $html;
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

/**
 * Normalize a free-text class/course time into canonical 24-hour "HH:MM",
 * or null when the value carries no usable time.
 *
 * Legacy data is messy: zero-padded and unpadded 24h ("09:00", "9:00"),
 * 12-hour with AM/PM in any case/spacing ("10:00AM", "8:30 am", "1:00 p.m."),
 * bare hour-only ("11"), embedded seconds ("09:00:00"), and junk ("N/A", "").
 *
 * Disambiguating a bare value with no AM/PM marker: hours 1–6 are read as
 * afternoon (+12). This is grounded in the real data — every bare low-hour
 * value that exists is an afternoon (e.g. "04:30" end-times meaning 16:30,
 * "1:00" starts meaning 13:00); a class at 1–6 AM does not occur. Hour 0 and
 * 7–23 are taken as-is (a 7am start is more plausible than 7pm), and an
 * explicit AM/PM marker always wins over the heuristic.
 *
 * @param ?string $raw Stored time value (e.g. classes.start_time).
 * @return ?string Canonical "HH:MM" (24h), or null if unparseable/empty.
 */
function parseClassTime(?string $raw): ?string
{
    $s = trim((string)$raw);
    if ($s === '') {
        return null;
    }

    // hour[:min][:sec] with an optional am/pm marker (any case, dots, spacing).
    if (preg_match('/^(\d{1,2})(?::(\d{2}))?(?::\d{2})?\s*(?:([ap])\.?m\.?)?$/i', $s, $m) !== 1) {
        return null;
    }

    $hour = (int)$m[1];
    $min = ($m[2] ?? '') !== '' ? (int)$m[2] : 0;
    $marker = ($m[3] ?? '') !== '' ? strtolower($m[3]) : null;

    if ($marker !== null) {
        // Explicit 12-hour clock: hour must be 1–12.
        if ($hour < 1 || $hour > 12) {
            return null;
        }
        if ($marker === 'a') {
            if ($hour === 12) {
                $hour = 0; // 12am = midnight
            }
        } elseif ($hour !== 12) {
            $hour += 12; // 1–11pm; 12pm stays noon
        }
    } elseif ($hour >= 1 && $hour <= 6) {
        // Bare value: low hours are afternoons in this domain.
        $hour += 12;
    }

    if ($hour < 0 || $hour > 23 || $min < 0 || $min > 59) {
        return null;
    }

    return sprintf('%02d:%02d', $hour, $min);
}

/**
 * Update the specified url query parameter.
 *
 * Updates the specified variable, then re-build and return the query
 * string to maintain any existing values
 *
 * @param string $var the variable being updated
 * @param string $newValue the updated value to set
 *
 * @return string the URL-encoded query string from http_build_query()
 */
function updateQueryString($var, $newValue)
{
    $queryParams = $_GET;
    $queryParams[$var] = $newValue;
    return http_build_query($queryParams);
}

/**
 * Parse owner and repo from a GitHub URL.
 *
 * @param string $url e.g. "https://github.com/PSA-Corporate-Learning-Branch/lsapp5000"
 * @return array{owner: string, repo: string}|null
 */
function parseGitHubRepoUrl(string $url): ?array
{
    if (preg_match('/github\.com\/([^\/]+)\/([^\/?.#]+)/i', $url, $matches)) {
        return ['owner' => $matches[1], 'repo' => rtrim($matches[2], '.git')];
    }
    return null;
}

/**
 * Derive the published folder name from a course's repository URL.
 * The repo name must be a single safe path segment.
 */
function coursePublishSlug(string $repositoryUrl): ?string
{
    $parsed = parseGitHubRepoUrl($repositoryUrl);
    if ($parsed === null) {
        return null;
    }
    $repo = $parsed['repo'];
    if ($repo === '' || $repo === '.' || $repo === '..' || !preg_match('/^[A-Za-z0-9._-]+$/', $repo)) {
        return null;
    }
    return $repo;
}
