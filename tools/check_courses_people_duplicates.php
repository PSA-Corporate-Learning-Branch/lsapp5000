<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Read-only diagnostic: is anyone on a course team twice?
 *
 * courses_people is keyed PRIMARY KEY (course_id, person_id, role, date), so
 * `date` participates in identity. Re-adding someone who is already on a team
 * does not conflict — it inserts a second row with a different date. Nothing
 * prevents two concurrently-active rows for the same (course, person, role).
 *
 * The needed constraint is a UNIQUE index on (course_id, person_id, role)
 * WHERE ended_at IS NULL. NOT the existing idx_courses_people_active — that is
 * on (course_id, role), and making it unique would allow only one person per
 * role per course, rejecting the 80 courses that already share a role between
 * two people. `role` belongs in the key because one person can hold several
 * roles on a course (318 do). Partial on ended_at so retire -> return is
 * unaffected: a retired row leaves the index entirely.
 *
 * It is user-visible. course.php reads the team with no DISTINCT and no GROUP
 * BY, so a duplicated row renders the person twice on the course page and is
 * counted twice for required-role warnings. course_team_roles_admin.php counts
 * every row per role, inflating its totals too.
 *
 * Writes nothing. Run against PROD — the dev database is not trustworthy for
 * this (see tools/check_people_id_integrity.php).
 *
 * Usage:
 *   php tools/check_courses_people_duplicates.php
 *   php tools/check_courses_people_duplicates.php --db="D:\path\to\course_management.db"
 *
 * Exit 0 = clean, 2 = duplicates found, 1 = could not run.
 */

$options = getopt('', ['db:']);

$dbFile = $options['db'] ?? null;
if ($dbFile === null) {
    require_once __DIR__ . '/../includes/config.php';
    $dbFile = DATABASE_PATH;
    $source = 'config.php (DATABASE_PATH)';
} else {
    $source = '--db argument';
}

echo "Course Team Duplicate Check\n";
echo str_repeat('=', 78) . "\n";
echo "Database : $dbFile\n";
echo "Resolved from: $source\n";

if (!file_exists($dbFile)) {
    fwrite(STDERR, "\nERROR: no database at that path.\n");
    fwrite(STDERR, "Re-run with --db=\"<full path to .db>\" if config is not visible to the CLI.\n");
    exit(1);
}

echo "Size     : " . number_format((int)filesize($dbFile)) . " bytes\n\n";

try {
    $db = new PDO('sqlite:file:' . str_replace('\\', '/', $dbFile) . '?mode=ro');
} catch (\Throwable $e) {
    $db = new PDO('sqlite:' . $dbFile);
}
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$total = 0;
foreach ([
    'courses_people' => ['parent' => 'courses', 'parentKey' => 'course_id', 'label' => 'course_name', 'own' => 'course_id'],
    'classes_people' => ['parent' => 'classes', 'parentKey' => 'class_id',  'label' => 'course_name', 'own' => 'class_id'],
] as $table => $meta) {
    $own = $meta['own'];

    $rows = $db->query("
        SELECT t.$own AS parent_id, t.person_id, t.role,
               COUNT(*) AS n,
               GROUP_CONCAT(COALESCE(NULLIF(t.date, ''), '(no date)'), '  ~  ') AS dates
        FROM $table t
        WHERE t.ended_at IS NULL
        GROUP BY t.$own, t.person_id, t.role
        HAVING COUNT(*) > 1
        ORDER BY COUNT(*) DESC, t.$own
    ")->fetchAll(PDO::FETCH_ASSOC);

    $rowCount = (int)$db->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    echo "$table — " . number_format($rowCount) . " rows, "
        . count($rows) . " duplicate-active group(s)\n";
    echo str_repeat('-', 78) . "\n";

    if (!$rows) {
        echo "  clean\n\n";
        continue;
    }

    $who = $db->prepare("SELECT idir, COALESCE(NULLIF(preferred_name,''), name) AS nm FROM people WHERE id = ?");
    $what = $db->prepare("SELECT {$meta['label']} FROM {$meta['parent']} WHERE {$meta['parentKey']} = ?");

    foreach ($rows as $r) {
        $who->execute([(int)$r['person_id']]);
        $person = $who->fetch(PDO::FETCH_ASSOC) ?: ['idir' => '?', 'nm' => '(unknown person)'];

        $what->execute([$r['parent_id']]);
        $parentName = (string)($what->fetchColumn() ?: '(no parent row)');

        printf(
            "  %s  x%d\n    %s (%s) as %s\n    on %s [%s]\n    dates: %s\n\n",
            $r['parent_id'],
            (int)$r['n'],
            $person['nm'],
            $person['idir'],
            $r['role'],
            substr($parentName, 0, 52),
            $r['parent_id'],
            $r['dates']
        );
        $total++;
    }
}

echo str_repeat('=', 78) . "\n";
if ($total === 0) {
    echo "VERDICT: CLEAN — nobody holds the same role on the same course/class twice.\n";
    echo "idx_courses_people_one_active can be created with no dedup needed.\n";
    exit(0);
}

echo "VERDICT: $total duplicate-active group(s).\n\n";
echo "Each renders the person twice on the course page (course.php reads the team\n";
echo "with no DISTINCT) and inflates the per-role counts on the role admin page.\n\n";
echo "Fix: php tools/migrate_dedupe_courses_people.php --dry-run, then without.\n";
echo "It keeps the LATEST date in each group and adds a UNIQUE index on\n";
echo "(course_id, person_id, role) WHERE ended_at IS NULL so it cannot recur.\n\n";
echo "Note what that does NOT touch. Retire -> return keeps every stint (the\n";
echo "index is partial on ended_at, so a retired row leaves it). One person can\n";
echo "still hold several roles on a course, and several people can still share a\n";
echo "role. Only concurrent duplicates go.\n\n";
echo "Nothing was modified by this check.\n";
exit(2);
