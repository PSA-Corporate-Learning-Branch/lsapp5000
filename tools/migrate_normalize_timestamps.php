<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase G.2 — Normalize timestamp formats in classes and courses tables.
 *
 * Canonical format: YYYY-MM-DD HH:MM:SS (SQLite datetime('now','localtime') output).
 *
 * classes.modified patterns found:
 *   - "2026-05-1413:39:20" (missing separator, 3406 rows)
 *   - "2024-04-24-0953"    (YYYY-MM-DD-HHMM, 121 rows)
 *   - "20260523133920"     (compact14, 18 rows)
 *   - "2024-04-24-09:53"   (YYYY-MM-DD-HH:MM, ~10 rows)
 *
 * classes.requested patterns found:
 *   - "2024-01-03T14:07:41" (ISO T-separator, 3553 rows)
 *   - "20260523133920"      (compact14, 2 rows)
 */

require_once __DIR__ . '/../includes/db_connection.php';

$db->beginTransaction();

try {
    // --- classes.modified ---

    // compact14: YYYYMMDDHHMMSS -> YYYY-MM-DD HH:MM:SS
    $n = $db->exec("
        UPDATE classes SET modified =
            substr(modified,1,4) || '-' || substr(modified,5,2) || '-' || substr(modified,7,2) || ' '
            || substr(modified,9,2) || ':' || substr(modified,11,2) || ':' || substr(modified,13,2)
        WHERE length(modified) = 14
          AND modified GLOB '[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]'
    ");
    echo "classes.modified compact14: $n rows\n";

    // YYYY-MM-DD-HHMM (no colon, no seconds): -> YYYY-MM-DD HH:MM:00
    $n = $db->exec("
        UPDATE classes SET modified =
            substr(modified,1,10) || ' ' || substr(modified,12,2) || ':' || substr(modified,14,2) || ':00'
        WHERE length(modified) = 15
          AND modified GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]-[0-9][0-9][0-9][0-9]'
    ");
    echo "classes.modified dash_HHMM: $n rows\n";

    // YYYY-MM-DD-HH:MM (with colon, no seconds): -> YYYY-MM-DD HH:MM:00
    $n = $db->exec("
        UPDATE classes SET modified =
            substr(modified,1,10) || ' ' || substr(modified,12) || ':00'
        WHERE length(modified) = 16
          AND modified GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]-[0-9][0-9]:[0-9][0-9]'
    ");
    echo "classes.modified dash_HH:MM: $n rows\n";

    // missing_separator: YYYY-MM-DDHH:MM:SS -> YYYY-MM-DD HH:MM:SS (length 18)
    $n = $db->exec("
        UPDATE classes SET modified =
            substr(modified,1,10) || ' ' || substr(modified,11)
        WHERE length(modified) = 18
          AND modified GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9][0-9][0-9]:[0-9][0-9]:[0-9][0-9]'
    ");
    echo "classes.modified missing_separator: $n rows\n";

    // --- classes.requested ---

    // compact14: YYYYMMDDHHMMSS -> YYYY-MM-DD HH:MM:SS
    $n = $db->exec("
        UPDATE classes SET requested =
            substr(requested,1,4) || '-' || substr(requested,5,2) || '-' || substr(requested,7,2) || ' '
            || substr(requested,9,2) || ':' || substr(requested,11,2) || ':' || substr(requested,13,2)
        WHERE length(requested) = 14
          AND requested GLOB '[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]'
    ");
    echo "classes.requested compact14: $n rows\n";

    // ISO T-separator: YYYY-MM-DDTHH:MM:SS -> YYYY-MM-DD HH:MM:SS
    $n = $db->exec("
        UPDATE classes SET requested = replace(requested, 'T', ' ')
        WHERE requested LIKE '%T%'
          AND requested GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]T[0-9][0-9]:[0-9][0-9]:[0-9][0-9]'
    ");
    echo "classes.requested ISO_T: $n rows\n";

    $db->commit();
} catch (\Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}

// Verify
echo "\nVerification:\n";
$bad = $db->query("
    SELECT COUNT(*) FROM classes
    WHERE modified IS NOT NULL AND modified != ''
      AND modified NOT GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9] [0-9][0-9]:[0-9][0-9]:[0-9][0-9]'
")->fetchColumn();
echo "  classes.modified non-canonical: $bad\n";

$bad2 = $db->query("
    SELECT COUNT(*) FROM classes
    WHERE requested IS NOT NULL AND requested != ''
      AND requested NOT GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9] [0-9][0-9]:[0-9][0-9]:[0-9][0-9]'
")->fetchColumn();
echo "  classes.requested non-canonical: $bad2\n";

echo "Done.\n";
