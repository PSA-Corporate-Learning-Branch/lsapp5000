<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Enhanced CSV and JSON to SQLite Import Script
 * Handles encoding issues, BOMs, and special characters from Word
 *
 * --- Cutover ownership contract ---
 *
 * This script is destructive on the tables it imports — every imported
 * table is DELETE FROM + re-INSERT. Re-running it (e.g. nightly during
 * the legacy testing window, or on cutover day) clobbers the listed
 * tables but leaves everything else alone.
 *
 * Imported (clobbered on every run):
 *   people, venues, courses, classes, classes_changes, classes_notes,
 *   courses_people, development_partners, courses_development_partners,
 *   partners, partner_contacts, platforms, courses_changes_categories,
 *   links, link_categories, functions, functions_people, functions_teams,
 *   resource_reviews, courses_changes (+ timeline, files, links).
 *
 * Preserved (never touched here — survive across re-imports):
 *   audit_log, app_settings, page_feedback, saved_queries,
 *   email_templates, email_log, email_queue, github_docs (+ FTS),
 *   scheduled_tasks, access_requests, course_team_roles (seeded once),
 *   leave_entries, leave_types, holiday_calendar, scheduling_*,
 *   any user uploads in storage/uploads/, partner_contact_requests.json,
 *   secondary databases (newsletters.db, content_inventory.db, surveys.db).
 *
 * If you add a new table that should survive cutover: do nothing — just
 * don't import it here. If you add a new table that should be re-imported
 * from legacy each time: add it to this script AND to the imported list
 * above.
 *
 * Opt-out flags (preserve specific tables on a given run):
 *   --skip-people    — keep the existing people table (profiles kept current
 *                      by the daily demographic audit; role_level backfill also
 *                      skipped).
 *   --skip-functions — keep the functional map (functions, functions_people,
 *                      functions_teams). Legacy production no longer changes
 *                      this; the 5000 side curates it directly.
 *
 * See docs/development/legacy-cutover.md for the full cutover plan.
 */

// Load application configuration
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/import_helpers.php';
require_once __DIR__ . '/course_link_migration.php';

// Set Pacific timezone for all date/time operations
// Timezone set in config.php

// Database configuration (from config.php)
$dbFile = DATABASE_PATH;

// Data directory for source files (from config.php — legacy CSVs).
// --live-legacy flag: read from the production legacy app's data directory
// instead of the local legacy-data/ copy. Temporary for cutover window.
$liveLegacy = in_array('--live-legacy', $argv ?? [], true);
$dataDir = $liveLegacy
    ? dirname(__DIR__) . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'lsapp' . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR
    : IMPORT_DATA_DIR;

// Separate directory for JSON files migrated out of legacy-data/ into
// import-data/ (footer links, functions, functions↔teams). Used alongside
// $dataDir throughout this script.
$importDataDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'import-data' . DIRECTORY_SEPARATOR;

// CSV files to import (in order to respect foreign key constraints)
$csvFiles = [
    // Target the snake_case storage table directly during the Phase E people
    // rename intermediate state. The legacy CSV's PascalCase headers (IDIR,
    // Name, Email, …) match the snake_case columns via the case-insensitive
    // fallback in the generic loop below.
    'people.csv' => 'people',
    'venues.csv' => 'venues',
    'courses.csv' => 'courses',
    'classes.csv' => 'classes',
    'changes-class.csv' => 'classes_changes',
    'notes.csv' => 'classes_notes',
    'course-people.csv' => 'courses_people',
    'development-partners.csv' => 'development_partners',
    'courses-devpartners.csv' => 'courses_development_partners'
];

// --skip-people flag: preserve the existing people table and import everything
// else. The daily demographic audit keeps people profiles current, so a nightly
// re-import shouldn't wipe them. Other tables (courses_people, classes
// facilitators, partner_contacts, functions_people) still resolve IDIR →
// people.id against the preserved rows; new IDIRs absent from the preserved
// table are skipped per-row as usual. The role_level backfill is also skipped
// (see below) so it doesn't re-assert/clobber roles.
$skipPeople = in_array('--skip-people', $argv ?? [], true);
if ($skipPeople) {
    unset($csvFiles['people.csv']);
    echo "--skip-people: preserving existing people table (not deleting/re-importing).\n";
}

// --skip-functions flag: preserve the functional map (functions, functions_people,
// functions_teams). Legacy production no longer changes this data, but the 5000
// side has been curating it heavily, so a nightly re-import shouldn't wipe it.
// When set, the entire "Importing Functional Map" section below is bypassed.
$skipFunctions = in_array('--skip-functions', $argv ?? [], true);
if ($skipFunctions) {
    echo "--skip-functions: preserving existing functional map (functions, functions_people, functions_teams).\n";
}

// CSV-header => DB-column overrides. Used when the CSV column name does
// not match (case-insensitively) the DB column it should land in.
// Keep in sync with the 'aliases' entries in includes/import_verifier.php.
//
// The courses block maps the legacy PascalCase CSV headers to the
// snake_case columns introduced in Phase E.1. CSV headers that map to
// columns dropped in earlier phases (RequestedBy, modifiedby, Method,
// Topics, Audience, TaxProcessedBy, etc.) are intentionally absent —
// the importer silently skips unmapped headers.
$csvAliases = [
    'venues' => [
        'VenueID' => 'venue_id',
        'VenueName' => 'venue_name',
        'ContactName' => 'contact_name',
        'BusinessPhone' => 'business_phone',
        'StateProvince' => 'state_province',
        'ZIPPostal' => 'zip_postal',
        'CancellationPolicy' => 'cancellation_policy',
        'Union' => 'union_status',
    ],
    'classes' => [
        // CSV-header => DB-column for the classes Phase E.2 rename
        // (PRs #126–#134). Plain-PascalCase columns whose snake_case
        // form has no underscore (Status, Requested, Times, Enrolled,
        // Modified, Region, …) match via the case-insensitive fallback
        // in the generic loop, so they're not aliased here. RequestedBy
        // / ModifiedBy / Assigned IDIRs and the dropped Facilitating
        // column are handled by the classes-specific block below.
        // CheckedBy / Shipper / avAssigned have no DB column.
        'ClassID' => 'class_id',
        'CourseID' => 'course_id',
        'CourseName' => 'course_name',
        'ItemCode' => 'item_code',
        'StartDate' => 'start_date',
        'EndDate' => 'end_date',
        'MinEnroll' => 'min_enroll',
        'MaxEnroll' => 'max_enroll',
        'ShipDate' => 'ship_date',
        'WebinarLink' => 'webinar_link',
        'WebinarDate' => 'webinar_date',
        'CourseDays' => 'course_days',
        'ReservedSeats' => 'reserved_seats',
        'PendingApproval' => 'pending_approval',
        'VenueID' => 'venue_id',
        'VenueName' => 'venue_name',
        'VenueCity' => 'venue_city',
        'VenueAddress' => 'venue_address',
        'VenuePostalCode' => 'venue_postal_code',
        'VenueContactName' => 'venue_contact_name',
        'VenuePhone' => 'venue_phone',
        'VenueEmail' => 'venue_email',
        'VenueAttention' => 'venue_attention',
        'RequestNotes' => 'request_notes',
        'TrackingOut' => 'tracking_out',
        'TrackingIn' => 'tracking_in',
        'AttendanceReturned' => 'attendance_returned',
        'EvaluationsReturned' => 'evaluations_returned',
        'VenueNotified' => 'venue_notified',
        'DeliveryMethod' => 'delivery_method',
        'ShippingStatus' => 'shipping_status',
        'PickupIn' => 'pickup_in',
        'venueCost' => 'venue_cost',
        'venueBEO' => 'venue_beo',
        'StartTime' => 'start_time',
        'EndTime' => 'end_time',
        'CourseColor' => 'course_color',
    ],
    'classes_changes' => [
        'creqID' => 'id',
        'ClassID' => 'class_id',
        'CourseName' => 'course_name',
        'StartDate' => 'start_date',
        'DateRequested' => 'date_requested',
        'CompletedDate' => 'completed_date',
        'RequestType' => 'request_type',
        // RequestedBy / CompletedBy intentionally omitted — resolved to
        // requested_by_person_id / completed_by_person_id via IDIR lookup
        // in the classes_changes block below (mirrors the classes pattern).
    ],
    'classes_notes' => [
        'creqID' => 'id',
        'ClassID' => 'class_id',
        // NotedBy intentionally omitted — resolved to noted_by_person_id below.
    ],
    'courses_people' => [
        'CourseID' => 'course_id',
        // IDIR intentionally omitted — resolved to person_id below.
    ],
    'courses' => [
        'CourseID' => 'course_id',
        'CourseName' => 'course_name',
        'CourseShort' => 'course_short',
        'ItemCode' => 'item_code',
        'ClassDays' => 'class_days',
        'ELM' => 'elm',
        'PreWork' => 'pre_work',
        'PostWork' => 'post_work',
        'CourseNotes' => 'course_notes',
        'Requested' => 'requested',
        'EffectiveDate' => 'effective_date',
        'CourseDescription' => 'course_description',
        'CourseAbstract' => 'course_abstract',
        'Prerequisites' => 'prerequisites',
        'Keywords' => 'keywords',
        'ProjectNumber' => 'project_number',
        'Responsibility' => 'responsibility',
        'ServiceLine' => 'service_line',
        'STOB' => 'stob',
        'MinEnroll' => 'min_enroll',
        'MaxEnroll' => 'max_enroll',
        'StartTime' => 'start_time',
        'EndTime' => 'end_time',
        'Color' => 'color',
        'Featured' => 'featured',
        'EvaluationsLink' => 'evaluations_link',
        'LearningHubPartner' => 'learninghub_partner_id',
        'Alchemer' => 'alchemer',
        'Levels' => 'levels',
        'Reporting' => 'reporting',
        'PathLAN' => 'path_lan',
        'PathStaging' => 'path_staging',
        'PathLive' => 'path_live',
        'PathNIK' => 'path_nik',
        // courses.hosting_platform was removed; a truthy isMoodle now links the
        // course to the 'moodle' hosting platform via the courses_hosting_platforms
        // junction (post-insert, in the courses-specific block below). The generic
        // loop never sees an isMoodle alias.
        'ELMCourseID' => 'elm_course_id',
        'Modified' => 'modified_at',
        'Platform' => 'platform',
        'RegistrationLink' => 'registration_link',
        'CourseNameSlug' => 'course_name_slug',
        'OpenAccessOptin' => 'open_access_optin',
        // Hub fields renamed by tools/migrate_rename_hubinclude_to_hub_published.php
        // and the Phase D HUB consolidation. HUBInclude/HubIncludePersist ship
        // Yes/No text; the bool coercion in the generic loop maps them to 1/0
        // because the DB columns are INTEGER. hub_persist_state has a CHECK
        // constraint that rejects the legacy "moallen" value — that's cleaned
        // up in the courses-specific block below.
        'HUBInclude' => 'hub_published',
        'HubExpirationDate' => 'hub_expires_at',
        'HubIncludePersist' => 'hub_persistent',
        'HubPersistMessage' => 'hub_persist_message',
        'HubIncludePersistState' => 'hub_persist_state',
        'HubIncludeSync' => 'hub_include_sync',
        'CHEFSFormID' => 'chefs_form_id',
    ],
];

// JSON files to import (before courses to satisfy foreign key)
$jsonFiles = [
    'partners.json' => 'partners',
    'platforms.json' => 'platforms'
];

/*
 * cleanString, normalizeDatetime and readCSVFile were extracted to
 * includes/import_helpers.php (strict-typed, unit-tested) as cleanImportString,
 * normalizeImportDatetime and readImportCsvFile. Required near the top of this file.
 */

try {
    // Connect to SQLite database
    $db = new PDO("sqlite:$dbFile");
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Register custom SQLite functions required by audit triggers
    $db->sqliteCreateFunction('audit_actor', fn () => 'cli', 0);
    $db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
    $db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
        if ($oldJson === null || $newJson === null) {
            return null;
        }
        $old = json_decode($oldJson, true) ?? [];
        $new = json_decode($newJson, true) ?? [];
        $diff = [];
        foreach ($old as $key => $val) {
            $newVal = $new[$key] ?? null;
            if ((string)($val ?? '') !== (string)($newVal ?? '')) {
                $diff[$key] = ['old' => $val, 'new' => $newVal];
            }
        }
        foreach ($new as $key => $val) {
            if (!array_key_exists($key, $old)) {
                $diff[$key] = ['old' => null, 'new' => $val];
            }
        }
        return $diff ? json_encode($diff) : null;
    }, 2);

    // Temporarily disable foreign keys for import
    $db->exec("PRAGMA foreign_keys = OFF");

    echo "Connected to database: $dbFile\n\n";

    // Wrap the entire import in a transaction so a mid-import failure
    // (e.g. "database is locked") rolls back cleanly instead of leaving
    // partially-imported data. IMMEDIATE acquires the write lock upfront
    // so we fail fast if another process is already writing.
    $db->exec("BEGIN IMMEDIATE");

    // Snapshot and drop audit triggers for the duration of the import.
    // Otherwise every DELETE FROM <table> + bulk re-INSERT below floods
    // audit_log with thousands of "cli"-actor entries that aren't real
    // audit events. Triggers are recreated from the snapshot at the end.
    $auditTriggers = $db->query(
        "SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'audit\\_%' ESCAPE '\\'"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($auditTriggers as $trigger) {
        $db->exec("DROP TRIGGER IF EXISTS " . $trigger['name']);
    }
    echo "Dropped " . count($auditTriggers) . " audit triggers for import.\n\n";

    // Import JSON files first (partners and platforms)
    echo "=== Importing JSON files ===\n\n";

    foreach ($jsonFiles as $jsonFile => $tableName) {
        $filePath = $dataDir . $jsonFile;
        echo "Importing $jsonFile into $tableName table...\n";

        if (!file_exists($filePath)) {
            echo "Warning: File $filePath not found, skipping...\n\n";
            continue;
        }

        // Read and decode JSON file
        $jsonContent = file_get_contents($filePath);
        $data = json_decode($jsonContent, true);

        if ($data === null) {
            throw new Exception("Failed to decode JSON from: $filePath");
        }

        // Clear existing data in table
        $db->exec("DELETE FROM $tableName");

        if ($tableName === 'partners') {
            // Import partners data
            $stmt = $db->prepare("INSERT INTO partners (id, name, slug, description, link, employee_facing_contact, status)
                                 VALUES (:id, :name, :slug, :description, :link, :employee_facing_contact, :status)");

            $rowCount = 0;
            foreach ($data as $partner) {
                $stmt->execute([
                    ':id' => $partner['id'],
                    ':name' => cleanImportString($partner['name']),
                    ':slug' => cleanImportString($partner['slug']),
                    ':description' => cleanImportString($partner['description'] ?? null),
                    ':link' => cleanImportString($partner['link'] ?? null),
                    ':employee_facing_contact' => cleanImportString($partner['employee_facing_contact'] ?? null),
                    ':status' => $partner['status'] ?? 'active'
                ]);
                $rowCount++;
            }
            echo "✓ Imported $rowCount partners\n";

            // Import partner contacts from standalone CSV (canonical data from audit)
            $contactsCsvPath = $importDataDir . 'partner-contacts.csv';
            if (file_exists($contactsCsvPath)) {
                $db->exec("DELETE FROM partner_contacts");
                $contactStmt = $db->prepare("INSERT INTO partner_contacts (id, partner_id, idir, person_id, email, name, title, role, added_at)
                                             VALUES (:id, :partner_id, :idir, :person_id, :email, :name, :title, :role, :added_at)");
                $contactHandle = fopen($contactsCsvPath, 'r');
                $contactHeaders = $contactHandle !== false ? fgetcsv($contactHandle, 0, ',', '"', '\\') : false;
                $contactHeaderCount = is_array($contactHeaders) ? count($contactHeaders) : 0;
                $contactCount = 0;
                while ($contactHandle !== false && $contactHeaderCount > 0 && ($row = fgetcsv($contactHandle, 0, ',', '"', '\\')) !== false) {
                    // Pad/truncate so array_combine() never throws on a ragged row (short trailing cols).
                    if (count($row) < $contactHeaderCount) {
                        $row = array_pad($row, $contactHeaderCount, '');
                    } elseif (count($row) > $contactHeaderCount) {
                        $row = array_slice($row, 0, $contactHeaderCount);
                    }
                    $record = array_combine($contactHeaders, $row);
                    $contactStmt->execute([
                        ':id' => $record['id'],
                        ':partner_id' => $record['partner_id'],
                        ':idir' => $record['idir'] ?: null,
                        ':person_id' => $record['person_id'] ?: null,
                        ':email' => $record['email'] ?: null,
                        ':name' => cleanImportString($record['name'] ?: null),
                        ':title' => cleanImportString($record['title'] ?: null),
                        ':role' => cleanImportString($record['role'] ?: null),
                        ':added_at' => $record['added_at'] ?: null,
                    ]);
                    $contactCount++;
                }
                if ($contactHandle !== false) {
                    fclose($contactHandle);
                }
                echo "✓ Imported $contactCount partner contacts from CSV\n";
            } else {
                echo "  Warning: partner-contacts.csv not found, skipping contacts import\n";
            }
        } elseif ($tableName === 'platforms') {
            // Import platforms data
            $stmt = $db->prepare("INSERT INTO platforms (id, name, description, link) 
                                 VALUES (:id, :name, :description, :link)");

            $rowCount = 0;
            foreach ($data as $platform) {
                $stmt->execute([
                    ':id' => $platform['id'],
                    ':name' => cleanImportString($platform['name']),
                    ':description' => cleanImportString($platform['description'] ?? null),
                    ':link' => cleanImportString($platform['link'] ?? null)
                ]);
                $rowCount++;
            }
            echo "✓ Imported $rowCount platforms\n";
        }

        echo "\n";
    }

    // Import course change guidance categories
    echo "=== Importing Course Change Guidance ===\n\n";

    $guidanceFile = $dataDir . 'course-change-guidance.json';
    if (file_exists($guidanceFile)) {
        $guidanceContent = file_get_contents($guidanceFile);
        $guidanceData = json_decode($guidanceContent, true);

        if ($guidanceData === null) {
            echo "Warning: Failed to decode JSON from $guidanceFile, skipping...\n\n";
        } else {
            // Clear existing categories
            $db->exec("DELETE FROM courses_changes_categories");

            $guidanceStmt = $db->prepare("INSERT INTO courses_changes_categories (category, guidance, sort_order, active) VALUES (?, ?, ?, 1)");
            $guidanceCount = 0;

            foreach ($guidanceData as $index => $item) {
                $category = cleanImportString($item['category'] ?? '');
                $guidance = $item['guidance'] ?? '';

                // Normalize line endings for consistent Markdown rendering
                $guidance = str_replace("\r\n", "\n", $guidance);
                $guidance = str_replace("\r", "\n", $guidance);

                if (!empty($category)) {
                    $guidanceStmt->execute([$category, $guidance, $index + 1]);
                    $guidanceCount++;
                }
            }

            echo "✓ Imported $guidanceCount guidance categories\n\n";
        }
    } else {
        echo "Warning: File $guidanceFile not found, skipping...\n\n";
    }

    // Import footer links
    echo "=== Importing Footer Links ===\n\n";

    $linksFile = $importDataDir . 'footer-links.json';
    if (file_exists($linksFile)) {
        $linksData = json_decode(file_get_contents($linksFile), true);

        if ($linksData === null) {
            echo "Warning: Failed to decode JSON from $linksFile, skipping...\n\n";
        } else {
            $db->exec("DELETE FROM links");
            $db->exec("DELETE FROM link_categories");

            $catStmt = $db->prepare("INSERT INTO link_categories (id, name, parent_id, sort_order) VALUES (:id, :name, :parent_id, :sort_order)");
            foreach ($linksData['categories'] as $cat) {
                $catStmt->execute([
                    ':id' => $cat['id'],
                    ':name' => cleanImportString($cat['name']),
                    ':parent_id' => $cat['parent_id'],
                    ':sort_order' => $cat['sort_order']
                ]);
            }

            $linkStmt = $db->prepare("INSERT INTO links (id, category_id, title, url, description, sort_order) VALUES (:id, :category_id, :title, :url, :description, :sort_order)");
            foreach ($linksData['links'] as $link) {
                $linkStmt->execute([
                    ':id' => $link['id'],
                    ':category_id' => $link['category_id'],
                    ':title' => cleanImportString($link['title']),
                    ':url' => trim($link['url']),
                    ':description' => cleanImportString($link['description'] ?? null),
                    ':sort_order' => $link['sort_order']
                ]);
            }

            echo "✓ Imported " . count($linksData['categories']) . " categories and " . count($linksData['links']) . " links\n\n";
        }
    } else {
        echo "Warning: File $linksFile not found, skipping...\n\n";
    }

    // Import CSV files
    echo "=== Importing CSV files ===\n\n";

    // Build taxonomy lookup maps (lowercased name => id) so courses.csv rows
    // with Topics/Audience/Method text values can be resolved to topic_id,
    // audience_id, and delivery_method_id FKs at insert time. The text
    // columns were dropped in normalization, so a post-import UPDATE is no
    // longer possible.
    $taxonomyLookups = [];
    foreach (['topics', 'audiences', 'delivery_methods'] as $taxTable) {
        $taxonomyLookups[$taxTable] = [];
        $rows = $db->query("SELECT id, name FROM $taxTable")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $taxonomyLookups[$taxTable][strtolower(trim((string)$r['name']))] = (int)$r['id'];
        }
    }
    $unresolvedTaxonomy = ['Topics' => [], 'Audience' => [], 'Method' => []];

    foreach ($csvFiles as $csvFile => $tableName) {
        $filePath = $dataDir . $csvFile;
        echo "Importing $csvFile into $tableName table...\n";

        if (!file_exists($filePath)) {
            echo "Warning: File $filePath not found, skipping...\n\n";
            continue;
        }

        // Read CSV data with enhanced handling
        echo "  Reading and cleaning CSV data...\n";
        $csvData = readImportCsvFile($filePath);

        if ($csvData === []) {
            echo "Warning: No data found in $csvFile, skipping...\n\n";
            continue;
        }

        // courses + classes: CSV ships IDIR strings (RequestedBy, ModifiedBy,
        // Assigned) but those columns are now *_person_id FKs against people.id.
        // Resolve IDIR → people.id at import time. Pre-step: ensure the syncbot
        // system actor exists (people.csv ships AuditBot but not syncbot, and
        // ELM sync rows reference it).
        if ($tableName === 'courses' || $tableName === 'classes') {
            // people.csv has no `id` column — the courses_people block
            // historically backfilled id=rowid as a side effect, but courses
            // and classes import before that. Lift the backfill here so
            // every person has a stable id before any IDIR → FK resolution.
            // Idempotent: only affects rows where id is still NULL.
            $db->exec("UPDATE people SET id = rowid WHERE id IS NULL");

            $syncStmt = $db->prepare("SELECT id FROM people WHERE idir = 'syncbot' COLLATE NOCASE");
            $syncStmt->execute();
            if ($syncStmt->fetchColumn() === false) {
                $nextId = (int)$db->query("SELECT COALESCE(MAX(id), 0) + 1 FROM people")->fetchColumn();
                $db->prepare(
                    "INSERT INTO people (id, idir, name, status, role_level) VALUES (?, 'syncbot', 'SyncBot', 'Active', 0)"
                )->execute([$nextId]);
            }
        }

        // courses: CSV ships Topics/Audience/Method text but the table only
        // has FK columns (topic_id/audience_id/delivery_method_id). Resolve
        // each row's text values via the prebuilt lookup maps before the
        // generic loop runs. Unresolved names are tracked for a summary.
        // Also resolve RequestedBy + modifiedby IDIRs to *_person_id FKs.
        $moodleHostingCourseIds = [];
        if ($tableName === 'courses') {
            $idirLookup = $db->prepare("SELECT id FROM people WHERE idir = :idir COLLATE NOCASE");
            $resolveIdir = function ($idir) use ($idirLookup) {
                $idir = trim((string)$idir);
                if ($idir === '') {
                    return null;
                }
                $idirLookup->execute([':idir' => $idir]);
                $id = $idirLookup->fetchColumn();
                return $id === false ? null : (int)$id;
            };
            $taxMap = [
                'Topics' => ['lookup' => 'topics', 'fk' => 'topic_id'],
                'Audience' => ['lookup' => 'audiences', 'fk' => 'audience_id'],
                'Method' => ['lookup' => 'delivery_methods', 'fk' => 'delivery_method_id'],
            ];
            foreach ($csvData as &$row) {
                // IDIR → *_person_id (RequestedBy → requested_by_person_id,
                // modifiedby → modified_by_person_id). Leave original CSV keys
                // alone — the generic loop drops them since no DB column matches.
                if (!empty($row['RequestedBy'])) {
                    $row['requested_by_person_id'] = $resolveIdir($row['RequestedBy']);
                }
                if (!empty($row['modifiedby'])) {
                    $row['modified_by_person_id'] = $resolveIdir($row['modifiedby']);
                }
                // Phase D HUB consolidation: corrupted "moallen" maps to
                // "active". hub_persist_state's CHECK constraint only allows
                // active/inactive, so unrecognized values must be cleared to
                // NULL or the row insert is rejected.
                if (array_key_exists('HubIncludePersistState', $row)) {
                    $state = strtolower(trim((string)$row['HubIncludePersistState']));
                    if ($state === 'moallen') {
                        $row['HubIncludePersistState'] = 'active';
                    } elseif ($state !== '' && $state !== 'active' && $state !== 'inactive') {
                        $row['HubIncludePersistState'] = '';
                    }
                }
                // courses.hosting_platform was removed in favour of the
                // hosting_platforms taxonomy + courses_hosting_platforms junction
                // (MULTI-select): "is it a Moodle course?" is now a junction link
                // to the 'moodle' platform. A truthy legacy isMoodle value flags
                // the course_id for post-insert linking (mirrors the classes
                // Facilitating → classes_people pattern); anything else links
                // nothing. Drop the CSV key either way so the generic loop ignores
                // it (there is no scalar column to write).
                $isMoodleRaw = $row['isMoodle'] ?? $row['ismoodle'] ?? null;
                if ($isMoodleRaw !== null) {
                    $boolMap = ['yes' => 1, 'no' => 0, 'true' => 1, 'false' => 0, 'on' => 1, 'off' => 0, 'y' => 1, 'n' => 0, '1' => 1, '0' => 0];
                    $lc = strtolower(trim((string)$isMoodleRaw));
                    $courseId = (string)($row['CourseID'] ?? $row['course_id'] ?? '');
                    if (($boolMap[$lc] ?? 0) === 1 && $courseId !== '') {
                        $moodleHostingCourseIds[$courseId] = true;
                    }
                    unset($row['isMoodle'], $row['ismoodle']);
                }
                foreach ($taxMap as $csvCol => $info) {
                    if (!array_key_exists($csvCol, $row)) {
                        continue;
                    }
                    $text = trim((string)$row[$csvCol]);
                    unset($row[$csvCol]);
                    if ($text === '') {
                        continue;
                    }
                    $key = strtolower($text);
                    if (isset($taxonomyLookups[$info['lookup']][$key])) {
                        $row[$info['fk']] = $taxonomyLookups[$info['lookup']][$key];
                    } else {
                        $unresolvedTaxonomy[$csvCol][$text] = ($unresolvedTaxonomy[$csvCol][$text] ?? 0) + 1;
                    }
                }
            }
            unset($row);
        }

        // courses_people (Phase 4): the CSV ships an IDIR column but the
        // table doesn't have one anymore. Backfill people.id from rowid
        // first (the people table was just imported above), then translate
        // each row's IDIR into person_id before the generic loop runs.
        if ($tableName === 'courses_people') {
            $db->exec("UPDATE people SET id = rowid WHERE id IS NULL");
            $idLookup = $db->prepare("SELECT id FROM people WHERE idir = :idir COLLATE NOCASE");
            $translated = [];
            $missing = 0;
            foreach ($csvData as $row) {
                $rowIdir = $row['IDIR'] ?? $row['idir'] ?? null;
                if ($rowIdir === null || $rowIdir === '') {
                    $missing++;
                    continue;
                }
                $idLookup->execute([':idir' => $rowIdir]);
                $personPk = $idLookup->fetchColumn();
                if ($personPk === false) {
                    $missing++;
                    continue;
                }
                unset($row['IDIR'], $row['idir']);
                $row['person_id'] = (int)$personPk;
                $translated[] = $row;
            }

            // The legacy CSV has no "ended" column — succession is implied by
            // date alone, and legacy treats only the most recent row per
            // (course, role) as current (issue #280). Compute ended_at BEFORE
            // insert: a returning steward's second stint would otherwise
            // violate idx_courses_people_one_active and be dropped by the
            // per-row error handler, leaving the wrong person current. Group
            // by the same canonical role the post-insert SQL normalization
            // applies and the same normalized date the column loop stores.
            $roleMap = courseTeamRoleNormalizations();
            $succession = [];
            foreach ($translated as $row) {
                $course = '';
                $role = '';
                $date = null;
                foreach ($row as $k => $v) {
                    if (strcasecmp((string)$k, 'courseid') === 0) {
                        $course = trim((string)$v);
                    } elseif (strcasecmp((string)$k, 'role') === 0) {
                        $role = trim((string)$v);
                    } elseif (strcasecmp((string)$k, 'date') === 0) {
                        $date = normalizeImportDatetime($v);
                    }
                }
                $succession[] = ['course' => $course, 'role' => $roleMap[$role] ?? $role, 'date' => $date];
            }
            $closedCount = 0;
            foreach (computeCourseTeamEndedAt($succession) as $i => $endedAt) {
                if ($endedAt !== null) {
                    $translated[$i]['ended_at'] = $endedAt;
                    $closedCount++;
                }
            }
            if ($closedCount > 0) {
                echo "  Closed $closedCount superseded course team rows (ended_at = successor's date).\n";
            }

            $csvData = $translated;
            if ($missing > 0) {
                echo "  Skipped $missing rows whose IDIR has no matching people row.\n";
            }
        }

        // classes: CSV ships RequestedBy / ModifiedBy / Assigned as IDIR text,
        // but those columns are now *_person_id FKs. Also ships Facilitating
        // (space-separated IDIRs) but classes.Facilitating was dropped in the
        // move to the classes_people junction — capture for post-insert here.
        // CheckedBy and Shipper CSV columns are silently dropped by the generic
        // loop (their DB columns were removed too).
        $facilitatorMap = [];
        $classesIdirResolver = null;
        if ($tableName === 'classes') {
            $idirLookup = $db->prepare("SELECT id FROM people WHERE idir = :idir COLLATE NOCASE");
            $classesIdirResolver = function ($idir) use ($idirLookup) {
                $idir = trim((string)$idir);
                if ($idir === '') {
                    return null;
                }
                $idirLookup->execute([':idir' => $idir]);
                $id = $idirLookup->fetchColumn();
                return $id === false ? null : (int)$id;
            };
            foreach ($csvData as &$row) {
                if (!empty($row['RequestedBy'])) {
                    $row['requested_by_person_id'] = $classesIdirResolver($row['RequestedBy']);
                }
                if (!empty($row['ModifiedBy'])) {
                    $row['modified_by_person_id'] = $classesIdirResolver($row['ModifiedBy']);
                }
                if (!empty($row['Assigned']) && strcasecmp(trim((string)$row['Assigned']), 'Unassigned') !== 0) {
                    $row['assigned_person_id'] = $classesIdirResolver($row['Assigned']);
                }
                if (!empty($row['Facilitating']) && !empty($row['ClassID'])) {
                    $facilitatorMap[$row['ClassID']] = (string)$row['Facilitating'];
                }
            }
            unset($row);
        }

        // classes_changes / classes_notes: CSV ships RequestedBy / CompletedBy /
        // NotedBy as IDIR text; the columns are now *_person_id FKs after
        // Phase E.3. Resolve and overwrite per row, mirroring the classes block.
        if (in_array($tableName, ['classes_changes', 'classes_notes'], true)) {
            $idirLookup = $db->prepare("SELECT id FROM people WHERE idir = :idir COLLATE NOCASE");
            $resolveIdir = function ($idir) use ($idirLookup) {
                $idir = trim((string)$idir);
                if ($idir === '') {
                    return null;
                }
                $idirLookup->execute([':idir' => $idir]);
                $id = $idirLookup->fetchColumn();
                return $id === false ? null : (int)$id;
            };
            foreach ($csvData as &$row) {
                if ($tableName === 'classes_changes') {
                    if (!empty($row['RequestedBy'])) {
                        $row['requested_by_person_id'] = $resolveIdir($row['RequestedBy']);
                    }
                    if (!empty($row['CompletedBy'])) {
                        $row['completed_by_person_id'] = $resolveIdir($row['CompletedBy']);
                    }
                } else { // classes_notes
                    if (!empty($row['NotedBy'])) {
                        $row['noted_by_person_id'] = $resolveIdir($row['NotedBy']);
                    }
                }
            }
            unset($row);
        }

        // Get table columns from database (type + NOT NULL + has-DEFAULT).
        // We need notnull/dflt_value because legacy CSVs ship empty strings
        // for boolean-ish columns (Featured, Active, …) declared
        // as `INTEGER NOT NULL DEFAULT 0`. Inserting an explicit NULL would
        // violate the constraint — when the CSV value is empty we instead
        // omit the column from the row's INSERT so the table DEFAULT applies.
        $result = $db->query("PRAGMA table_info($tableName)");
        $tableColumns = [];
        $columnMeta = [];
        while ($row = $result->fetch()) {
            $tableColumns[$row['name']] = $row['type'];
            $columnMeta[$row['name']] = [
                'notnull' => (int)$row['notnull'],
                'has_default' => $row['dflt_value'] !== null,
            ];
        }

        // Clear existing data in table
        $db->exec("DELETE FROM $tableName");

        // Process each row
        $rowCount = 0;
        $errorCount = 0;
        $skippedCount = 0;

        foreach ($csvData as $rowIndex => $row) {
            try {
                // Build column list and values for this row
                $columns = [];
                $values = [];
                $params = [];

                $tableAliases = $csvAliases[$tableName] ?? [];
                foreach ($row as $csvColumn => $value) {
                    // Apply alias override first (CSV-header => DB-column)
                    $effectiveCsvColumn = $tableAliases[$csvColumn] ?? $csvColumn;

                    // Try exact match first
                    $dbColumn = null;
                    if (isset($tableColumns[$effectiveCsvColumn])) {
                        $dbColumn = $effectiveCsvColumn;
                    } else {
                        // Try case-insensitive match
                        foreach (array_keys($tableColumns) as $col) {
                            if (strcasecmp($effectiveCsvColumn, $col) === 0) {
                                $dbColumn = $col;
                                break;
                            }
                        }
                    }

                    if ($dbColumn) {
                        $dbType = $tableColumns[$dbColumn];
                        $meta = $columnMeta[$dbColumn] ?? ['notnull' => 0, 'has_default' => false];
                        $useDefault = false;
                        $paramValue = null;

                        if ($value === '' || $value === null) {
                            // Explicit NULL would violate NOT NULL — fall back
                            // to the table DEFAULT by omitting the column.
                            if ($meta['notnull'] === 1 && $meta['has_default']) {
                                $useDefault = true;
                            }
                        } elseif (stripos($dbType, 'INTEGER') !== false) {
                            if ($dbColumn === 'learninghub_partner_id') {
                                $paramValue = is_numeric($value) ? intval($value) : null;
                            } elseif (in_array($dbColumn, ['course_id', 'class_id'])) {
                                // course_id (courses) and class_id (classes) can contain non-numeric
                                // characters (timestamps with hyphens), so keep as TEXT.
                                $paramValue = $value;
                            } elseif (is_numeric($value)) {
                                $paramValue = intval($value);
                            } else {
                                // Legacy CSVs ship boolean-shaped INTEGER
                                // columns (Featured, Active, …) as
                                // Yes/No/TRUE/FALSE/on. Coerce when target
                                // is `INTEGER NOT NULL DEFAULT n`; anything
                                // unrecognized falls back to the DEFAULT.
                                $boolMap = ['yes' => 1, 'no' => 0, 'true' => 1, 'false' => 0, 'on' => 1, 'off' => 0, 'y' => 1, 'n' => 0];
                                $lc = strtolower(trim((string)$value));
                                if (isset($boolMap[$lc])) {
                                    $paramValue = $boolMap[$lc];
                                } elseif ($meta['notnull'] === 1 && $meta['has_default']) {
                                    $useDefault = true;
                                } else {
                                    $paramValue = null;
                                }
                            }
                        } elseif (stripos($dbType, 'REAL') !== false) {
                            $paramValue = is_numeric($value) ? floatval($value) : null;
                        } else {
                            // Special handling for datetime columns. Lower-case
                            // values are courses snake_case after Phase E.1;
                            // PascalCase values are classes/classes_changes
                            // columns that weren't renamed.
                            if (in_array($dbColumn, [
                                'requested', 'modified', 'modified_at', 'effective_date', 'hub_expires_at',
                                'date_requested', 'completed_date', 'date',
                                'start_date', 'end_date', 'ship_date', 'webinar_date',
                                'venue_notified', 'attendance_returned', 'evaluations_returned',
                            ])) {
                                $paramValue = normalizeImportDatetime($value);
                            } else {
                                $paramValue = $value;
                            }
                        }

                        if (!$useDefault) {
                            $columns[] = $dbColumn;
                            $placeholder = ":$dbColumn";
                            $values[] = $placeholder;
                            $params[$placeholder] = $paramValue;
                        }
                    }
                }

                if (!empty($columns)) {
                    $sql = "INSERT INTO $tableName (" . implode(', ', $columns) . ") VALUES (" . implode(', ', $values) . ")";
                    $stmt = $db->prepare($sql);
                    $stmt->execute($params);
                    $rowCount++;

                    if ($rowCount % 100 === 0) {
                        echo "  Processed $rowCount rows...\n";
                    }
                } else {
                    $skippedCount++;
                }
            } catch (PDOException $e) {
                $errorCount++;
                if ($errorCount <= 5) {
                    $displayRowNumber = (is_int($rowIndex) ? $rowIndex : 0) + 2;
                    echo "  Error on row " . $displayRowNumber . ": " . $e->getMessage() . "\n";
                    if ($errorCount == 5) {
                        echo "  (Further errors will be suppressed)\n";
                    }
                }
            }
        }

        echo "✓ Imported $rowCount rows into $tableName";
        if ($errorCount > 0) {
            echo " ($errorCount errors)";
        }
        if ($skippedCount > 0) {
            echo " ($skippedCount skipped)";
        }
        echo "\n";

        // After the classes generic insert, populate classes_people from the
        // Facilitating values we captured pre-insert. The legacy
        // classes.Facilitating column is gone; this is the canonical
        // CSV → junction translation path now.
        if ($tableName === 'classes' && !empty($facilitatorMap) && $classesIdirResolver !== null) {
            $facInsert = $db->prepare(
                "INSERT OR IGNORE INTO classes_people (class_id, person_id, role, date) VALUES (?, ?, 'Facilitator', '')"
            );
            $facInserted = 0;
            $facUnresolved = 0;
            foreach ($facilitatorMap as $classId => $facStr) {
                $idirs = preg_split('/[\s,]+/', trim($facStr)) ?: [];
                foreach ($idirs as $idir) {
                    $idir = trim($idir);
                    if ($idir === '') {
                        continue;
                    }
                    $personId = $classesIdirResolver($idir);
                    if ($personId === null) {
                        $facUnresolved++;
                        continue;
                    }
                    $facInsert->execute([$classId, $personId]);
                    if ($facInsert->rowCount() > 0) {
                        $facInserted++;
                    }
                }
            }
            echo "  → classes_people: $facInserted facilitator rows inserted";
            if ($facUnresolved > 0) {
                echo " ($facUnresolved IDIRs unresolved)";
            }
            echo "\n";
        }

        // After the courses generic insert, link each course flagged isMoodle to
        // the 'moodle' hosting platform via the courses_hosting_platforms junction
        // (courses.hosting_platform scalar is gone — hosting is MULTI-select now).
        // Mirrors the classes Facilitating → classes_people translation above.
        if ($tableName === 'courses' && !empty($moodleHostingCourseIds)) {
            $moodleHostingId = $db->query("SELECT id FROM hosting_platforms WHERE slug = 'moodle'")->fetchColumn();
            if ($moodleHostingId === false) {
                echo "  → hosting platform 'moodle' not found; skipped Moodle hosting links\n";
            } else {
                $hpInsert = $db->prepare(
                    "INSERT OR IGNORE INTO courses_hosting_platforms (course_id, hosting_platform_id) VALUES (?, ?)"
                );
                $hpInserted = 0;
                foreach (array_keys($moodleHostingCourseIds) as $courseId) {
                    $hpInsert->execute([$courseId, (int)$moodleHostingId]);
                    if ($hpInsert->rowCount() > 0) {
                        $hpInserted++;
                    }
                }
                echo "  → courses_hosting_platforms: $hpInserted Moodle hosting links inserted\n";
            }
        }

        echo "\n";
    }

    // Taxonomy FKs (topic_id, audience_id, delivery_method_id) were resolved
    // at row-insert time from the CSV's Topics/Audience/Method text columns.
    // Report any text values that didn't match a seeded lookup row.
    $totalUnresolved = array_sum(array_map('count', $unresolvedTaxonomy));
    if ($totalUnresolved > 0) {
        echo "  Unresolved taxonomy values (will be NULL FKs):\n";
        foreach ($unresolvedTaxonomy as $csvCol => $values) {
            foreach ($values as $val => $n) {
                echo "    {$csvCol}: \"{$val}\" ({$n} row" . ($n === 1 ? '' : 's') . ")\n";
            }
        }
    } else {
        echo "✓ Resolved all Topics/Audience/Method text to taxonomy FKs\n";
    }

    // Backfill role_level from legacy `super` column (CSV has Super but not role_level)
    // Legacy supers become admin (1); only the designated superadmins get level 2.
    // Skipped when --skip-people: the people table (incl. role_level) is preserved.
    if ($skipPeople) {
        echo "↷ Skipped role_level backfill (people table preserved).\n";
    } else {
        $superIdirs = ['ahaggett', 'bnovak', 'clan'];
        $superList = "'" . implode("', '", $superIdirs) . "'";
        $db->exec("UPDATE people SET role_level = 1 WHERE super = '1' AND idir NOT IN ($superList) AND (role_level IS NULL OR role_level = 0)");
        $db->exec("UPDATE people SET role_level = 2 WHERE idir IN ($superList)");
        $adminCount = $db->query("SELECT COUNT(*) FROM people WHERE role_level = 1")->fetchColumn();
        $superCount = $db->query("SELECT COUNT(*) FROM people WHERE role_level = 2")->fetchColumn();
        echo "✓ Backfilled role_level from `super` column ($adminCount admins, $superCount superadmin)\n";
    }

    // Normalize course team role names from CSV shorthand. Same map the
    // pre-insert ended_at succession pass grouped by — keep them in lockstep.
    $roleNormalizations = courseTeamRoleNormalizations();
    foreach ($roleNormalizations as $old => $new) {
        $db->prepare("UPDATE courses_people SET role = ? WHERE role = ?")->execute([$new, $old]);
    }
    echo "✓ Normalized course team role names (dev→Developer, steward→Course Steward)\n";

    // Backfill partner_contacts.person_id from idir. The partners JSON import
    // (line ~498) runs before people.csv, so the subquery in that INSERT
    // resolves to NULL for every contact. Most partner contacts are external
    // and won't resolve, but the few who are also staff need their FK linked.
    $db->exec("
        UPDATE partner_contacts
        SET person_id = (SELECT p.id FROM people p WHERE LOWER(p.idir) = LOWER(partner_contacts.idir))
        WHERE person_id IS NULL AND idir IS NOT NULL AND idir != ''
    ");
    $linkedContacts = (int)$db->query("SELECT COUNT(*) FROM partner_contacts WHERE person_id IS NOT NULL")->fetchColumn();
    echo "✓ Backfilled partner_contacts.person_id ($linkedContacts contacts linked to staff)\n";

    $linkStats = migrateLegacyCourseLinks($db);
    echo "✓ Backfilled courses_links from legacy course URL fields ({$linkStats['migrated']} migrated, {$linkStats['skipped_exists']} duplicates skipped, {$linkStats['skipped_flag']} flag values skipped)\n";

    // Seed course team roles if empty
    $roleCount = (int)$db->query("SELECT COUNT(*) FROM course_team_roles")->fetchColumn();
    if ($roleCount === 0) {
        $db->exec("INSERT INTO course_team_roles (name, description, importance, sort_order) VALUES
            ('Course Steward', 'Primary point of accountability for a course.', 'required', 1),
            ('Developer', 'Designs, builds, and maintains course content.', 'required', 2),
            ('Facilitator', 'Delivers the course to learners.', 'recommended', 3),
            ('Instructor', 'Subject-matter teacher for instructor-led courses.', 'recommended', 4),
            ('Subject Matter Expert', 'Provides specialized knowledge to inform course content.', 'optional', 5),
            ('Program Lead', 'Oversees a program of related courses.', 'optional', 6)");
        echo "✓ Seeded 6 course team roles\n\n";
    } else {
        echo "  Course team roles already populated ($roleCount roles)\n\n";
    }

    // Import functional map (skipped wholesale when --skip-functions is set —
    // functions, functions_people, and functions_teams are then left untouched).
    if ($skipFunctions) {
        echo "=== Importing Functional Map ===\n\n";
        echo "↷ Skipped functional map import (functions, functions_people, functions_teams preserved).\n\n";
    } else {
        echo "=== Importing Functional Map ===\n\n";

        $functionsFile = $dataDir . 'funmap-functions.csv';
        $functionsPeopleFile = $dataDir . 'functional-map-people.csv';

        if (file_exists($functionsFile)) {
            $functionsData = readImportCsvFile($functionsFile);
            $db->exec("DELETE FROM functions");

            $funcStmt = $db->prepare("INSERT OR IGNORE INTO functions (id, category, name, description) VALUES (?, ?, ?, ?)");
            $funcCount = 0;
            $maxId = 0;

            foreach ($functionsData as $row) {
                $id = (int)($row['id'] ?? 0);
                $category = $row['category'] ?? '';
                $name = $row['function'] ?? '';
                $desc = $row['description'] ?? null;
                if (!$id || !$name) {
                    continue;
                }

                // Fix duplicate id=25: assign next available id
                if ($id <= $maxId) {
                    $id = $maxId + 1;
                }
                $maxId = max($maxId, $id);

                $funcStmt->execute([$id, $category, $name, $desc ?: null]);
                $funcCount++;
            }
            echo "✓ Imported $funcCount functions\n";
        } else {
            echo "Warning: $functionsFile not found, skipping...\n";
        }

        if (file_exists($functionsPeopleFile)) {
            $fpData = readImportCsvFile($functionsPeopleFile);
            $db->exec("DELETE FROM functions_people");

            $fpStmt = $db->prepare("INSERT OR IGNORE INTO functions_people (function_id, person_id) SELECT ?, id FROM people WHERE idir = ? COLLATE NOCASE");
            $fpCount = 0;

            foreach ($fpData as $row) {
                $personIdir = $row['personid'] ?? '';
                $functionId = (int)($row['functionid'] ?? 0);
                if (!$personIdir || !$functionId) {
                    continue;
                }

                $fpStmt->execute([$functionId, $personIdir]);
                $fpCount += $fpStmt->rowCount();
            }
            echo "✓ Imported $fpCount function-people mappings\n";
        } else {
            echo "Warning: $functionsPeopleFile not found, skipping...\n";
        }
        echo "\n";

        // Import function descriptions and team associations from JSON (in import-data/)
        $functionsJsonFile = $importDataDir . 'functions.json';
        $functionsTeamsFile = $importDataDir . 'functions_teams.json';

        if (file_exists($functionsJsonFile)) {
            $jsonFunctions = json_decode(file_get_contents($functionsJsonFile), true) ?: [];
            $updateFn = $db->prepare("UPDATE functions SET category = ?, name = ?, description = ? WHERE id = ?");
            $insertFn = $db->prepare("INSERT OR IGNORE INTO functions (id, category, name, description) VALUES (?, ?, ?, ?)");
            $fnUpdated = 0;
            foreach ($jsonFunctions as $fn) {
                $updateFn->execute([$fn['category'], $fn['name'], $fn['description'] ?? '', $fn['id']]);
                if ($updateFn->rowCount() === 0) {
                    $insertFn->execute([$fn['id'], $fn['category'], $fn['name'], $fn['description'] ?? '']);
                }
                $fnUpdated++;
            }
            echo "✓ Updated $fnUpdated functions from functions.json (descriptions + categories)\n";
        }

        if (file_exists($functionsTeamsFile)) {
            $jsonTeams = json_decode(file_get_contents($functionsTeamsFile), true) ?: [];
            $db->exec("DELETE FROM functions_teams");
            $ftStmt = $db->prepare("INSERT OR IGNORE INTO functions_teams (function_id, team_id) VALUES (?, ?)");
            $ftCount = 0;
            foreach ($jsonTeams as $ft) {
                $ftStmt->execute([$ft['function_id'], $ft['team_id']]);
                $ftCount++;
            }
            echo "✓ Imported $ftCount function-team associations from functions_teams.json\n";
        }
        echo "\n";
    }

    // Import course change requests from JSON files
    echo "\n=== Importing Course Change Requests ===\n";
    require_once __DIR__ . '/import_change_requests.php';
    $changeRequestDir = $liveLegacy
        ? dirname(__DIR__) . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'lsapp' . DIRECTORY_SEPARATOR . 'course-change' . DIRECTORY_SEPARATOR . 'requests' . DIRECTORY_SEPARATOR
        : null;
    $changeResults = importChangeRequests($db, $changeRequestDir);
    echo "✓ Imported {$changeResults['imported']} change requests from {$changeResults['total_files']} files\n";
    if ($changeResults['timeline_entries'] > 0) {
        echo "  - {$changeResults['timeline_entries']} timeline entries\n";
    }
    if ($changeResults['files_recorded'] > 0) {
        echo "  - {$changeResults['files_recorded']} file references\n";
    }
    if (!empty($changeResults['errors'])) {
        echo "  - ⚠️ {$changeResults['skipped']} files skipped due to errors\n";
        foreach ($changeResults['errors'] as $changeError) {
            echo "    - $changeError\n";
        }
    }

    // Import resource reviews from legacy JSON
    $reviewDir = IMPORT_DATA_DIR . 'reviews';
    if (is_dir($reviewDir)) {
        echo "\n=== Importing Resource Reviews ===\n";
        $reviewFiles = glob($reviewDir . '/*.json');
        // Sort: modified versions first so base files (latest) overwrite
        usort($reviewFiles, function (string $a, string $b): int {
            $aHasMod = strpos(basename($a), '-modified-') !== false;
            $bHasMod = strpos(basename($b), '-modified-') !== false;
            if ($aHasMod !== $bHasMod) {
                return $aHasMod ? -1 : 1;
            }
            return strcmp($a, $b);
        });

        $rvInsert = $db->prepare("
            INSERT OR REPLACE INTO resource_reviews (
                review_id, status, created_at, created_by, updated_at, updated_by,
                resource_type, course_id, resource_name, resource_owner,
                delivery_method, duration, audience, topic, learning_outcomes, notes,
                measurable_outcomes, organizational_baseline, learning_metric, support_changing_skills,
                principle_learner_centre, principle_learner_centre_support,
                principle_business_priority, principle_business_priority_support,
                principle_available_jit, principle_available_jit_support,
                principle_empower_growth, principle_empower_growth_support,
                principle_promote_connectedness, principle_promote_connectedness_support,
                principle_anchor_content, principle_anchor_content_support,
                principle_encourage_reflection, principle_encourage_reflection_support,
                principle_overall_percent,
                meets_accessibility, meets_accessibility_detail,
                missing_content, missing_content_detail,
                reduces_risk, reduces_risk_detail,
                significant_reach, significant_reach_detail,
                recommended_updates, recommended_updates_detail, uncompleted_update_risk,
                resource_redirect, resource_redirect_detail
            ) VALUES (
                :review_id, :status, :created_at, :created_by, :updated_at, :updated_by,
                :resource_type, :course_id, :resource_name, :resource_owner,
                :delivery_method, :duration, :audience, :topic, :learning_outcomes, :notes,
                :measurable_outcomes, :organizational_baseline, :learning_metric, :support_changing_skills,
                :principle_learner_centre, :principle_learner_centre_support,
                :principle_business_priority, :principle_business_priority_support,
                :principle_available_jit, :principle_available_jit_support,
                :principle_empower_growth, :principle_empower_growth_support,
                :principle_promote_connectedness, :principle_promote_connectedness_support,
                :principle_anchor_content, :principle_anchor_content_support,
                :principle_encourage_reflection, :principle_encourage_reflection_support,
                :principle_overall_percent,
                :meets_accessibility, :meets_accessibility_detail,
                :missing_content, :missing_content_detail,
                :reduces_risk, :reduces_risk_detail,
                :significant_reach, :significant_reach_detail,
                :recommended_updates, :recommended_updates_detail, :uncompleted_update_risk,
                :resource_redirect, :resource_redirect_detail
            )
        ");

        $rvCount = 0;
        $rvSkipped = 0;
        foreach ($reviewFiles as $file) {
            $data = json_decode(file_get_contents($file));
            if (!$data || empty($data->AuditID)) {
                $rvSkipped++;
                continue;
            }

            $resourceType = ($data->resourceType ?? 'Course') === 'Course' ? 'Corporate catalog course' : ($data->resourceType ?? 'Course');
            $updatedAt = null;
            $editedBy = null;
            if (!empty($data->edited)) {
                $ts = $data->edited;
                if (preg_match('/^(\d{4}-\d{2}-\d{2}):?(\d{6})$/', $ts, $m)) {
                    $updatedAt = $m[1] . ' ' . substr($m[2], 0, 2) . ':' . substr($m[2], 2, 2) . ':' . substr($m[2], 4, 2);
                } elseif (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/', $ts)) {
                    $updatedAt = $ts;
                }
                $editedBy = $data->editedby ?? null;
            }
            $courseId = !empty($data->LSAppCourseid) ? $data->LSAppCourseid : null;
            $overallPct = !empty($data->BCPSPrincipleOverallPercent) ? (int)$data->BCPSPrincipleOverallPercent : null;
            if ($overallPct !== null && !in_array($overallPct, [25, 50, 75, 100], true)) {
                $overallPct = null;
            }

            // Helper closures for review field extraction
            // mixed (not ?string): $data is json_decode()'d WITHOUT assoc, so numeric
            // JSON fields arrive as int/float and would fatal a ?string param under
            // strict_types. (string)-cast inside cleanRvText handles them.
            $cleanRvText = fn(mixed $v): ?string => ($v === null || $v === '') ? null : trim(html_entity_decode((string) $v, ENT_QUOTES, 'UTF-8'));
            $cleanYN = fn(mixed $v): ?string => ($v === 'Yes' || $v === 'No') ? $v : null;
            $cleanUpdates = fn(mixed $v): ?string => ($v === 'Critical Updates' || $v === 'If Time Allows') ? $v : null;
            $extractPrinciple = function (mixed $v): ?string {
                if (is_array($v)) {
                    $hasYes = in_array('Yes', $v, true);
                    $hasNo = in_array('No', $v, true);
                    if ($hasYes && $hasNo) {
                        return 'Yes & No';
                    }
                    return $hasYes ? 'Yes' : ($hasNo ? 'No' : null);
                }
                return (is_string($v) && in_array($v, ['Yes', 'No'], true)) ? $v : null;
            };
            $combineSupport = function (object $d, string $prefix): ?string {
                $parts = [];
                foreach (['SupportYes', 'SupportNo', 'Support'] as $i => $suffix) {
                    $key = $prefix . $suffix;
                    if (!empty($d->$key)) {
                        if ($i < 2) {
                            $parts[] = html_entity_decode($d->$key, ENT_QUOTES, 'UTF-8');
                        } elseif (empty($parts)) {
                            $parts[] = html_entity_decode($d->$key, ENT_QUOTES, 'UTF-8');
                        }
                    }
                }
                $text = trim(implode("\n\n", $parts));
                return $text !== '' ? $text : null;
            };

            try {
                $rvInsert->execute([
                    ':review_id' => $data->AuditID,
                    ':status' => ($data->Status ?? '') === 'Completed' ? 'Completed' : 'Draft',
                    ':created_at' => $data->created ?? date('Y-m-d H:i:s'),
                    ':created_by' => $data->createdby ?? 'unknown',
                    ':updated_at' => $updatedAt,
                    ':updated_by' => $editedBy,
                    ':resource_type' => $resourceType,
                    ':course_id' => $courseId,
                    ':resource_name' => $cleanRvText($data->ResourceName ?? null) ?: 'Untitled',
                    ':resource_owner' => $cleanRvText($data->ResourceOwner ?? null),
                    ':delivery_method' => $cleanRvText($data->DeliveryMethod ?? null),
                    ':duration' => $cleanRvText($data->Duration ?? null),
                    ':audience' => $cleanRvText($data->Audience ?? null),
                    ':topic' => $cleanRvText($data->Topic ?? null),
                    ':learning_outcomes' => $cleanRvText($data->OverallCourseOutcomes ?? null),
                    ':notes' => $cleanRvText($data->Notes ?? null),
                    ':measurable_outcomes' => $cleanRvText($data->MeasurableOutcomesForOrganization ?? null),
                    ':organizational_baseline' => $cleanRvText($data->CurrentOrganizationalMeasureBaseline ?? null),
                    ':learning_metric' => $cleanRvText($data->LearningMetric ?? null),
                    ':support_changing_skills' => $cleanRvText($data->SupportChangingSkills ?? null),
                    ':principle_learner_centre' => $extractPrinciple($data->BCPSPrincipleLearnerCentre ?? null),
                    ':principle_learner_centre_support' => $combineSupport($data, 'BCPSPrincipleLearnerCentre'),
                    ':principle_business_priority' => $extractPrinciple($data->BCPSPrincipleAlignedBusinessPriority ?? null),
                    ':principle_business_priority_support' => $combineSupport($data, 'BCPSPrincipleAlignedBusinessPriority'),
                    ':principle_available_jit' => $extractPrinciple($data->BCPSPrincipleAvailableJIT ?? null),
                    ':principle_available_jit_support' => $combineSupport($data, 'BCPSPrincipleAvailableJIT'),
                    ':principle_empower_growth' => $extractPrinciple($data->BCPSPrincipleEmpowerGrowth ?? null),
                    ':principle_empower_growth_support' => $combineSupport($data, 'BCPSPrincipleEmpowerGrowth'),
                    ':principle_promote_connectedness' => $extractPrinciple($data->BCPSPrinciplePromoteConnectness ?? null),
                    ':principle_promote_connectedness_support' => $combineSupport($data, 'BCPSPrinciplePromoteConnectness'),
                    ':principle_anchor_content' => $extractPrinciple($data->BCPSPrincipleAnchorEstablishedContent ?? null),
                    ':principle_anchor_content_support' => $combineSupport($data, 'BCPSPrincipleAnchorEstablishedContent'),
                    ':principle_encourage_reflection' => $extractPrinciple($data->BCPSPrincipleEncourageReflection ?? null),
                    ':principle_encourage_reflection_support' => $combineSupport($data, 'BCPSPrincipleEncourageReflection'),
                    ':principle_overall_percent' => $overallPct,
                    ':meets_accessibility' => $cleanYN($data->MeetAccessibilityStandards ?? null),
                    ':meets_accessibility_detail' => $cleanRvText($data->MeetAccessibilityStandardsElaborate ?? null),
                    ':missing_content' => $cleanYN($data->MissingKeyContent ?? null),
                    ':missing_content_detail' => $cleanRvText($data->MissingKeyContentElaborate ?? null),
                    ':reduces_risk' => $cleanYN($data->ReduceRisk ?? null),
                    ':reduces_risk_detail' => $cleanRvText($data->ReduceRiskElaborate ?? null),
                    ':significant_reach' => $cleanYN($data->SignificantReach ?? null),
                    ':significant_reach_detail' => $cleanRvText($data->SignificantReachElaborate ?? null),
                    ':recommended_updates' => $cleanUpdates($data->WhatUpdates ?? null),
                    ':recommended_updates_detail' => $cleanRvText($data->WhatUpdatesElaborate ?? null),
                    ':uncompleted_update_risk' => $cleanRvText($data->UncompletedUpdateRisk ?? null),
                    ':resource_redirect' => $cleanYN($data->ResourceRedirect ?? null),
                    ':resource_redirect_detail' => $cleanRvText($data->ResourceRedirectElaborate ?? null),
                ]);
                $rvCount++;
            } catch (PDOException $e) {
                echo "  ERROR: " . basename($file) . ": " . $e->getMessage() . "\n";
            }
        }
        echo "✓ Imported $rvCount reviews from " . count($reviewFiles) . " JSON files";
        if ($rvSkipped > 0) {
            echo " ($rvSkipped skipped)";
        }
        echo "\n";
    }

    // Display summary
    echo "\n=== Import Summary ===\n";
    $tables = array_merge(array_values($jsonFiles), array_values($csvFiles));
    foreach ($tables as $table) {
        $count = $db->query("SELECT COUNT(*) FROM $table")->fetchColumn();
        echo sprintf("%-20s: %d records\n", $table, $count);
    }

    // Add functions to summary
    try {
        $count = $db->query("SELECT COUNT(*) FROM functions")->fetchColumn();
        echo sprintf("%-20s: %d records\n", 'functions', $count);
        $count = $db->query("SELECT COUNT(*) FROM functions_people")->fetchColumn();
        echo sprintf("%-20s: %d records\n", 'functions_people', $count);
    } catch (PDOException $e) {
        // Table might not exist yet
    }

    // Add resource reviews to summary
    try {
        $count = $db->query("SELECT COUNT(*) FROM resource_reviews")->fetchColumn();
        echo sprintf("%-20s: %d records\n", 'resource_reviews', $count);
    } catch (PDOException $e) {
        // Table might not exist yet
    }

    // Add guidance categories to summary
    try {
        $count = $db->query("SELECT COUNT(*) FROM courses_changes_categories")->fetchColumn();
        echo sprintf("%-20s: %d records\n", 'guidance_categories', $count);
    } catch (PDOException $e) {
        // Table might not exist yet
    }

    // Add course change tables to summary
    $changeTables = ['courses_changes', 'courses_changes_comments', 'courses_changes_timeline', 'courses_changes_files', 'courses_changes_links'];
    echo "\n=== Change Request Tables ===\n";
    foreach ($changeTables as $table) {
        try {
            $count = $db->query("SELECT COUNT(*) FROM $table")->fetchColumn();
            echo sprintf("%-25s: %d records\n", $table, $count);
        } catch (PDOException $e) {
            // Table might not exist yet
        }
    }

    // Special report for courses
    echo "\n=== Course Statistics ===\n";
    $activeCount = $db->query("SELECT COUNT(*) FROM courses WHERE status = 'Active'")->fetchColumn();
    $hubCount = $db->query("SELECT COUNT(*) FROM courses WHERE hub_published = 1")->fetchColumn();
    $totalCount = $db->query("SELECT COUNT(*) FROM courses")->fetchColumn();
    echo "Total courses: $totalCount\n";
    echo "Active courses: $activeCount\n";
    echo "Learning Hub courses: $hubCount\n";

    // Recreate audit triggers from the snapshot taken at the start.
    echo "\nRecreating audit triggers...\n";
    $recreated = 0;
    foreach ($auditTriggers as $trigger) {
        if (!empty($trigger['sql'])) {
            $db->exec($trigger['sql']);
            $recreated++;
        }
    }
    echo "✓ Recreated $recreated audit triggers\n";

    // Rebuild FTS index
    echo "\nRebuilding full-text search index...\n";
    $db->exec("INSERT INTO courses_fts(courses_fts) VALUES('rebuild')");
    $ftsCount = $db->query("SELECT COUNT(*) FROM courses_fts")->fetchColumn();
    echo "✓ FTS index rebuilt ($ftsCount courses indexed)\n";

    $db->exec("COMMIT");
    $db->exec("PRAGMA foreign_keys = ON");
    echo "\n✓ Transaction committed.\n";

    // Recover classes_people facilitator rows from the pre-migration backup.
    // The legacy classes.Facilitating column was dropped in the move to the
    // classes_people junction; CSV import doesn't carry that history forward,
    // so we replay it from the snapshot DB if one is present. No-op otherwise.
    // Release this script's PDO first — the subprocess needs an exclusive
    // write lock and SQLite's default (rollback-journal) mode won't grant one
    // while a sibling connection is still open against the same file.
    echo "\nRecovering classes_people facilitator history...\n";
    $db = null;
    passthru('php ' . escapeshellarg(__DIR__ . '/recover_classes_facilitators.php') . ' --if-source-exists');

    echo "\n✓ Import completed successfully!\n";
} catch (Exception $e) {
    if (isset($db) && $db !== null) {
        try {
            $db->exec("ROLLBACK");
            echo "Transaction rolled back — database unchanged.\n";
        } catch (Exception $_) {
        }
    }
    echo "Error: " . $e->getMessage() . "\n";
    exit(1);
}
