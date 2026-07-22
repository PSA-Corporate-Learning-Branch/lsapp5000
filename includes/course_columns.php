<?php

/**
 * Course browse-table column registry and selection helpers.
 *
 * courses.php renders its results table (and its CSV/XLSX exports) from this
 * registry so users can customize which columns appear AND in what order —
 * cols[]/cookie order is display order, rearranged via the header arrows.
 * Selection travels as cols[] GET params (with a cols_set sentinel so
 * "nothing checked" is distinguishable from "not customizing") and persists
 * in the courses_cols cookie. All functions here are pure — no database, no session, no output —
 * so they are unit-testable in isolation.
 *
 * The Course (name) column is locked as the first table column and is
 * deliberately absent from this registry.
 */

// isSafeExternalUrl() — gates the github column's href so a stored javascript:
// URL is never emitted as a link. Pure function; keeps this file standalone-testable.
require_once __DIR__ . '/helpers.php';

/**
 * Canonical registry of togglable columns, in display order.
 *
 * 'sort' is the PascalCase URL sort key understood by courses.php's
 * $sortableColumns whitelist, or null for columns that are not sortable.
 *
 * @return array<string, array{label: string, sort: string|null}>
 */
function courseColumnRegistry(): array
{
    return [
        'method'      => ['label' => 'Method',                'sort' => 'Method'],
        'topic'       => ['label' => 'Topic',                 'sort' => 'Topics'],
        'audience'    => ['label' => 'Audience',              'sort' => 'Audience'],
        'partner'     => ['label' => 'Partner',               'sort' => 'PartnerName'],
        'status'      => ['label' => 'Status',                'sort' => 'Status'],
        'added'       => ['label' => 'Added',                 'sort' => 'Requested'],
        'platform'    => ['label' => 'Registration Platform', 'sort' => 'Platform'],
        'model'       => ['label' => 'Completion Model',      'sort' => 'CompletionModel'],
        'item_code'   => ['label' => 'Item Code',             'sort' => 'ItemCode'],
        'short_name'  => ['label' => 'Short Name',            'sort' => 'CourseShort'],
        'elm_id'      => ['label' => 'ELM Course ID',         'sort' => 'ElmCourseId'],
        'effective'   => ['label' => 'Effective Date',        'sort' => 'EffectiveDate'],
        'modified'    => ['label' => 'Modified',              'sort' => 'ModifiedAt'],
        'enroll'      => ['label' => 'Enrollment',            'sort' => null],
        'hub'         => ['label' => 'LearningHUB',           'sort' => 'HUBInclude'],
        'open_access' => ['label' => 'Open Access',           'sort' => null],
        'persistent'  => ['label' => 'Persistent',            'sort' => null],
        'github'      => ['label' => 'GitHub',                'sort' => null],
    ];
}

/**
 * The out-of-the-box column set (the locked Course column is implicit).
 * The pre-picker table also showed Partner; dropped from the default by
 * request — still available in the picker.
 *
 * @return list<string>
 */
function defaultCourseColumns(): array
{
    return ['method', 'topic', 'audience', 'status', 'added'];
}

/**
 * Whitelist keys against the registry and drop duplicates and non-strings,
 * PRESERVING the given order — submission order is display order, which is
 * what the header arrange-arrows manipulate.
 *
 * @param array<mixed> $keys
 * @return list<string>
 */
function normalizeCourseColumnKeys(array $keys): array
{
    $registry = courseColumnRegistry();
    $ordered = [];
    foreach ($keys as $key) {
        if (is_string($key) && isset($registry[$key]) && !in_array($key, $ordered, true)) {
            $ordered[] = $key;
        }
    }
    return $ordered;
}

/**
 * Swap a visible column with its neighbour. No-op when the key is absent or
 * already at the edge (the locked Course column sits before index 0, so a
 * left move from index 0 has nowhere to go).
 *
 * @param list<string> $keys Currently visible columns, in display order
 * @param 'left'|'right' $direction
 * @return list<string>
 */
function moveCourseColumnKey(array $keys, string $key, string $direction): array
{
    $i = array_search($key, $keys, true);
    if ($i === false) {
        return $keys;
    }
    $j = $direction === 'left' ? $i - 1 : $i + 1;
    if ($j < 0 || $j >= count($keys)) {
        return $keys;
    }
    [$keys[$i], $keys[$j]] = [$keys[$j], $keys[$i]];
    return array_values($keys);
}

/**
 * Order for the picker's checkbox list: currently visible columns first (in
 * display order), then the remaining registry columns in registry order.
 * Because checkbox submission follows DOM order, a newly ticked column lands
 * after the existing selection instead of scrambling it.
 *
 * @param list<string> $selected
 * @return list<string>
 */
function courseColumnPickerOrder(array $selected): array
{
    $rest = [];
    foreach (array_keys(courseColumnRegistry()) as $key) {
        if (!in_array($key, $selected, true)) {
            $rest[] = $key;
        }
    }
    return array_merge($selected, $rest);
}

/**
 * Resolve the column selection for a request.
 *
 * Precedence: an explicit form submission (cols_set sentinel present) wins,
 * then a previously saved cookie, then the defaults. 'customized' tells the
 * caller a fresh choice was submitted and should be persisted to the cookie.
 *
 * @param array<string, mixed> $get The request's $_GET
 * @param string|null $cookieValue Raw courses_cols cookie value, if any
 * @return array{columns: list<string>, customized: bool}
 */
function resolveCourseColumns(array $get, ?string $cookieValue): array
{
    if (isset($get['cols_set'])) {
        $raw = $get['cols'] ?? [];
        $columns = is_array($raw) ? normalizeCourseColumnKeys($raw) : [];
        return ['columns' => $columns, 'customized' => true];
    }

    $fromCookie = decodeCourseColumnsCookie($cookieValue);
    if ($fromCookie !== null) {
        return ['columns' => $fromCookie, 'customized' => false];
    }

    return ['columns' => defaultCourseColumns(), 'customized' => false];
}

/**
 * Encode a column selection for cookie storage. An empty selection (Course
 * column only) is stored as the sentinel 'none' so it is distinguishable
 * from an absent cookie.
 *
 * @param list<string> $keys
 */
function encodeCourseColumnsCookie(array $keys): string
{
    return $keys === [] ? 'none' : implode(',', $keys);
}

/**
 * Decode a stored cookie value. Returns null when the cookie is absent or
 * carries nothing valid (caller falls back to defaults); returns [] for the
 * explicit 'none' sentinel.
 *
 * @return list<string>|null
 */
function decodeCourseColumnsCookie(?string $value): ?array
{
    if ($value === null || $value === '') {
        return null;
    }
    if ($value === 'none') {
        return [];
    }
    $keys = normalizeCourseColumnKeys(explode(',', $value));
    return $keys === [] ? null : $keys;
}

/**
 * Format a stored date(-time) string for table display, tolerating the mixed
 * formats in legacy data.
 */
function courseColumnFormatDate(?string $value): string
{
    $value = (string)$value;
    if ($value === '') {
        return '';
    }
    $ts = strtotime($value);
    return $ts ? date('M j, Y', $ts) : substr($value, 0, 10);
}

/**
 * Format the min/max enrollment pair for display.
 */
function courseColumnFormatEnroll(mixed $min, mixed $max): string
{
    $hasMin = $min !== null && $min !== '';
    $hasMax = $max !== null && $max !== '';
    if ($hasMin && $hasMax) {
        return $min . '–' . $max;
    }
    if ($hasMin) {
        return 'min ' . $min;
    }
    if ($hasMax) {
        return 'max ' . $max;
    }
    return '';
}

/**
 * Render one <td> for a course row. $context carries lookups the row itself
 * doesn't include (currently 'modelNames': completion-model slug => name).
 *
 * @param array<string, mixed> $course
 * @param array{modelNames?: array<string, string>} $context
 */
function renderCourseCell(string $key, array $course, array $context = []): string
{
    $filterLink = function (string $param, string $value, string $label): string {
        return '<a href="courses.php?' . $param . '%5B%5D=' . urlencode($value) . '" class="text-decoration-none">'
            . htmlspecialchars($label) . '</a>';
    };

    // Short-value columns render single-line (text-nowrap) so table auto-layout
    // gives them their content width instead of squishing them into multi-line
    // cells; the Course column absorbs the remaining space and wraps instead.
    switch ($key) {
        case 'method':
            $method = (string)($course['method'] ?? '');
            return '<td class="text-nowrap">' . ($method !== '' ? $filterLink('delivery', $method, $method) : '') . '</td>';

        case 'topic':
            $topic = (string)($course['topic'] ?? '');
            return '<td class="text-nowrap">' . ($topic !== '' ? $filterLink('topics', $topic, $topic) : '') . '</td>';

        case 'audience':
            $audience = (string)($course['audience'] ?? '');
            return '<td class="text-nowrap">' . ($audience !== '' ? $filterLink('audiences', $audience, $audience) : '') . '</td>';

        case 'partner':
            $name = (string)($course['partner_name'] ?? '');
            if ($name === '') {
                return '<td></td>';
            }
            $partnerId = (string)($course['learninghub_partner_id'] ?? '');
            if ($partnerId !== '') {
                return '<td class="text-nowrap">' . $filterLink('partners', $partnerId, $name) . '</td>';
            }
            return '<td class="text-nowrap">' . htmlspecialchars($name) . '</td>';

        case 'status':
            $status = (string)($course['status'] ?? '');
            if ($status === '') {
                return '<td></td>';
            }
            $color = match ($status) {
                'Active' => 'success',
                'Inactive' => 'danger',
                'Requested' => 'warning',
                default => 'secondary',
            };
            return '<td><span class="badge bg-' . $color . '-subtle text-' . $color . '-emphasis">'
                . htmlspecialchars($status) . '</span></td>';

        case 'added':
            return '<td class="small text-body-secondary text-nowrap">'
                . htmlspecialchars(courseColumnFormatDate($course['requested'] ?? null)) . '</td>';

        case 'platform':
            $platform = (string)($course['platform'] ?? '');
            return '<td class="text-nowrap">' . ($platform !== '' ? $filterLink('platforms', $platform, $platform) : '') . '</td>';

        case 'model':
            $slug = (string)($course['completion_model'] ?? '');
            if ($slug === '') {
                return '<td></td>';
            }
            $name = $context['modelNames'][$slug] ?? ucfirst(str_replace('-', ' ', $slug));
            return '<td class="text-nowrap">' . $filterLink('models', $slug, $name) . '</td>';

        case 'item_code':
            return '<td class="small text-nowrap">' . htmlspecialchars((string)($course['item_code'] ?? '')) . '</td>';

        case 'short_name':
            return '<td class="small">' . htmlspecialchars((string)($course['course_short'] ?? '')) . '</td>';

        case 'elm_id':
            return '<td class="small text-nowrap">' . htmlspecialchars((string)($course['elm_course_id'] ?? '')) . '</td>';

        case 'effective':
            return '<td class="small text-body-secondary text-nowrap">'
                . htmlspecialchars(courseColumnFormatDate($course['effective_date'] ?? null)) . '</td>';

        case 'modified':
            return '<td class="small text-body-secondary text-nowrap">'
                . htmlspecialchars(courseColumnFormatDate($course['modified_at'] ?? null)) . '</td>';

        case 'enroll':
            return '<td class="small text-nowrap">'
                . htmlspecialchars(courseColumnFormatEnroll($course['min_enroll'] ?? null, $course['max_enroll'] ?? null))
                . '</td>';

        case 'hub':
        case 'open_access':
        case 'persistent':
            $flagField = match ($key) {
                'hub' => 'hub_published',
                'open_access' => 'open_access_optin',
                default => 'hub_persistent',
            };
            if (empty($course[$flagField])) {
                return '<td></td>';
            }
            return '<td><span class="badge bg-success-subtle text-success-emphasis">Yes</span></td>';

        case 'github':
            $repo = (string)($course['repository_url'] ?? '');
            if ($repo === '' || !isSafeExternalUrl($repo)) {
                return '<td></td>';
            }
            return '<td><a href="' . htmlspecialchars($repo) . '" target="_blank" rel="noopener" class="text-decoration-none">'
                . '<i class="bi bi-github" aria-hidden="true"></i>'
                . '<span class="visually-hidden">Course repository</span></a></td>';

        default:
            return '<td></td>';
    }
}

/**
 * Plain-text value for one column of a CSV/XLSX export row.
 *
 * @param array<string, mixed> $course
 * @param array{modelNames?: array<string, string>} $context
 */
function courseColumnExportValue(string $key, array $course, array $context = []): string
{
    switch ($key) {
        case 'method':
            return (string)($course['method'] ?? '');
        case 'topic':
            return (string)($course['topic'] ?? '');
        case 'audience':
            return (string)($course['audience'] ?? '');
        case 'partner':
            return (string)($course['partner_name'] ?? '');
        case 'status':
            return (string)($course['status'] ?? '');
        case 'added':
            return substr((string)($course['requested'] ?? ''), 0, 10);
        case 'platform':
            return (string)($course['platform'] ?? '');
        case 'model':
            $slug = (string)($course['completion_model'] ?? '');
            if ($slug === '') {
                return '';
            }
            return $context['modelNames'][$slug] ?? ucfirst(str_replace('-', ' ', $slug));
        case 'item_code':
            return (string)($course['item_code'] ?? '');
        case 'short_name':
            return (string)($course['course_short'] ?? '');
        case 'elm_id':
            return (string)($course['elm_course_id'] ?? '');
        case 'effective':
            return substr((string)($course['effective_date'] ?? ''), 0, 10);
        case 'modified':
            return substr((string)($course['modified_at'] ?? ''), 0, 10);
        case 'enroll':
            return courseColumnFormatEnroll($course['min_enroll'] ?? null, $course['max_enroll'] ?? null);
        case 'hub':
            return empty($course['hub_published']) ? '' : 'Yes';
        case 'open_access':
            return empty($course['open_access_optin']) ? '' : 'Yes';
        case 'persistent':
            return empty($course['hub_persistent']) ? '' : 'Yes';
        case 'github':
            return (string)($course['repository_url'] ?? '');
        default:
            return '';
    }
}

/**
 * Hidden <input> tags that carry the current query string (scalars and
 * flat arrays) through the column-picker GET form, minus excluded keys.
 *
 * PHP parses numeric query keys (?0=x) to int array keys, hence int|string.
 *
 * @param array<int|string, mixed> $get The request's $_GET
 * @param list<string> $exclude Keys to omit (e.g. cols, cols_set, export)
 */
function courseColumnsHiddenInputs(array $get, array $exclude): string
{
    $html = '';
    foreach ($get as $name => $value) {
        if (!is_string($name) || in_array($name, $exclude, true)) {
            continue;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $html .= '<input type="hidden" name="' . htmlspecialchars($name) . '[]" value="'
                        . htmlspecialchars((string)$item) . '">' . "\n";
                }
            }
        } elseif (is_scalar($value)) {
            $html .= '<input type="hidden" name="' . htmlspecialchars($name) . '" value="'
                . htmlspecialchars((string)$value) . '">' . "\n";
        }
    }
    return $html;
}
