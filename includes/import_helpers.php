<?php

/**
 * Pure, strict-typed helpers extracted from tools/import_csv_data.php so the
 * legacy CSV importer's transformation logic is unit-testable.
 *
 * Behaviour is preserved verbatim from the original procedural functions, with
 * ONE deliberate fix (see normalizeImportDatetime): time components are now
 * range-validated before being emitted, instead of producing a plausible-but-
 * invalid datetime string like "2021-01-01 25:61:99".
 *
 * NOTE: includes/import_verifier.php carries near-twins (importerCleanString,
 * importerNormalizeDatetime) that already diverge from these (T vs space
 * separator, '0' handling). Converging them is a separate follow-up — do not
 * assume the verifier mirrors this file exactly.
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * Normalise Word/Outlook paste artifacts and strip control characters.
 * Returns the input unchanged when null or empty.
 */
function cleanImportString(?string $str): ?string
{
    if ($str === null || $str === '') {
        return $str;
    }

    // Remove BOM if present
    $str = str_replace("\xEF\xBB\xBF", '', $str);

    // Replace various quotes and dashes with standard versions
    $replacements = [
        "\xe2\x80\x98" => "'",  // left single quote
        "\xe2\x80\x99" => "'",  // right single quote
        "\xe2\x80\x9c" => '"',  // left double quote
        "\xe2\x80\x9d" => '"',  // right double quote
        "\xe2\x80\x93" => '-',  // en dash
        "\xe2\x80\x94" => '--', // em dash
        "\xe2\x80\xa6" => '...', // ellipsis
        "\xe2\x80\xa2" => '*',  // bullet
        "\xc2\xa0" => ' ',      // non-breaking space
        "\r\n" => "\n",         // Windows line endings
        "\r" => "\n"            // Mac line endings
    ];

    $str = str_replace(array_keys($replacements), array_values($replacements), $str);

    // Decode HTML entities (e.g. &apos; &amp; &quot;) that appear in source data
    $str = html_entity_decode($str, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    // Remove any remaining non-printable characters except newlines and tabs
    $str = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $str) ?? '';

    return trim($str);
}

/**
 * Are HH:MM:SS components within valid clock ranges?
 * Seconds are optional (pass null to skip).
 */
function importTimeComponentsValid(string $hour, string $minute, ?string $second = null): bool
{
    $h = (int) $hour;
    $m = (int) $minute;
    if ($h < 0 || $h > 23 || $m < 0 || $m > 59) {
        return false;
    }
    if ($second !== null) {
        $s = (int) $second;
        if ($s < 0 || $s > 59) {
            return false;
        }
    }
    return true;
}

/**
 * Normalize assorted legacy datetime formats toward ISO-ish output.
 *
 * Returns null for empty input (preserves the importer's empty() semantics, so
 * "0" also maps to null). Falls back to the original string when nothing parses.
 *
 * FIX vs. the original: each branch that reassembles a time now range-validates
 * the hour/minute/second before emitting; an out-of-range time (e.g. 14-digit
 * "20210101256199") falls back to the date-only form rather than fabricating an
 * invalid "2021-01-01 25:61:99".
 */
function normalizeImportDatetime(?string $dateStr): ?string
{
    if (empty($dateStr)) { // empty() also covers null and '0' (preserves original behaviour)
        return null;
    }

    $dateStr = trim($dateStr);

    // Already in canonical format (YYYY-MM-DD or YYYY-MM-DD HH:MM:SS)
    if (preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $dateStr)) {
        return $dateStr;
    }

    // ISO 8601 with T separator — normalize to space
    if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})$/', $dateStr, $m)) {
        return "$m[1] $m[2]";
    }

    // YYYYMMDDHHMMSS format (14 digits)
    if (preg_match('/^\d{14}$/', $dateStr)) {
        $year = substr($dateStr, 0, 4);
        $month = substr($dateStr, 4, 2);
        $day = substr($dateStr, 6, 2);
        $hour = substr($dateStr, 8, 2);
        $minute = substr($dateStr, 10, 2);
        $second = substr($dateStr, 12, 2);

        // Validate the date components
        if (checkdate((int)$month, (int)$day, (int)$year)) {
            return importTimeComponentsValid($hour, $minute, $second)
                ? "$year-$month-$day $hour:$minute:$second"
                : "$year-$month-$day";
        }
    }

    // YYYY-MM-DD-HH:MM format (classes.csv Requested format)
    if (preg_match('/^\d{4}-\d{2}-\d{2}-\d{2}:\d{2}$/', $dateStr)) {
        $parts = explode('-', $dateStr);
        if (count($parts) === 4) {
            $year = $parts[0];
            $month = $parts[1];
            $day = $parts[2];
            $timePart = $parts[3]; // HH:MM

            if (checkdate((int)$month, (int)$day, (int)$year)) {
                [$hh, $mm] = explode(':', $timePart);
                return importTimeComponentsValid($hh, $mm)
                    ? "$year-$month-$day $timePart:00"
                    : "$year-$month-$day";
            }
        }
    }

    // YYYYMMDDHHMMSS without separators but potentially malformed (like 2021-08-2313:54:27)
    if (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})(\d{2}):?(\d{2}):?(\d{2})$/', $dateStr, $matches)) {
        $year = $matches[1];
        $month = $matches[2];
        $day = $matches[3];
        $hour = $matches[4];
        $minute = $matches[5];
        $second = $matches[6];

        if (checkdate((int)$month, (int)$day, (int)$year)) {
            return importTimeComponentsValid($hour, $minute, $second)
                ? "$year-$month-$day $hour:$minute:$second"
                : "$year-$month-$day";
        }
    }

    // YYYYMMDD format (8 digits)
    if (preg_match('/^\d{8}$/', $dateStr)) {
        $year = substr($dateStr, 0, 4);
        $month = substr($dateStr, 4, 2);
        $day = substr($dateStr, 6, 2);

        // Validate the date components
        if (checkdate((int)$month, (int)$day, (int)$year)) {
            return "$year-$month-$day";
        }
    }

    // Try to parse other common formats using DateTime
    try {
        $dateFormats = [
            'Y-m-d H:i:s',
            'Y/m/d H:i:s',
            'Y/m/d',
            'm/d/Y H:i:s',
            'm/d/Y',
            'd/m/Y H:i:s',
            'd/m/Y',
            'Y-m-d H:i',
            'Y/m/d H:i',
            'm/d/Y H:i',
            'd/m/Y H:i'
        ];

        foreach ($dateFormats as $format) {
            $date = DateTime::createFromFormat($format, $dateStr);
            if ($date !== false) {
                // Return in ISO 8601 format
                if (strpos($format, 'H:i') !== false) {
                    return $date->format('Y-m-d\TH:i:s');
                } else {
                    return $date->format('Y-m-d');
                }
            }
        }
    } catch (Exception $e) {
        // If all parsing fails, log and return original
        app_log('warning', "Failed to parse datetime: $dateStr");
    }

    // Return original if we can't parse it
    return $dateStr;
}

/**
 * Read a CSV file with encoding detection + BOM stripping, returning one
 * header=>cell map per row. Short rows are padded, long rows truncated, so
 * array_combine() never fails on a ragged row.
 *
 * @return list<array<string, ?string>>
 */
function readImportCsvFile(string $filePath): array
{
    // Read file content and handle encoding
    $content = file_get_contents($filePath);
    if ($content === false) {
        return [];
    }

    // Detect and convert encoding if needed
    $encoding = mb_detect_encoding($content, ['UTF-8', 'ISO-8859-1', 'Windows-1252'], true);
    if ($encoding && $encoding !== 'UTF-8') {
        $content = mb_convert_encoding($content, 'UTF-8', $encoding);
    }

    // Remove BOM if present
    $content = str_replace("\xEF\xBB\xBF", '', $content);

    // Create temp file with cleaned content
    $tempFile = tempnam(sys_get_temp_dir(), 'csv_');
    file_put_contents($tempFile, $content);

    // Open and read CSV with unbounded line length (length=0). Passing
    // a non-zero length here truncates rows whose content exceeds the
    // buffer (e.g. a class with a very long HTML RequestNotes value),
    // which leaves the row half-imported with trailing columns NULL.
    $handle = fopen($tempFile, 'r');
    $data = [];

    if ($handle !== false) {
        $headers = fgetcsv($handle, 0, ',', '"', '\\');
        if ($headers) {
            $headers = array_map('cleanImportString', $headers);

            while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                // Pad row if it's shorter than headers (happens with empty trailing columns)
                if (count($row) < count($headers)) {
                    $row = array_pad($row, count($headers), '');
                } elseif (count($row) > count($headers)) {
                    // Truncate if longer (shouldn't happen but just in case)
                    $row = array_slice($row, 0, count($headers));
                }

                $cleanRow = array_map('cleanImportString', $row);
                $data[] = array_combine($headers, $cleanRow);
            }
        }

        fclose($handle);
    }

    unlink($tempFile);

    return $data;
}

/**
 * Canonical course-team role names for the legacy import.
 *
 * Shared by two steps in tools/import_csv_data.php: the pre-insert succession
 * pass (which must group rows by their FINAL role name) and the post-insert
 * SQL normalization — if the two disagreed, one succession could split across
 * two role spellings and leave two "current" people.
 *
 * @return array<string, string> raw CSV value => canonical role name
 */
function courseTeamRoleNormalizations(): array
{
    return ['dev' => 'Developer', 'steward' => 'Course Steward'];
}

/**
 * Compute ended_at for legacy course-team rows by succession (issue #280).
 *
 * The legacy CSV has no "ended" column — a role change is just a new row
 * with a later date, and legacy treats only the most recent row per
 * (course, role) as current. Each row's ended_at is the earliest strictly
 * later date within its (course, role) group; the latest row gets null.
 * Same-date rows never close each other, and a null/unknown date sorts as
 * earliest.
 *
 * This must run BEFORE the rows are inserted: a returning steward's second
 * stint would otherwise violate idx_courses_people_one_active (one active
 * row per course+person+role) and be dropped by the importer's per-row
 * error handler — silently leaving the wrong person current.
 *
 * @param list<array{course: string, role: string, date: ?string}> $rows
 *        course and role already canonical, date already normalized
 * @return array<int, ?string> ended_at per row, keyed like $rows
 */
function computeCourseTeamEndedAt(array $rows): array
{
    $groups = [];
    foreach ($rows as $i => $row) {
        $groups[$row['course'] . "\0" . $row['role']][] = $i;
    }

    $endedAt = array_map(fn () => null, $rows);
    foreach ($groups as $indexes) {
        usort($indexes, fn (int $a, int $b) =>
            [$rows[$a]['date'] ?? '', $a] <=> [$rows[$b]['date'] ?? '', $b]);

        $n = count($indexes);
        for ($p = 0; $p < $n; $p++) {
            $current = $rows[$indexes[$p]]['date'] ?? '';
            for ($q = $p + 1; $q < $n; $q++) {
                $next = $rows[$indexes[$q]]['date'] ?? '';
                if ($next > $current) {
                    $endedAt[$indexes[$p]] = $next;
                    break;
                }
            }
        }
    }
    return $endedAt;
}
