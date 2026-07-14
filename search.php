<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth();

$q = trim($_GET['q'] ?? '');
$page_title = $q ? "Search: $q" : 'Search';
$base = APP_BASE_PATH;

/**
 * HTML-escape $text and wrap every occurrence of the search term(s) in <mark>
 * so matches stand out inside a result row. Matching is case-insensitive and
 * substring-based ("briw" lights up inside "briwster"); each whitespace token is
 * highlighted independently. Escaping happens on both sides so the pattern and
 * the text live in the same encoded space and never split an HTML entity.
 *
 * Returns ready-to-echo HTML — do not pass the result back through htmlspecialchars().
 */
function highlightTerms(string $text, string $query): string
{
    $safe = htmlspecialchars($text, ENT_QUOTES);
    $tokens = preg_split('/\s+/', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (!$tokens) {
        return $safe;
    }
    $escaped = array_map(
        static fn (string $t): string => preg_quote(htmlspecialchars($t, ENT_QUOTES), '/'),
        $tokens
    );
    $highlighted = preg_replace('/(' . implode('|', $escaped) . ')/i', '<mark>$1</mark>', $safe);

    return $highlighted ?? $safe;
}

/**
 * Build a URL text-fragment directive so clicking a result also scrolls to and
 * highlights the search terms on the destination page — the browser-native
 * "scroll to text" feature (e.g. course.php?id=5#:~:text=briw). Each
 * whitespace-separated token becomes its own text= directive. Returns '' when empty.
 *
 * Note: browsers highlight only the first, whole-word match of each term, so this
 * complements — rather than replaces — the in-row <mark> highlighting above.
 */
function buildTextFragment(string $query): string
{
    $tokens = preg_split('/\s+/', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (!$tokens) {
        return '';
    }
    // Encode per RFC 3986, then also escape '-', which is reserved (prefix-/-suffix)
    // inside the fragment directive. rawurlencode already handles ',' and '&'.
    $directives = array_map(
        static fn (string $t): string => 'text=' . str_replace('-', '%2D', rawurlencode($t)),
        $tokens
    );
    return '#:~:' . implode('&', $directives);
}

$textFragment = buildTextFragment($q);

$resultLimit = 8;
$resultFetchCap = 500; // fetch up to this many per category so totals/"View all" reflect reality

// Content types available in search, in display order. Each drives a sidebar
// toggle and a result section keyed by the same array key.
$contentTypes = [
    'people'           => ['label' => 'People',           'icon' => 'bi-people-fill'],
    'courses'          => ['label' => 'Courses',          'icon' => 'bi-book-fill'],
    'partners'         => ['label' => 'Partners',         'icon' => 'bi-building'],
    'partner_contacts' => ['label' => 'Partner Contacts', 'icon' => 'bi-person-badge-fill'],
    'change_requests'  => ['label' => 'Change Requests',  'icon' => 'bi-pencil-square'],
    'course_guidance'  => ['label' => 'Course Guidance',  'icon' => 'bi-journal-text'],
    'venues'           => ['label' => 'Venues',           'icon' => 'bi-geo-alt-fill'],
    'docs'             => ['label' => 'Documentation',    'icon' => 'bi-file-earmark-text-fill'],
];
$typeKeys = array_keys($contentTypes);

// Which content types to include. The hidden `filtered` sentinel distinguishes a
// fresh load / plain link (default: all types) from a form submission where the
// user unchecked everything (show none) — unchecked checkboxes submit no value.
if (isset($_GET['filtered'])) {
    $requested = $_GET['types'] ?? [];
    if (!is_array($requested)) {
        $requested = [];
    }
    $enabledTypes = array_values(array_intersect($typeKeys, $requested));
} else {
    $enabledTypes = $typeKeys;
}
$isTypeEnabled = static fn (string $type): bool => in_array($type, $enabledTypes, true);

// Initialise every bucket so downstream counting/rendering is uniform; only
// enabled types get a query run below.
$results = array_fill_keys($typeKeys, []);

// Sanitize search for FTS5: strip operators, wrap in quotes
$ftsStripped = trim(preg_replace('/\s+/', ' ', preg_replace('/[+\-*(){}[\]^~<>:;!@#$%&|\\\\\/]/', ' ', $q)));
$ftsSafe = '"' . str_replace('"', '""', $ftsStripped) . '"';

// Prefix-friendly FTS query — each token becomes token* so partial matches
// (e.g. "okri" → "OKRIs") are caught. Used by sections where missing a hit
// is more annoying than picking up a few extra prefix matches.
$ftsPrefixQuery = $ftsSafe;
if ($ftsStripped !== '') {
    $tokens = array_filter(explode(' ', $ftsStripped), fn ($t) => $t !== '');
    if (!empty($tokens)) {
        $ftsPrefixQuery = implode(' ', array_map(fn ($t) => '"' . str_replace('"', '""', $t) . '"' . '*', $tokens));
    }
}

if (strlen($q) >= 2) {
    $like = '%' . $q . '%';

    // Every content type is queried on every search regardless of which are
    // selected — the sidebar always shows an accurate per-type count so you can
    // tell there are, say, 2 documentation hits even while viewing only courses.
    // The checkboxes govern which result sections are rendered, not which run.

    // --- People ---
    $stmt = $db->prepare("
        SELECT idir, name, email, title, role, status
        FROM people
        WHERE name LIKE :q OR preferred_name LIKE :q OR email LIKE :q OR idir LIKE :q OR title LIKE :q
        ORDER BY CASE WHEN status = 'Active' THEN 0 ELSE 1 END, name
        LIMIT :lim
    ");
    $stmt->bindValue(':q', $like, PDO::PARAM_STR);
    $stmt->bindValue(':lim', $resultFetchCap, PDO::PARAM_INT);
    $stmt->execute();
    $results['people'] = $stmt->fetchAll();

    // --- Courses (FTS5 + fallback) ---
    // courses_fts shadow keeps PascalCase columns (CourseID) by design — see #109.
    try {
        $stmt = $db->prepare("
            SELECT c.course_id, c.course_name, c.course_short, c.item_code, c.status, dm.name AS method,
                   p.name AS partner_name, bm25(courses_fts) AS rank
            FROM courses_fts fts
            JOIN courses c ON c.course_id = fts.CourseID
            LEFT JOIN partners p ON c.learninghub_partner_id = p.id
            LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
            WHERE courses_fts MATCH :search
            UNION
            SELECT c.course_id, c.course_name, c.course_short, c.item_code, c.status, dm.name AS method,
                   p.name AS partner_name, -100 AS rank
            FROM courses c
            LEFT JOIN partners p ON c.learninghub_partner_id = p.id
            LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
            WHERE (c.course_short LIKE :exact OR c.course_name LIKE :like OR c.item_code LIKE :exact)
            AND c.course_id NOT IN (
                SELECT c2.course_id FROM courses_fts fts2
                JOIN courses c2 ON c2.course_id = fts2.CourseID
                WHERE courses_fts MATCH :search
            )
            ORDER BY rank
            LIMIT :lim
        ");
        $stmt->bindValue(':search', $ftsSafe, PDO::PARAM_STR);
        $stmt->bindValue(':exact', $like, PDO::PARAM_STR);
        $stmt->bindValue(':like', $q . '%', PDO::PARAM_STR);
        $stmt->bindValue(':lim', $resultFetchCap, PDO::PARAM_INT);
        $stmt->execute();
        $results['courses'] = $stmt->fetchAll();
    } catch (PDOException $e) {
        // FTS query failed — fall back to LIKE only
        $stmt = $db->prepare("
            SELECT c.course_id, c.course_name, c.course_short, c.item_code, c.status, dm.name AS method,
                   p.name AS partner_name, 0 AS rank
            FROM courses c
            LEFT JOIN partners p ON c.learninghub_partner_id = p.id
            LEFT JOIN delivery_methods dm ON dm.id = c.delivery_method_id
            WHERE (c.course_short LIKE :exact OR c.course_name LIKE :like OR c.item_code LIKE :exact)
            ORDER BY c.course_name
            LIMIT :lim
        ");
        $stmt->bindValue(':exact', $like, PDO::PARAM_STR);
        $stmt->bindValue(':like', $q . '%', PDO::PARAM_STR);
        $stmt->bindValue(':lim', $resultFetchCap, PDO::PARAM_INT);
        $stmt->execute();
        $results['courses'] = $stmt->fetchAll();
    }

    // --- Partners ---
    $stmt = $db->prepare("
        SELECT id, name, description, status
        FROM partners
        WHERE name LIKE :q OR description LIKE :q OR employee_facing_contact LIKE :q
        ORDER BY CASE WHEN status = 'active' THEN 0 ELSE 1 END, name
        LIMIT :lim
    ");
    $stmt->bindValue(':q', $like, PDO::PARAM_STR);
    $stmt->bindValue(':lim', $resultFetchCap, PDO::PARAM_INT);
    $stmt->execute();
    $results['partners'] = $stmt->fetchAll();

    // --- Partner Contacts ---
    $stmt = $db->prepare("
        SELECT pc.name, pc.email, pc.title, pc.role, p.name AS partner_name, p.id AS partner_id
        FROM partner_contacts pc
        JOIN partners p ON pc.partner_id = p.id
        WHERE (pc.name LIKE :q OR pc.email LIKE :q OR pc.title LIKE :q) AND pc.retired_at IS NULL
        ORDER BY pc.name
        LIMIT :lim
    ");
    $stmt->bindValue(':q', $like, PDO::PARAM_STR);
    $stmt->bindValue(':lim', $resultFetchCap, PDO::PARAM_INT);
    $stmt->execute();
    $results['partner_contacts'] = $stmt->fetchAll();

    // --- Change Requests (course changes) ---
    $stmt = $db->prepare("
        SELECT cc.changeid, cc.description, cc.category, cc.scope, cc.progress,
               cc.urgent, cc.date_created, c.course_name
        FROM courses_changes cc
        LEFT JOIN courses c ON cc.courseid = c.course_id
        WHERE cc.description LIKE :q OR cc.category LIKE :q OR c.course_name LIKE :q
               OR cc.crm_ticket_reference LIKE :q
        ORDER BY cc.date_created DESC
        LIMIT :lim
    ");
    $stmt->bindValue(':q', $like, PDO::PARAM_STR);
    $stmt->bindValue(':lim', $resultFetchCap, PDO::PARAM_INT);
    $stmt->execute();
    $results['change_requests'] = $stmt->fetchAll();

    // --- Course Guidance ---
    $stmt = $db->prepare("
        SELECT ccc.id, ccc.category, ccc.summary, ccc.guidance, ccc.active, ccc.sort_order
        FROM courses_changes_categories ccc
        WHERE ccc.category LIKE :q OR ccc.summary LIKE :q OR ccc.guidance LIKE :q
        ORDER BY ccc.active DESC, ccc.sort_order ASC, ccc.category ASC
        LIMIT :lim
    ");
    $stmt->bindValue(':q', $like, PDO::PARAM_STR);
    $stmt->bindValue(':lim', $resultFetchCap, PDO::PARAM_INT);
    $stmt->execute();
    $results['course_guidance'] = $stmt->fetchAll();

    // --- Venues ---
    $stmt = $db->prepare("
        SELECT venue_id, venue_name, city, contact_name
        FROM venues
        WHERE venue_name LIKE :q OR city LIKE :q OR contact_name LIKE :q OR address LIKE :q
        ORDER BY venue_name
        LIMIT :lim
    ");
    $stmt->bindValue(':q', $like, PDO::PARAM_STR);
    $stmt->bindValue(':lim', $resultFetchCap, PDO::PARAM_INT);
    $stmt->execute();
    $results['venues'] = $stmt->fetchAll();

    // --- Documentation (FTS5) ---
    try {
        $ftsDocQuery = $ftsPrefixQuery;
        $stmt = $db->prepare("
            SELECT gd.path, gd.title, gd.directory,
                   snippet(github_docs_fts, 2, '<mark>', '</mark>', '&hellip;', 30) AS snippet,
                   bm25(github_docs_fts) AS rank
            FROM github_docs_fts fts
            JOIN github_docs gd ON gd.path = fts.path
            WHERE github_docs_fts MATCH :q
            ORDER BY rank
            LIMIT :lim
        ");
        $stmt->bindValue(':q', $ftsDocQuery, PDO::PARAM_STR);
        $stmt->bindValue(':lim', $resultFetchCap, PDO::PARAM_INT);
        $stmt->execute();
        $results['docs'] = $stmt->fetchAll();
    } catch (PDOException $e) {
        // github_docs_fts table may not exist yet
        $results['docs'] = [];
    }
}

// $totalResults counts every type (for "matches elsewhere" hints); $enabledResults
// counts only the selected types — i.e. what actually renders on screen.
$totalResults = 0;
$enabledResults = 0;
foreach ($results as $type => $group) {
    $count = count($group);
    $totalResults += $count;
    if ($isTypeEnabled($type)) {
        $enabledResults += $count;
    }
}

require_once 'includes/header.php';
?>

<style>
/* Result-type filters: give the currently selected types a slightly darker
   background so the active set stands out. Uses :has(:checked) so it tracks the
   live checkbox state — including the All/None toggle — with no JS. Browsers
   without :has() simply fall back to the checkbox mark as the only indicator. */
.type-filter {
    padding-top: 0.25rem;
    padding-bottom: 0.25rem;
    padding-right: 0.5rem;
    padding-left: 2rem;
    border-radius: 0.375rem;
    margin-bottom: 0.15rem;
}
.type-filter:has(.form-check-input:checked) {
    background-color: var(--bs-secondary-bg);
}
</style>

<div class="container-fluid">
    <div class="row gx-0">
        <!-- Sidebar Filters: collapsible at any size; default expanded on desktop, collapsed on mobile -->
        <aside class="app-sidebar col-md-3 bg-body-tertiary border-end" id="filtersSidebar">
            <div class="app-sidebar-inner p-4">
                <h2 class="h5 mb-4">Search</h2>
                <form method="get" action="<?= $base ?>/search.php">
                    <!-- Sentinel: lets an all-unchecked submit mean "show none" rather than "default all" -->
                    <input type="hidden" name="filtered" value="1">

                    <div class="mb-4">
                        <label for="q" class="form-label">Search terms</label>
                        <input type="search" class="form-control" id="q" name="q"
                               value="<?= htmlspecialchars($q) ?>"
                               placeholder="People, courses, partners, docs&hellip;"
                               aria-label="Search" autofocus>
                    </div>

                    <div class="mb-4">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <label class="form-label mb-0">Result types</label>
                            <?php
                            // Quick select-all / clear-all. JS (at the foot of the page) intercepts
                            // this link to toggle the checkboxes in place — no reload, no empty flash.
                            // The hrefs are the no-JS fallback: "All" restores every type, "None"
                            // reloads with the filtered sentinel and nothing selected.
                            if ($enabledTypes === $typeKeys) : ?>
                                <a href="<?= $base ?>/search.php?q=<?= htmlspecialchars(urlencode($q)) ?>&amp;filtered=1" class="small text-decoration-none" id="typesToggle">None</a>
                            <?php else : ?>
                                <a href="<?= $base ?>/search.php?q=<?= htmlspecialchars(urlencode($q)) ?>" class="small text-decoration-none" id="typesToggle">All</a>
                            <?php endif; ?>
                        </div>
                        <?php foreach ($contentTypes as $key => $meta) : ?>
                            <div class="form-check type-filter">
                                <input class="form-check-input" type="checkbox" name="types[]"
                                       value="<?= htmlspecialchars($key) ?>" id="type_<?= htmlspecialchars($key) ?>"
                                       <?= $isTypeEnabled($key) ? 'checked' : '' ?>>
                                <label class="form-check-label d-flex justify-content-between align-items-center" for="type_<?= htmlspecialchars($key) ?>">
                                    <span><i class="bi <?= htmlspecialchars($meta['icon']) ?>" aria-hidden="true"></i> <?= htmlspecialchars($meta['label']) ?></span>
                                    <?php if (strlen($q) >= 2) :
                                        // Count shows for every type, selected or not, so hits in a
                                        // hidden type stay visible. Zero counts render faint.
                                        $typeCount = count($results[$key]);
                                        ?>
                                        <span class="badge rounded-pill <?= $typeCount > 0 ? 'bg-secondary-subtle text-secondary-emphasis' : 'text-body-tertiary' ?>"><?= $typeCount ?></span>
                                    <?php endif; ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="d-grid gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-search" aria-hidden="true"></i> Search
                        </button>
                        <a href="<?= $base ?>/search.php" class="btn btn-secondary">Clear All</a>
                    </div>
                </form>
            </div>
        </aside>

        <div class="col p-3 p-md-4">
            <!-- Header -->
            <div class="bg-body-secondary-subtle p-3 p-md-4 mb-4 rounded">
                <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3">
                    <div class="d-flex align-items-center gap-2">
                        <button class="btn btn-outline-secondary app-sidebar-toggle" type="button" data-sidebar-target="#filtersSidebar" aria-expanded="true" aria-controls="filtersSidebar" aria-label="Toggle sidebar">
                            <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                        </button>
                        <div>
                            <h1 class="mb-2">Search Results<?= docInfoIcon('docs/guides/admin/search.md', 'About global search') ?></h1>
                            <p class="text-body-secondary mb-0">
                                <?php if ($q && strlen($q) >= 2) : ?>
                                    for <strong>&ldquo;<?= htmlspecialchars($q) ?>&rdquo;</strong>
                                <?php else : ?>
                                    Across people, courses, partners, venues, documentation and more
                                <?php endif; ?>
                            </p>
                        </div>
                    </div>
                    <?php if ($q && strlen($q) >= 2 && !empty($enabledTypes)) : ?>
                        <span class="text-body-emphasis"><strong><?= $enabledResults ?></strong> result<?= $enabledResults !== 1 ? 's' : '' ?> shown</span>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!$q) : ?>
                <div class="card bg-body-tertiary-subtle">
                    <div class="card-body text-center py-5">
                        <p class="h5 text-body-secondary mb-3"><i class="bi bi-search" aria-hidden="true"></i> Search the learning system</p>
                        <p class="text-body-secondary mb-0">Enter a term in the sidebar, then narrow the result types you want.</p>
                    </div>
                </div>
            <?php elseif (strlen($q) < 2) : ?>
                <p class="text-body-secondary">Please enter at least 2 characters to search.</p>
            <?php elseif (empty($enabledTypes)) : ?>
                <p class="text-body-secondary">Select at least one result type in the sidebar to see results.</p>
            <?php elseif ($enabledResults === 0) : ?>
                <?php if ($totalResults > 0) : ?>
                    <div class="alert alert-info" role="alert">
                        No results for <strong>&ldquo;<?= htmlspecialchars($q) ?>&rdquo;</strong> in the selected type<?= count($enabledTypes) !== 1 ? 's' : '' ?>, but <strong><?= $totalResults ?></strong> match<?= $totalResults !== 1 ? 'es' : '' ?> in other types &mdash; the counts beside each type in the sidebar show where.
                    </div>
                <?php else : ?>
                    <p class="text-body-secondary">No results found for <strong>&ldquo;<?= htmlspecialchars($q) ?>&rdquo;</strong>.</p>
                <?php endif; ?>
            <?php else : ?>
                <?php
                // Only weigh enabled types — a trimmed hidden type shouldn't trigger the note.
                $anyGroupTrimmed = false;
                foreach ($enabledTypes as $type) {
                    if (count($results[$type]) > $resultLimit) {
                        $anyGroupTrimmed = true;
                        break;
                    }
                }
                ?>
                <?php if ($anyGroupTrimmed) : ?>
                    <p class="text-body-secondary mb-4">Showing the first <?= $resultLimit ?> per category — use “View all” on a category to see the rest.</p>
                <?php endif; ?>

                <?php // --- People Results --- ?>
                <?php if ($isTypeEnabled('people') && !empty($results['people'])) : ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0"><i class="bi bi-people-fill" aria-hidden="true"></i> People <span class="text-body-secondary fw-normal">(<?= count($results['people']) ?>)</span></h2>
                        <?php if (count($results['people']) > $resultLimit) : ?>
                            <a href="<?= $base ?>/people.php?search=<?= htmlspecialchars(urlencode($q)) ?>" class="btn btn-sm btn-outline-primary">View all <?= count($results['people']) ?></a>
                        <?php endif; ?>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach (array_slice($results['people'], 0, $resultLimit) as $person) : ?>
                        <a href="<?= $base ?>/person.php?id=<?= urlencode($person['idir']) ?>&hl=<?= htmlspecialchars(urlencode($q)) ?><?= $textFragment ?>"
                           class="list-group-item list-group-item-action">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <strong><?= highlightTerms($person['name'], $q) ?></strong>
                                    <?php if ($person['title']) : ?>
                                        <span class="text-body-secondary">&mdash; <?= highlightTerms($person['title'], $q) ?></span>
                                    <?php endif; ?>
                                </div>
                                <div>
                                    <?php if ($person['status'] !== 'Active') : ?>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars($person['status']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if ($person['email']) : ?>
                                <small class="text-body-secondary"><?= highlightTerms($person['email'], $q) ?></small>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php // --- Course Results --- ?>
                <?php if ($isTypeEnabled('courses') && !empty($results['courses'])) :
                    $activeCourseCount = 0;
                    $inactiveCourseCount = 0;
                    foreach ($results['courses'] as $row) {
                        if (($row['status'] ?? '') === 'Active') {
                            $activeCourseCount++;
                        } else {
                            $inactiveCourseCount++;
                        }
                    }
                    $totalCourseCount = $activeCourseCount + $inactiveCourseCount;
                    $inactiveStatusQs = 'status%5B%5D=Draft&status%5B%5D=Inactive&status%5B%5D=Request&status%5B%5D=Requested';
                    $courseSummary = '';
                    if ($activeCourseCount && $inactiveCourseCount) {
                        $courseSummary = " &mdash; {$activeCourseCount} active, {$inactiveCourseCount} inactive";
                    }
                    ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <h2 class="h6 mb-0"><i class="bi bi-book-fill" aria-hidden="true"></i> Courses
                            <span class="text-body-secondary fw-normal">(<?= $totalCourseCount ?><?= $courseSummary ?>)</span>
                        </h2>
                        <div class="d-flex gap-1">
                            <?php if ($activeCourseCount > 0) : ?>
                                <a href="<?= $base ?>/courses.php?search=<?= htmlspecialchars(urlencode($q)) ?>&status%5B%5D=Active" class="btn btn-sm btn-outline-primary">View <?= $activeCourseCount ?> active</a>
                            <?php endif; ?>
                            <?php if ($inactiveCourseCount > 0) : ?>
                                <a href="<?= $base ?>/courses.php?search=<?= htmlspecialchars(urlencode($q)) ?>&<?= $inactiveStatusQs ?>" class="btn btn-sm btn-outline-secondary">View <?= $inactiveCourseCount ?> inactive</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach (array_slice($results['courses'], 0, $resultLimit) as $course) : ?>
                        <a href="<?= $base ?>/course.php?id=<?= urlencode($course['course_id']) ?>&hl=<?= htmlspecialchars(urlencode($q)) ?><?= $textFragment ?>"
                           class="list-group-item list-group-item-action">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <strong><?= highlightTerms($course['course_name'], $q) ?></strong>
                                    <?php if ($course['course_short']) : ?>
                                        <span class="text-body-secondary">(<?= highlightTerms($course['course_short'], $q) ?>)</span>
                                    <?php endif; ?>
                                </div>
                                <div class="d-flex gap-1">
                                    <?php if ($course['method']) : ?>
                                        <span class="badge bg-info-subtle text-info-emphasis"><?= htmlspecialchars($course['method']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($course['status'] !== 'Active') : ?>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars($course['status']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <small class="text-body-secondary">
                                <?php if ($course['item_code']) : ?>
                                    <code><?= highlightTerms($course['item_code'], $q) ?></code>
                                    <?php if ($course['partner_name']) : ?>
                                        &middot;
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php if ($course['partner_name']) : ?>
                                    <?= highlightTerms($course['partner_name'], $q) ?>
                                <?php endif; ?>
                            </small>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php // --- Partner Results --- ?>
                <?php if ($isTypeEnabled('partners') && !empty($results['partners'])) : ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0"><i class="bi bi-building" aria-hidden="true"></i> Partners <span class="text-body-secondary fw-normal">(<?= count($results['partners']) ?>)</span></h2>
                        <?php if (count($results['partners']) > $resultLimit) : ?>
                            <a href="<?= $base ?>/partners/?search=<?= htmlspecialchars(urlencode($q)) ?>" class="btn btn-sm btn-outline-primary">View all <?= count($results['partners']) ?></a>
                        <?php endif; ?>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach (array_slice($results['partners'], 0, $resultLimit) as $partner) : ?>
                        <a href="<?= $base ?>/partner_view.php?id=<?= (int)$partner['id'] ?>&hl=<?= htmlspecialchars(urlencode($q)) ?><?= $textFragment ?>"
                           class="list-group-item list-group-item-action">
                            <div class="d-flex justify-content-between align-items-center">
                                <strong><?= highlightTerms($partner['name'], $q) ?></strong>
                                <?php if ($partner['status'] !== 'active') : ?>
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars($partner['status']) ?></span>
                                <?php endif; ?>
                            </div>
                            <?php if ($partner['description']) : ?>
                                <small class="text-body-secondary"><?= highlightTerms(mb_strimwidth($partner['description'], 0, 120, '…'), $q) ?></small>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php // --- Partner Contact Results --- ?>
                <?php if ($isTypeEnabled('partner_contacts') && !empty($results['partner_contacts'])) : ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0"><i class="bi bi-person-badge-fill" aria-hidden="true"></i> Partner Contacts <span class="text-body-secondary fw-normal">(<?= count($results['partner_contacts']) ?>)</span></h2>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach (array_slice($results['partner_contacts'], 0, $resultLimit) as $contact) : ?>
                        <a href="<?= $base ?>/partner_view.php?id=<?= (int)$contact['partner_id'] ?>&hl=<?= htmlspecialchars(urlencode($q)) ?><?= $textFragment ?>"
                           class="list-group-item list-group-item-action">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <strong><?= highlightTerms($contact['name'], $q) ?></strong>
                                    <?php if ($contact['title'] && $contact['title'] !== 'Unknown') : ?>
                                        <span class="text-body-secondary">&mdash; <?= highlightTerms($contact['title'], $q) ?></span>
                                    <?php endif; ?>
                                </div>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= highlightTerms($contact['partner_name'], $q) ?></span>
                            </div>
                            <?php if ($contact['email']) : ?>
                                <small class="text-body-secondary"><?= highlightTerms($contact['email'], $q) ?></small>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php // --- Change Request Results --- ?>
                <?php if ($isTypeEnabled('change_requests') && !empty($results['change_requests'])) : ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0"><i class="bi bi-pencil-square" aria-hidden="true"></i> Change Requests <span class="text-body-secondary fw-normal">(<?= count($results['change_requests']) ?>)</span></h2>
                        <?php if (count($results['change_requests']) > $resultLimit) : ?>
                            <a href="<?= $base ?>/course-changes/?search=<?= htmlspecialchars(urlencode($q)) ?>" class="btn btn-sm btn-outline-primary">View all <?= count($results['change_requests']) ?></a>
                        <?php endif; ?>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach (array_slice($results['change_requests'], 0, $resultLimit) as $cr) : ?>
                        <a href="<?= $base ?>/course-changes/view.php?id=<?= urlencode((string)$cr['changeid']) ?>&hl=<?= htmlspecialchars(urlencode($q)) ?><?= $textFragment ?>"
                           class="list-group-item list-group-item-action">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <strong><?= highlightTerms($cr['course_name'] ?: 'Unknown Course', $q) ?></strong>
                                    <?php if ($cr['urgent']) : ?>
                                        <span class="badge bg-danger ms-1">Urgent</span>
                                    <?php endif; ?>
                                </div>
                                <div class="d-flex gap-1">
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= highlightTerms($cr['category'] ?: 'General', $q) ?></span>
                                    <span class="badge bg-info-subtle text-info-emphasis"><?= htmlspecialchars($cr['progress']) ?></span>
                                </div>
                            </div>
                            <small class="text-body-secondary"><?= highlightTerms(mb_strimwidth($cr['description'], 0, 120, '…'), $q) ?></small>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php // --- Course Guidance Results --- ?>
                <?php if ($isTypeEnabled('course_guidance') && !empty($results['course_guidance'])) : ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0"><i class="bi bi-journal-text" aria-hidden="true"></i> Course Guidance <span class="text-body-secondary fw-normal">(<?= count($results['course_guidance']) ?>)</span></h2>
                        <?php if (isAdmin() && count($results['course_guidance']) > $resultLimit) : ?>
                            <a href="<?= $base ?>/course-changes/guidance.php?search=<?= htmlspecialchars(urlencode($q)) ?>" class="btn btn-sm btn-outline-primary">View all <?= count($results['course_guidance']) ?></a>
                        <?php endif; ?>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach (array_slice($results['course_guidance'], 0, $resultLimit) as $guidance) :
                            $guidanceUrl = isAdmin()
                                ? $base . '/course-changes/guidance.php?edit=' . (int)$guidance['id']
                                : $base . '/course-changes/index.php?categories%5B%5D=' . urlencode((string)$guidance['category']);
                            $guidancePreview = $guidance['summary'] ?: $guidance['guidance'];
                            ?>
                        <a href="<?= $guidanceUrl ?>&hl=<?= htmlspecialchars(urlencode($q)) ?><?= $textFragment ?>"
                           class="list-group-item list-group-item-action">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <strong><?= highlightTerms($guidance['category'], $q) ?></strong>
                                    <?php if (empty($guidance['active'])) : ?>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1">Inactive</span>
                                    <?php endif; ?>
                                </div>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis">Guidance</span>
                            </div>
                            <?php if ($guidancePreview) : ?>
                                <small class="text-body-secondary"><?= highlightTerms(mb_strimwidth(trim(strip_tags((string)$guidancePreview)), 0, 160, '…'), $q) ?></small>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php // --- Venue Results --- ?>
                <?php if ($isTypeEnabled('venues') && !empty($results['venues'])) : ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0"><i class="bi bi-geo-alt-fill" aria-hidden="true"></i> Venues <span class="text-body-secondary fw-normal">(<?= count($results['venues']) ?>)</span></h2>
                        <?php if (count($results['venues']) > $resultLimit) : ?>
                            <a href="<?= $base ?>/venues.php" class="btn btn-sm btn-outline-primary">View all <?= count($results['venues']) ?></a>
                        <?php endif; ?>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach (array_slice($results['venues'], 0, $resultLimit) as $venue) : ?>
                        <a href="<?= $base ?>/venues.php?highlight=<?= urlencode($venue['venue_id']) ?>&hl=<?= htmlspecialchars(urlencode($q)) ?><?= $textFragment ?>"
                           class="list-group-item list-group-item-action">
                            <div class="d-flex justify-content-between align-items-center">
                                <strong><?= highlightTerms($venue['venue_name'], $q) ?></strong>
                                <?php if ($venue['city']) : ?>
                                    <span class="text-body-secondary"><?= highlightTerms($venue['city'], $q) ?></span>
                                <?php endif; ?>
                            </div>
                            <?php if ($venue['contact_name']) : ?>
                                <small class="text-body-secondary">Contact: <?= highlightTerms($venue['contact_name'], $q) ?></small>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php // --- Documentation Results --- ?>
                <?php if ($isTypeEnabled('docs') && !empty($results['docs'])) : ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0"><i class="bi bi-file-earmark-text-fill" aria-hidden="true"></i> Documentation <span class="text-body-secondary fw-normal">(<?= count($results['docs']) ?>)</span></h2>
                        <?php if (count($results['docs']) > $resultLimit) : ?>
                            <a href="<?= $base ?>/documentation/?q=<?= htmlspecialchars(urlencode($q)) ?>" class="btn btn-sm btn-outline-primary">View all <?= count($results['docs']) ?></a>
                        <?php endif; ?>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach (array_slice($results['docs'], 0, $resultLimit) as $doc) :
                            $docDirLabel = $doc['directory'] === 'docs' ? '' : str_replace('docs/', '', $doc['directory']);
                            ?>
                        <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($doc['path']) ?>&hl=<?= htmlspecialchars(urlencode($q)) ?><?= $textFragment ?>"
                           class="list-group-item list-group-item-action">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <strong><?= highlightTerms($doc['title'], $q) ?></strong>
                                    <?php if ($docDirLabel) : ?>
                                        <span class="badge bg-body-secondary text-body-emphasis ms-1"><?= htmlspecialchars($docDirLabel) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if ($doc['snippet']) : ?>
                                <small class="text-body-secondary"><?= $doc['snippet'] ?></small>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

            <?php endif; ?>
        </div>
    </div>
</div>
<script>
    // Sidebar toggle: width-collapse on desktop, height-collapse on mobile (handled via CSS).
    // Default state: expanded on desktop, collapsed on mobile.
    (function () {
        if (window.matchMedia('(max-width: 767.98px)').matches) {
            document.querySelectorAll('.app-sidebar').forEach(function (el) {
                el.classList.add('app-sidebar-collapsed');
            });
        }
        document.querySelectorAll('.app-sidebar-toggle').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var target = document.querySelector(btn.getAttribute('data-sidebar-target'));
                if (!target) return;
                var collapsed = target.classList.toggle('app-sidebar-collapsed');
                btn.setAttribute('aria-expanded', String(!collapsed));
            });
        });
    })();

    // Progressive enhancement for the "All"/"None" result-type shortcut. Without
    // JS it is a plain link that reloads the page; with JS we just (de)select the
    // checkboxes in place so results don't flash empty on the way to picking one.
    // The label stays in sync with the boxes: "None" when everything is on (click
    // to clear), "All" otherwise (click to select everything).
    (function () {
        var link = document.getElementById('typesToggle');
        if (!link) return;
        var boxes = Array.prototype.slice.call(document.querySelectorAll('input[name="types[]"]'));
        if (!boxes.length) return;

        function refresh() {
            var allOn = boxes.every(function (b) { return b.checked; });
            link.textContent = allOn ? 'None' : 'All';
        }

        link.addEventListener('click', function (e) {
            e.preventDefault();
            var allOn = boxes.every(function (b) { return b.checked; });
            boxes.forEach(function (b) { b.checked = !allOn; });
            refresh();
        });

        boxes.forEach(function (b) { b.addEventListener('change', refresh); });
        refresh();
    })();
</script>
<?php require_once 'includes/footer.php'; ?>
