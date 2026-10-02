<?php

require_once __DIR__ . '/../includes/runtime_guard.php';

/**
 * Import learning outcomes from import-data/courses-w-objectives.csv into the
 * courses matched by item code.
 *
 * CSV shape: one row per course; "Course Code" holds one item code, two
 * comma-separated codes (an Active course and its "{Reserved}" Inactive twin —
 * both get the data), or nothing. "Learning Outcomes" is itself a
 * comma-separated list with CSV-style inner quoting for outcomes containing
 * commas. (The CSV's other columns — assessment, evaluation, owner, etc. —
 * are deliberately not imported.)
 *
 * Matching: exact courses.item_code first, then space→dash normalization
 * ("ITEM 814" → "ITEM-814"). Rows with no match are skipped and reported;
 * their outcomes are NOT created (no orphan taxonomy rows).
 *
 * Idempotent: outcomes attach via the create-or-attach service (case-
 * insensitive dedupe, INSERT OR IGNORE junction).
 *
 * Dry-run by default — everything runs in a transaction that is rolled back
 * unless --apply is passed.
 *
 * Usage: php tools/import_course_objectives.php [--apply] [path/to.csv]
 */

require_once __DIR__ . '/../includes/course_outcome_service.php';

/**
 * Parse a comma-separated cell that uses CSV-style inner quoting
 * (e.g. the Learning Outcomes list, or a multi-value assessment cell).
 *
 * @return list<string> trimmed, non-empty values
 */
function importObjectivesSplitList(string $cell): array
{
    $cell = trim($cell);
    if ($cell === '') {
        return [];
    }
    $parts = str_getcsv($cell, ',', '"', '');
    $out = [];
    foreach ($parts as $part) {
        $part = trim((string)$part);
        if ($part !== '') {
            $out[] = $part;
        }
    }
    return $out;
}

/** Normalize an item code for matching: trim + spaces→dashes ("ITEM 814" → "ITEM-814"). */
function importObjectivesNormalizeCode(string $raw): string
{
    return (string)preg_replace('/\s+/', '-', trim($raw));
}

/**
 * Read the CSV into structured rows.
 *
 * @return list<array{course_name: string, codes: list<string>, outcomes: list<string>}>
 */
function importObjectivesParseCsv(string $path): array
{
    $fh = fopen($path, 'r');
    if ($fh === false) {
        throw new RuntimeException("Could not open {$path}");
    }

    $header = fgetcsv($fh, null, ',', '"', '');
    if ($header === false) {
        fclose($fh);
        throw new RuntimeException("Empty CSV: {$path}");
    }
    // Strip the UTF-8 BOM the source export prepends to the first header cell.
    $header[0] = (string)preg_replace('/^\x{FEFF}/u', '', (string)$header[0]);
    $index = array_flip(array_map('trim', array_map('strval', $header)));
    foreach (['Course Name', 'Course Code', 'Learning Outcomes'] as $required) {
        if (!isset($index[$required])) {
            fclose($fh);
            throw new RuntimeException("CSV is missing the \"{$required}\" column");
        }
    }

    $rows = [];
    while (($cols = fgetcsv($fh, null, ',', '"', '')) !== false) {
        if ($cols === [null] || count($cols) === 1 && trim((string)$cols[0]) === '') {
            continue; // blank line
        }
        $cell = static fn(string $name): string => trim((string)($cols[$index[$name]] ?? ''));

        $codes = [];
        foreach (explode(',', $cell('Course Code')) as $code) {
            $code = importObjectivesNormalizeCode($code);
            if ($code !== '') {
                $codes[] = $code;
            }
        }

        $rows[] = [
            'course_name' => $cell('Course Name'),
            'codes' => $codes,
            'outcomes' => importObjectivesSplitList($cell('Learning Outcomes')),
        ];
    }
    fclose($fh);
    return $rows;
}

/**
 * Apply the parsed rows to the database.
 *
 * @param list<array{course_name: string, codes: list<string>, outcomes: list<string>}> $rows
 * @return array{report: list<string>, stats: array<string, int>}
 */
function runCourseObjectivesImport(PDO $db, array $rows, bool $apply): array
{
    $report = [];
    $stats = [
        'rows_matched' => 0,
        'rows_skipped' => 0,
        'courses_updated' => 0,
        'outcomes_created' => 0,
        'outcomes_attached' => 0,
    ];

    $findByCode = $db->prepare('SELECT course_id, course_name, status FROM courses WHERE item_code = ?');
    $findOutcome = $db->prepare('SELECT id FROM learning_outcomes WHERE name = ? COLLATE NOCASE');

    $db->beginTransaction();

    foreach ($rows as $row) {
        $label = $row['course_name'] !== '' ? $row['course_name'] : '(unnamed row)';

        if ($row['codes'] === []) {
            $stats['rows_skipped']++;
            $report[] = "SKIP (no code)   | {$label}";
            continue;
        }

        // Resolve every code on the row; a two-code row (Active + Reserved twin)
        // applies the same data to both matches.
        $matches = [];
        $unmatched = [];
        foreach ($row['codes'] as $code) {
            $findByCode->execute([$code]);
            $found = $findByCode->fetchAll(PDO::FETCH_ASSOC);
            if ($found === []) {
                $unmatched[] = $code;
            }
            foreach ($found as $courseRow) {
                $matches[$courseRow['course_id']] = $courseRow;
            }
        }
        foreach ($unmatched as $code) {
            $report[] = "NO MATCH         | {$code} | {$label}";
        }
        if ($matches === []) {
            $stats['rows_skipped']++;
            continue;
        }
        $stats['rows_matched']++;

        foreach ($matches as $courseId => $courseRow) {
            $courseTouched = false;

            foreach ($row['outcomes'] as $outcomeName) {
                $findOutcome->execute([trim(sanitizeText($outcomeName))]);
                $existedBefore = $findOutcome->fetchColumn() !== false;

                $result = attachOrCreateCourseOutcome($db, (string)$courseId, '', $outcomeName);
                if ($result['status'] === 'success') {
                    $stats['outcomes_attached']++;
                    $courseTouched = true;
                    if (!$existedBefore) {
                        $stats['outcomes_created']++;
                    }
                } elseif (in_array($result['status'], ['validation_failed', 'not_found'], true)) {
                    $report[] = "OUTCOME ERROR    | {$result['message']} | {$label}";
                }
            }

            if ($courseTouched) {
                $stats['courses_updated']++;
            }
            $report[] = sprintf(
                'MATCHED          | %s [%s] <- %s',
                $courseRow['course_name'],
                $courseRow['status'],
                $label
            );
        }
    }

    if ($apply) {
        $db->commit();
    } else {
        $db->rollBack();
    }

    return ['report' => $report, 'stats' => $stats];
}

// ── CLI entrypoint ──────────────────────────────────────────────────────────
if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0]) && realpath($_SERVER['argv'][0]) === realpath(__FILE__)) {
    enforceCliOnly();
    require_once __DIR__ . '/../includes/config.php';

    $args = array_slice($_SERVER['argv'], 1);
    $apply = in_array('--apply', $args, true);
    $paths = array_values(array_filter($args, static fn(string $a): bool => $a !== '--apply'));
    $csvPath = $paths[0] ?? __DIR__ . '/../import-data/courses-w-objectives.csv';

    if (!file_exists($csvPath)) {
        fwrite(STDERR, "CSV not found: {$csvPath}\n");
        exit(1);
    }

    $dbFile = DATABASE_PATH;
    if (!file_exists($dbFile)) {
        fwrite(STDERR, "Database not found at {$dbFile}\n");
        exit(1);
    }
    $db = new PDO("sqlite:{$dbFile}");
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('PRAGMA foreign_keys = ON');
    // The audit triggers on courses/learning_outcomes fire during the import.
    $db->sqliteCreateFunction('audit_actor', static fn() => 'import:course-objectives', 0);
    $db->sqliteCreateFunction('audit_ip', static fn() => 'cli', 0);
    $db->sqliteCreateFunction('audit_diff', static function (?string $o, ?string $n): ?string {
        return ($o === null || $n === null) ? null : ($o === $n ? null : json_encode(['old' => $o, 'new' => $n]));
    }, 2);

    echo '=== Course Objectives Import (' . ($apply ? 'APPLY' : 'DRY RUN') . ") ===\n\n";

    try {
        $result = runCourseObjectivesImport($db, importObjectivesParseCsv($csvPath), $apply);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        fwrite(STDERR, 'Import failed: ' . $e->getMessage() . "\n");
        exit(1);
    }

    foreach ($result['report'] as $line) {
        echo "  {$line}\n";
    }
    echo "\n";
    foreach ($result['stats'] as $key => $value) {
        echo str_pad($key, 20) . ": {$value}\n";
    }
    echo $apply ? "\nApplied.\n" : "\nDry run — nothing written. Re-run with --apply to commit.\n";
}
