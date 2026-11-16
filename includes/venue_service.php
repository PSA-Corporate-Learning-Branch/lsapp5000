<?php

/**
 * Venue service — training-location CRUD for the venues/ sub-app (#564).
 *
 * Venues are reusable physical locations assigned to classes. A class keeps its
 * own point-in-time snapshot of the venue (classes.venue_* columns), so editing
 * a venue here never rewrites historical classes; class.php reads the live venue
 * row for its contact block, so edits do show there.
 *
 * Retirement is soft: `active = 0` hides a venue from the class-assignment
 * picker while keeping it on every historical class. Permanent deletion is the
 * super-only delete harness (delete.php, type=venue), refused while any class
 * still references the venue.
 *
 * Mutating functions return ['message' => ..., 'type' => ...] (plus `errors` and
 * normalized `data` on a validation failure) and never redirect or exit.
 */

require_once __DIR__ . '/text_sanitizer.php';
require_once __DIR__ . '/validation.php';

/**
 * The fixed region list, from the legacy app's own regions table
 * (legacy-data/regions.csv). New values must come from here.
 *
 * Existing rows also carry codes that never made that table — SVI and HG in
 * production. They are grandfathered: an edit may keep the value a venue already
 * has, but cannot move a venue onto an off-list code. (classes.region is a
 * coarser four-code set; see tools/migrate_add_classes_region_check.php.)
 */
const VENUE_REGIONS = [
    'VI'  => 'Southern Vancouver Island',
    'NVI' => 'Northern Vancouver Island',
    'LM'  => 'Lower Mainland',
    'SBC' => 'Southern BC',
    'CBC' => 'Central BC',
    'NBC' => 'Northern BC',
];

/** Columns the venue form owns. `votes` is a legacy column deliberately left off. */
const VENUE_FORM_FIELDS = [
    'venue_name', 'address', 'city', 'state_province', 'zip_postal', 'region',
    'contact_name', 'business_phone', 'email', 'cancellation_policy',
    'union_status', 'active',
];

/**
 * Human label for a region code; an unknown code falls back to itself.
 */
function venueRegionLabel(?string $code): string
{
    $code = trim((string)$code);
    return VENUE_REGIONS[$code] ?? $code;
}

/**
 * Options for the region dropdown: the fixed list, plus the venue's current
 * value when it is an off-list legacy code — so editing an SVI venue's phone
 * number neither silently drops its region nor forces a region decision.
 *
 * @return array<string, string> code => label
 */
function venueRegionOptions(?string $current): array
{
    $options = VENUE_REGIONS;
    $current = trim((string)$current);
    if ($current !== '' && !isset($options[$current])) {
        $options[$current] = $current . ' (legacy code)';
    }
    return $options;
}

/**
 * union_status is stored as the legacy text 'TRUE' / 'FALSE'.
 *
 * @param array<string, mixed> $venue
 */
function venueIsUnionized(array $venue): bool
{
    return strtoupper(trim((string)($venue['union_status'] ?? ''))) === 'TRUE';
}

/**
 * Initial values for the create form. `active` is explicit because the column
 * defaults to 0, which would hide a new venue from the class picker.
 *
 * @return array<string, mixed>
 */
function venueFormDefaults(): array
{
    return [
        'venue_name' => '',
        'address' => '',
        'city' => '',
        'state_province' => 'BC',
        'zip_postal' => '',
        'region' => '',
        'contact_name' => '',
        'business_phone' => '',
        'email' => '',
        'cancellation_policy' => '',
        'union_status' => 'FALSE',
        'active' => 1,
    ];
}

/**
 * Normalize and validate submitted venue fields.
 *
 * Checkboxes (`active`, `union_status`) read as unchecked when absent, matching
 * how a browser submits them.
 *
 * @param array<string, mixed>      $input    Raw form input ($_POST)
 * @param array<string, mixed>|null $existing The stored row when editing
 * @return array{data: array<string, mixed>, errors: list<string>}
 */
function validateVenueForm(PDO $db, array $input, ?array $existing = null): array
{
    $text = static fn (string $key): string => sanitizeText((string)($input[$key] ?? ''));
    $plain = static fn (string $key): string => trim((string)($input[$key] ?? ''));

    $data = [
        'venue_name' => $text('venue_name'),
        'address' => $text('address'),
        'city' => $text('city'),
        'state_province' => strtoupper($plain('state_province')),
        'zip_postal' => strtoupper($plain('zip_postal')),
        'region' => $plain('region'),
        'contact_name' => $text('contact_name'),
        'business_phone' => $plain('business_phone'),
        'email' => $plain('email'),
        'cancellation_policy' => $text('cancellation_policy'),
        'union_status' => !empty($input['union_status']) ? 'TRUE' : 'FALSE',
        'active' => !empty($input['active']) ? 1 : 0,
    ];

    $errors = requireFields($data, ['venue_name' => 'Venue name', 'city' => 'City']);

    if ($data['email'] !== '' && validateEmail($data['email']) === null) {
        $errors[] = 'Email must be a valid email address.';
    }

    $storedRegion = trim((string)($existing['region'] ?? ''));
    $regionAllowed = $data['region'] === ''
        || isset(VENUE_REGIONS[$data['region']])
        || ($storedRegion !== '' && $data['region'] === $storedRegion);
    if (!$regionAllowed) {
        $errors[] = 'Choose a region from the list.';
    }

    if ($data['venue_name'] !== '' && $data['city'] !== '') {
        $dup = $db->prepare(
            "SELECT venue_id FROM venues
             WHERE LOWER(TRIM(venue_name)) = LOWER(?) AND LOWER(TRIM(city)) = LOWER(?)
               AND venue_id != ?
             LIMIT 1"
        );
        $dup->execute([$data['venue_name'], $data['city'], (int)($existing['venue_id'] ?? 0)]);
        if ($dup->fetchColumn() !== false) {
            $errors[] = 'A venue named "' . $data['venue_name'] . '" already exists in ' . $data['city'] . '.';
        }
    }

    return ['data' => $data, 'errors' => $errors];
}

/**
 * Bind order shared by INSERT and UPDATE. Blank optional text is stored as
 * NULL, matching how imported rows represent "not set".
 *
 * @param array<string, mixed> $data Normalized output of validateVenueForm()
 * @return list<mixed>
 */
function venueBindValues(array $data): array
{
    $values = [];
    foreach (VENUE_FORM_FIELDS as $field) {
        $value = $data[$field];
        $values[] = ($value === '') ? null : $value;
    }
    return $values;
}

/**
 * @param array<string, mixed> $input Raw form input
 * @return array{message: string, type: string, venue_id?: int, errors?: list<string>, data?: array<string, mixed>}
 */
function createVenue(PDO $db, array $input): array
{
    $validated = validateVenueForm($db, $input);
    if ($validated['errors'] !== []) {
        return [
            'message' => 'The venue was not saved. Fix the errors below.',
            'type' => 'danger',
            'errors' => $validated['errors'],
            'data' => $validated['data'],
        ];
    }

    $columns = implode(', ', VENUE_FORM_FIELDS);
    $placeholders = implode(', ', array_fill(0, count(VENUE_FORM_FIELDS), '?'));
    $db->prepare("INSERT INTO venues ($columns) VALUES ($placeholders)")
        ->execute(venueBindValues($validated['data']));

    return [
        'message' => 'Venue "' . $validated['data']['venue_name'] . '" added.',
        'type' => 'success',
        'venue_id' => (int)$db->lastInsertId(),
    ];
}

/**
 * @param array<string, mixed> $input Raw form input
 * @return array{message: string, type: string, errors?: list<string>, data?: array<string, mixed>}
 */
function updateVenue(PDO $db, int $venueId, array $input): array
{
    $existing = getVenue($db, $venueId);
    if ($existing === null) {
        return ['message' => 'Venue not found.', 'type' => 'danger'];
    }

    $validated = validateVenueForm($db, $input, $existing);
    if ($validated['errors'] !== []) {
        return [
            'message' => 'The venue was not saved. Fix the errors below.',
            'type' => 'danger',
            'errors' => $validated['errors'],
            'data' => $validated['data'],
        ];
    }

    $newValues = venueBindValues($validated['data']);
    $oldValues = [];
    foreach (VENUE_FORM_FIELDS as $field) {
        $old = $existing[$field];
        $oldValues[] = ($old === '' || $old === null) ? null : (string)$old;
    }
    // Compare as strings: SQLite hands `active` back as int on some drivers.
    if (array_map(static fn ($v) => $v === null ? null : (string)$v, $newValues) === $oldValues) {
        return ['message' => 'No changes to save.', 'type' => 'info'];
    }

    $assignments = implode(', ', array_map(static fn (string $f): string => "$f = ?", VENUE_FORM_FIELDS));
    $db->prepare("UPDATE venues SET $assignments WHERE venue_id = ?")
        ->execute([...$newValues, $venueId]);

    return ['message' => 'Venue "' . $validated['data']['venue_name'] . '" updated.', 'type' => 'success'];
}

/**
 * Soft-retire or restore a venue. Inactive venues stay on historical classes
 * but drop out of the class-assignment picker.
 *
 * @return array{message: string, type: string}
 */
function setVenueActive(PDO $db, int $venueId, bool $active): array
{
    $venue = getVenue($db, $venueId);
    if ($venue === null) {
        return ['message' => 'Venue not found.', 'type' => 'danger'];
    }

    $name = (string)($venue['venue_name'] ?? '');
    if ((int)$venue['active'] === ($active ? 1 : 0)) {
        return ['message' => 'Venue "' . $name . '" is already ' . ($active ? 'active' : 'inactive') . '.', 'type' => 'info'];
    }

    $db->prepare("UPDATE venues SET active = ? WHERE venue_id = ?")->execute([$active ? 1 : 0, $venueId]);

    return [
        'message' => $active
            ? 'Venue "' . $name . '" reactivated. It can be assigned to classes again.'
            : 'Venue "' . $name . '" deactivated. It stays on past classes but can no longer be assigned to new ones.',
        'type' => 'success',
    ];
}

/**
 * @return array<string, mixed>|null
 */
function getVenue(PDO $db, int $venueId): ?array
{
    $stmt = $db->prepare("SELECT * FROM venues WHERE venue_id = ?");
    $stmt->execute([$venueId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/**
 * Browse query for venues/index.php, with all-time and upcoming class counts.
 *
 * @param array{search?: string, region?: string, city?: string, status?: string, sort?: string} $filters
 * @return list<array<string, mixed>>
 */
function listVenues(PDO $db, array $filters): array
{
    $conditions = [];
    $params = [];

    $search = trim((string)($filters['search'] ?? ''));
    if ($search !== '') {
        $conditions[] = "(v.venue_name LIKE :search OR v.address LIKE :search OR v.city LIKE :search OR v.contact_name LIKE :search)";
        $params[':search'] = '%' . $search . '%';
    }
    $region = (string)($filters['region'] ?? '');
    if ($region !== '') {
        $conditions[] = "v.region = :region";
        $params[':region'] = $region;
    }
    $city = (string)($filters['city'] ?? '');
    if ($city !== '') {
        $conditions[] = "v.city = :city";
        $params[':city'] = $city;
    }
    $status = (string)($filters['status'] ?? '');
    if ($status === 'active') {
        $conditions[] = "v.active = 1";
    } elseif ($status === 'inactive') {
        $conditions[] = "v.active = 0";
    }

    $where = $conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) : '';

    $orderBy = match ((string)($filters['sort'] ?? 'name')) {
        'city' => 'v.city ASC, v.venue_name ASC',
        'region' => 'v.region ASC, v.city ASC, v.venue_name ASC',
        'classes' => 'class_count DESC, v.venue_name ASC',
        default => 'v.venue_name ASC',
    };

    $stmt = $db->prepare("
        SELECT v.*,
            COUNT(DISTINCT cl.class_id) AS class_count,
            COUNT(DISTINCT CASE WHEN cl.start_date >= date('now') THEN cl.class_id END) AS upcoming_count
        FROM venues v
        LEFT JOIN classes cl ON v.venue_id = cl.venue_id
        $where
        GROUP BY v.venue_id
        ORDER BY $orderBy
    ");
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Distinct regions and cities in use, for the browse filters and the form's
 * city suggestions.
 *
 * @return array{regions: list<string>, cities: list<string>}
 */
function venueFilterOptions(PDO $db): array
{
    return [
        'regions' => $db->query("SELECT DISTINCT region FROM venues WHERE region IS NOT NULL AND region != '' ORDER BY region")->fetchAll(PDO::FETCH_COLUMN),
        'cities' => $db->query("SELECT DISTINCT city FROM venues WHERE city IS NOT NULL AND city != '' ORDER BY city")->fetchAll(PDO::FETCH_COLUMN),
    ];
}

/**
 * Header stats for the browse page.
 *
 * @return array{active: int, with_upcoming: int, cities: int}
 */
function venueStats(PDO $db): array
{
    return [
        'active' => (int)$db->query("SELECT COUNT(*) FROM venues WHERE active = 1")->fetchColumn(),
        'with_upcoming' => (int)$db->query("SELECT COUNT(DISTINCT venue_id) FROM classes WHERE start_date >= date('now') AND venue_id IS NOT NULL")->fetchColumn(),
        'cities' => (int)$db->query("SELECT COUNT(DISTINCT city) FROM venues WHERE city IS NOT NULL AND city != ''")->fetchColumn(),
    ];
}

/**
 * Classes held at a venue: upcoming, the last 12 months, and the all-time count.
 *
 * @return array{upcoming: list<array<string, mixed>>, past: list<array<string, mixed>>, total: int}
 */
function venueClassSummary(PDO $db, int $venueId): array
{
    $upcoming = $db->prepare("
        SELECT cl.class_id, cl.course_id, c.course_name, cl.start_date, cl.end_date,
               cl.start_time, cl.status, cl.enrolled, cl.max_enroll, cl.delivery_method
        FROM classes cl
        JOIN courses c ON cl.course_id = c.course_id
        WHERE cl.venue_id = ?
          AND cl.start_date >= date('now')
        ORDER BY cl.start_date ASC
    ");
    $upcoming->execute([$venueId]);

    $past = $db->prepare("
        SELECT cl.class_id, cl.course_id, c.course_name, cl.start_date, cl.end_date,
               cl.status, cl.enrolled, cl.max_enroll
        FROM classes cl
        JOIN courses c ON cl.course_id = c.course_id
        WHERE cl.venue_id = ?
          AND cl.start_date < date('now')
          AND cl.start_date >= date('now', '-12 months')
        ORDER BY cl.start_date DESC
    ");
    $past->execute([$venueId]);

    $total = $db->prepare("SELECT COUNT(*) FROM classes WHERE venue_id = ?");
    $total->execute([$venueId]);

    return [
        'upcoming' => $upcoming->fetchAll(PDO::FETCH_ASSOC),
        'past' => $past->fetchAll(PDO::FETCH_ASSOC),
        'total' => (int)$total->fetchColumn(),
    ];
}

/**
 * Where a pre-#564 root URL now lives. venues.php and venue.php are redirect
 * shims; this keeps their destination pure and testable (the CLI test harness
 * cannot observe a bare header() redirect).
 *
 * @param array<string, mixed> $query The legacy request's $_GET
 */
function venueLegacyRedirectUrl(string $base, string $legacyScript, array $query): string
{
    if ($legacyScript === 'venue.php') {
        $id = (int)($query['id'] ?? 0);
        return $id > 0 ? $base . '/venues/view.php?id=' . $id : $base . '/venues/';
    }

    $qs = http_build_query($query);
    return $base . '/venues/' . ($qs !== '' ? '?' . $qs : '');
}
