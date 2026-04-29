<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

/**
 * One-time backfill: decode HTML entities (&amp;, &lt;, &#039;, &quot;, etc.)
 * out of existing courses.CourseName rows. The Stage 1 sync used to
 * htmlspecialchars() the name on its way to the intermediate CSV, which then
 * landed encoded in the DB; that has been corrected, but historical rows
 * remain wrong.
 *
 * Pass --apply to write changes. Without it, runs in dry-run / report mode.
 *
 * Audit triggers fire on UPDATE; expect one audit_log row per modified
 * course. FTS5 is rebuilt at the end so the search index reflects decoded
 * values.
 */

$apply = in_array('--apply', $argv ?? [], true);

$dbPath = DATABASE_PATH;
if (!file_exists($dbPath)) {
    fwrite(STDERR, "Database not found at: $dbPath\n");
    exit(1);
}

$db = new PDO("sqlite:$dbPath");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Audit triggers on courses use these custom functions; register so an
// UPDATE here records who/what changed instead of failing silently.
$db->sqliteCreateFunction('audit_actor', fn () => 'migrate_course_name_decode', 0);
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
    return empty($diff) ? null : json_encode($diff);
}, 2);

$candidates = $db->query("
    SELECT CourseID, CourseName
      FROM courses
     WHERE CourseName LIKE '%&%;%'
")->fetchAll(PDO::FETCH_ASSOC);

if (empty($candidates)) {
    echo "No course names contain HTML entities. Nothing to do.\n";
    exit(0);
}

$updateStmt = $db->prepare("UPDATE courses SET CourseName = :name WHERE CourseID = :id");

$changed = 0;
$unchanged = 0;
echo ($apply ? "APPLY" : "DRY-RUN") . " — decoding " . count($candidates) . " candidate row(s):\n\n";

foreach ($candidates as $row) {
    $original = $row['CourseName'];
    $decoded  = html_entity_decode($original, ENT_QUOTES | ENT_HTML5);
    if ($decoded === $original) {
        $unchanged++;
        continue;
    }
    echo "  {$row['CourseID']}\n";
    echo "    OLD: \"$original\"\n";
    echo "    NEW: \"$decoded\"\n";
    if ($apply) {
        $updateStmt->execute([':name' => $decoded, ':id' => $row['CourseID']]);
    }
    $changed++;
}

echo "\nSummary:\n";
echo "  Candidates examined: " . count($candidates) . "\n";
echo "  Names changed:       $changed\n";
echo "  Names unchanged:     $unchanged\n";

if ($apply) {
    try {
        $db->exec("INSERT INTO courses_fts(courses_fts) VALUES('rebuild')");
        echo "  FTS index rebuilt.\n";
    } catch (PDOException $e) {
        echo "  Warning: failed to rebuild FTS index: " . $e->getMessage() . "\n";
    }
} else {
    echo "\nDry run only — pass --apply to commit.\n";
}
