<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Import Course Change Requests from JSON files.
 *
 * Function-only file — included by tools/import_csv_data.php, which passes its
 * own PDO into importChangeRequests($db). Do NOT require db_connection.php
 * here: that opens a second SQLite connection which collides with the parent's
 * locks (SQLITE_BUSY on PRAGMA journal_mode = WAL).
 */

/**
 * Canonicalize an approval_status value to the set allowed by the
 * courses_changes CHECK constraint. Legacy and new-UI variants map onto their
 * canonical equivalents; unknown values return null (caller records a warning).
 */
function normalizeApprovalStatus(?string $value): ?string
{
    if ($value === null) {
        return null;
    }
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    $canonical = [
        'pending' => 'Pending',
        'approved' => 'Approved',
        'on hold' => 'On Hold',
        'not required' => 'Not Required',
        'denied' => 'Denied',
        // Variants other UIs have written over the years.
        'pending approval' => 'Pending',
        'rejected' => 'Denied',
    ];
    return $canonical[strtolower($value)] ?? null;
}

/**
 * @param PDO $db
 * @return array{total_files: int, imported: int, skipped: int, errors: string[], timeline_entries: int, files_recorded: int}
 */
function importChangeRequests($db, ?string $jsonDirOverride = null)
{
    $jsonDir = $jsonDirOverride ?? __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'legacy-data' . DIRECTORY_SEPARATOR . 'course-change-requests' . DIRECTORY_SEPARATOR;
    $results = [
        'total_files' => 0,
        'imported' => 0,
        'skipped' => 0,
        'errors' => [],
        'timeline_entries' => 0,
        'files_recorded' => 0
    ];

    if (!is_dir($jsonDir)) {
        echo "Warning: Course change requests directory not found: $jsonDir\n";
        return $results;
    }

    // Get all JSON files
    $jsonFiles = glob($jsonDir . '*.json');
    $results['total_files'] = count($jsonFiles);

    if ($results['total_files'] === 0) {
        echo "No change request JSON files found in $jsonDir\n";
        return $results;
    }

    echo "Found {$results['total_files']} change request files to import...\n";

    // Legacy JSON stores actor fields as IDIR strings; resolve them to the
    // people.id FK the courses_changes tables now use (cached; NULL if unknown).
    $personIdCache = [];
    $resolvePersonId = function (?string $idir) use ($db, &$personIdCache): ?int {
        $idir = trim((string)$idir);
        if ($idir === '') {
            return null;
        }
        $key = strtolower($idir);
        if (!array_key_exists($key, $personIdCache)) {
            $stmt = $db->prepare("SELECT id FROM people WHERE LOWER(idir) = LOWER(?) LIMIT 1");
            $stmt->execute([$idir]);
            $id = $stmt->fetchColumn();
            $personIdCache[$key] = $id !== false ? (int)$id : null;
        }
        return $personIdCache[$key];
    };

    // Use a savepoint so this works both standalone and inside an outer transaction
    $db->exec("SAVEPOINT change_requests");

    try {
        foreach ($jsonFiles as $jsonFile) {
            $filename = basename($jsonFile);

            // Parse JSON file
            $jsonContent = file_get_contents($jsonFile);
            $data = json_decode($jsonContent, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                $results['errors'][] = "Failed to parse $filename: " . json_last_error_msg();
                $results['skipped']++;
                continue;
            }

            // Prepare change ID with CHG prefix for consistency
            $changeId = 'CHG' . $data['changeid'];

            $rawApproval = $data['approval_status'] ?? null;
            $approvalStatus = normalizeApprovalStatus(is_scalar($rawApproval) ? (string)$rawApproval : null);
            if ($approvalStatus === null && is_scalar($rawApproval) && trim((string)$rawApproval) !== '') {
                $results['errors'][] = "$filename: unknown approval_status \"$rawApproval\" stored as NULL";
            }

            // Per-file savepoint: one bad file is skipped and reported instead
            // of failing (and rolling back) the entire import run.
            $db->exec("SAVEPOINT change_request_file");

            try {
                $counts = importSingleChangeRequest($db, $data, $changeId, $approvalStatus, $resolvePersonId);
                $db->exec("RELEASE SAVEPOINT change_request_file");
            } catch (Exception $e) {
                $db->exec("ROLLBACK TO SAVEPOINT change_request_file");
                $db->exec("RELEASE SAVEPOINT change_request_file");
                $results['errors'][] = "$filename: " . $e->getMessage();
                $results['skipped']++;
                continue;
            }

            $results['timeline_entries'] += $counts['timeline_entries'];
            $results['files_recorded'] += $counts['files_recorded'];
            $results['imported']++;

            // Show progress
            if ($results['imported'] % 10 === 0) {
                echo "  Imported {$results['imported']} change requests...\n";
            }
        }

        $db->exec("RELEASE SAVEPOINT change_requests");
    } catch (Exception $e) {
        $db->exec("ROLLBACK TO SAVEPOINT change_requests");
        $results['errors'][] = "Database error: " . $e->getMessage();
        throw $e;
    }

    return $results;
}

/**
 * Write one parsed change-request file to the database: the main
 * courses_changes row (insert or update), then its timeline entries, links,
 * and file references. Runs inside the caller's per-file savepoint, so any
 * exception rolls back the whole file.
 *
 * @param PDO $db
 * @param array<string, mixed> $data
 * @param callable(?string): ?int $resolvePersonId
 * @return array{timeline_entries: int, files_recorded: int}
 */
function importSingleChangeRequest($db, array $data, string $changeId, ?string $approvalStatus, callable $resolvePersonId): array
{
    $counts = ['timeline_entries' => 0, 'files_recorded' => 0];

    // Check if change request already exists
    $checkStmt = $db->prepare("SELECT changeid FROM courses_changes WHERE changeid = ?");
    $checkStmt->execute([$changeId]);

    if ($checkStmt->fetch()) {
        // Update existing record
        $updateStmt = $db->prepare("
            UPDATE courses_changes SET
                courseid = ?,
                category = ?,
                description = ?,
                scope = ?,
                urgent = ?,
                progress = ?,
                approval_status = ?,
                assign_to_id = ?,
                crm_ticket_reference = ?,
                date_created = ?,
                date_modified = ?,
                created_by_id = ?,
                modified_by_id = ?
            WHERE changeid = ?
        ");

        $updateStmt->execute([
            $data['courseid'],
            $data['category'] ?? 'General Update',
            $data['description'] ?? '',
            $data['scope'] ?? null,
            isset($data['urgent']) ? ($data['urgent'] ? 1 : 0) : 0,
            $data['progress'] ?? 'Not Started',
            $approvalStatus,
            $resolvePersonId($data['assign_to'] ?? null),
            $data['crm_ticket_reference'] ?? null,
            $data['date_created'] ?? time(),
            $data['date_modified'] ?? $data['date_created'] ?? time(),
            $resolvePersonId($data['created_by'] ?? null),
            $resolvePersonId($data['modified_by'] ?? null),
            $changeId
        ]);
    } else {
        // Insert new change request
        $insertStmt = $db->prepare("
            INSERT INTO courses_changes (
                changeid, courseid, category, description, scope,
                urgent, progress, approval_status, assign_to_id,
                crm_ticket_reference, date_created, date_modified,
                created_by_id, modified_by_id
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $insertStmt->execute([
            $changeId,
            $data['courseid'],
            $data['category'] ?? 'General Update',
            $data['description'] ?? '',
            $data['scope'] ?? null,
            isset($data['urgent']) ? ($data['urgent'] ? 1 : 0) : 0,
            $data['progress'] ?? 'Not Started',
            $approvalStatus,
            $resolvePersonId($data['assign_to'] ?? null),
            $data['crm_ticket_reference'] ?? null,
            $data['date_created'] ?? time(),
            $data['date_modified'] ?? $data['date_created'] ?? time(),
            $resolvePersonId($data['created_by'] ?? null),
            $resolvePersonId($data['modified_by'] ?? null)
        ]);
    }

    // Import timeline entries
    if (!empty($data['timeline']) && is_array($data['timeline'])) {
        // Clear existing timeline + comment entries for this change; re-import is
        // authoritative (comments now live in their own table). (#106)
        $db->prepare("DELETE FROM courses_changes_timeline WHERE changeid = ?")->execute([$changeId]);
        $db->prepare("DELETE FROM courses_changes_comments WHERE changeid = ?")->execute([$changeId]);

        $timelineStmt = $db->prepare("
            INSERT INTO courses_changes_timeline (
                changeid, field, previous_value, new_value, changed_by_id, changed_at
            ) VALUES (?, ?, ?, ?, ?, ?)
        ");

        // Comments are a first-class entity, not a timeline event. (#106)
        $commentStmt = $db->prepare("
            INSERT INTO courses_changes_comments (
                changeid, comment, created_by_id, created_at
            ) VALUES (?, ?, ?, ?)
        ");

        foreach ($data['timeline'] as $entry) {
            $field = $entry['field'] ?? 'unknown';

            // Convert array/object values to JSON strings
            $previousValue = $entry['previous_value'] ?? null;
            $newValue = $entry['new_value'] ?? null;

            if (is_array($previousValue) || is_object($previousValue)) {
                $previousValue = json_encode($previousValue);
            }
            if (is_array($newValue) || is_object($newValue)) {
                $newValue = json_encode($newValue);
            }

            // Legacy comment entries carried the text in new_value — route them to
            // the dedicated comments table instead of re-materializing them in the
            // timeline. (#106)
            if ($field === 'comment') {
                $commentStmt->execute([
                    $changeId,
                    $newValue,
                    $resolvePersonId($entry['changed_by'] ?? null),
                    $entry['changed_at'] ?? time()
                ]);
                $counts['timeline_entries']++;
                continue;
            }

            $timelineStmt->execute([
                $changeId,
                $field,
                $previousValue,
                $newValue,
                $resolvePersonId($entry['changed_by'] ?? null),
                $entry['changed_at'] ?? time()
            ]);
            $counts['timeline_entries']++;
        }
    }

    // Import links
    if (!empty($data['links']) && is_array($data['links'])) {
        // Clear existing links for this change
        $deleteLinksStmt = $db->prepare("DELETE FROM courses_changes_links WHERE changeid = ?");
        $deleteLinksStmt->execute([$changeId]);

        $linksStmt = $db->prepare("
            INSERT INTO courses_changes_links (
                changeid, url, description, created_at
            ) VALUES (?, ?, ?, ?)
        ");

        foreach ($data['links'] as $link) {
            if (is_string($link)) {
                // Simple URL string
                $linksStmt->execute([
                    $changeId,
                    $link,
                    null,
                    time()
                ]);
            } elseif (is_array($link)) {
                // Link object with URL and description
                $linksStmt->execute([
                    $changeId,
                    $link['url'] ?? $link[0] ?? '',
                    $link['description'] ?? $link[1] ?? null,
                    $link['created_at'] ?? time()
                ]);
            }
        }
    }

    // Import file references
    if (!empty($data['files']) && is_array($data['files'])) {
        // Clear existing file records for this change
        $deleteFilesStmt = $db->prepare("DELETE FROM courses_changes_files WHERE changeid = ?");
        $deleteFilesStmt->execute([$changeId]);

        $filesStmt = $db->prepare("
            INSERT INTO courses_changes_files (
                changeid, filename, original_filename, uploaded_at, uploaded_by_id
            ) VALUES (?, ?, ?, ?, ?)
        ");

        foreach ($data['files'] as $file) {
            if (is_string($file)) {
                // Simple filename string
                $filesStmt->execute([
                    $changeId,
                    $file,
                    $file,
                    $data['date_created'] ?? time(),
                    $resolvePersonId($data['created_by'] ?? null)
                ]);
                $counts['files_recorded']++;
            } elseif (is_array($file)) {
                // File object with metadata
                $filesStmt->execute([
                    $changeId,
                    $file['filename'] ?? $file['name'] ?? 'unknown',
                    $file['original_filename'] ?? $file['filename'] ?? $file['name'] ?? 'unknown',
                    $file['uploaded_at'] ?? $data['date_created'] ?? time(),
                    $resolvePersonId($file['uploaded_by'] ?? $data['created_by'] ?? null)
                ]);
                $counts['files_recorded']++;
            }
        }
    }

    return $counts;
}

// Run import if executed directly
if (php_sapi_name() === 'cli' && basename(__FILE__) === basename($_SERVER['PHP_SELF'] ?? '')) {
    echo "Importing Course Change Requests from JSON files...\n";
    echo "================================================\n\n";

    try {
        $results = importChangeRequests($db);

        echo "\n✅ Import completed successfully!\n";
        echo "  Files processed: {$results['total_files']}\n";
        echo "  Changes imported: {$results['imported']}\n";
        echo "  Timeline entries: {$results['timeline_entries']}\n";
        echo "  Files recorded: {$results['files_recorded']}\n";

        if ($results['skipped'] > 0) {
            echo "  Skipped: {$results['skipped']}\n";
        }

        if (!empty($results['errors'])) {
            echo "\n⚠️ Errors encountered:\n";
            foreach ($results['errors'] as $error) {
                echo "  - $error\n";
            }
        }
    } catch (Exception $e) {
        echo "\n❌ Import failed: " . $e->getMessage() . "\n";
        exit(1);
    }
}
