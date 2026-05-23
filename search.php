<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth();

$q = trim($_GET['q'] ?? '');
$page_title = $q ? "Search: $q" : 'Search';
$base = APP_BASE_PATH;

$results = [];
$resultLimit = 8;
$resultFetchCap = 500; // fetch up to this many per category so totals/"View all" reflect reality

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

    // --- People ---
    $stmt = $db->prepare("
        SELECT idir, name, email, title, role, status
        FROM _people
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
        WHERE pc.name LIKE :q OR pc.email LIKE :q OR pc.title LIKE :q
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

$totalResults = 0;
foreach ($results as $group) {
    $totalResults += count($group);
}

require_once 'includes/header.php';
?>

<div class="container-fluid mt-4">
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <h1 class="h3 mb-3"><?= $q ? 'Search Results' : 'Search' ?></h1>
            <form method="get" action="<?= $base ?>/search.php" class="mb-4">
                <div class="input-group input-group-lg">
                    <input type="search" name="q" class="form-control" placeholder="Search people, courses, partners, venues&hellip;"
                           value="<?= htmlspecialchars($q) ?>" aria-label="Search" autofocus>
                    <button class="btn btn-primary" type="submit">
                        <i class="bi bi-search" aria-hidden="true"></i> Search
                    </button>
                </div>
            </form>

            <?php if ($q && strlen($q) < 2) : ?>
                <p class="text-body-secondary">Please enter at least 2 characters to search.</p>
            <?php elseif ($q && $totalResults === 0) : ?>
                <p class="text-body-secondary">No results found for <strong>&ldquo;<?= htmlspecialchars($q) ?>&rdquo;</strong>.</p>
            <?php elseif ($q) : ?>
                <?php
                $anyGroupTrimmed = false;
                foreach ($results as $g) {
                    if (count($g) > $resultLimit) {
                        $anyGroupTrimmed = true;
                        break;
                    }
                }
                ?>
                <p class="text-body-secondary mb-4"><?= $totalResults ?> result<?= $totalResults !== 1 ? 's' : '' ?> for <strong>&ldquo;<?= htmlspecialchars($q) ?>&rdquo;</strong><?= $anyGroupTrimmed ? ' (showing first ' . $resultLimit . ' per category)' : '' ?></p>

                <?php // --- People Results --- ?>
                <?php if (!empty($results['people'])) : ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0"><i class="bi bi-people-fill" aria-hidden="true"></i> People <span class="text-body-secondary fw-normal">(<?= count($results['people']) ?>)</span></h2>
                        <?php if (count($results['people']) > $resultLimit) : ?>
                            <a href="<?= $base ?>/people.php?search=<?= htmlspecialchars(urlencode($q)) ?>" class="btn btn-sm btn-outline-primary">View all <?= count($results['people']) ?></a>
                        <?php endif; ?>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach (array_slice($results['people'], 0, $resultLimit) as $person) : ?>
                        <a href="<?= $base ?>/person.php?id=<?= urlencode($person['idir']) ?>"
                           class="list-group-item list-group-item-action">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <strong><?= htmlspecialchars($person['name']) ?></strong>
                                    <?php if ($person['title']) : ?>
                                        <span class="text-body-secondary">&mdash; <?= htmlspecialchars($person['title']) ?></span>
                                    <?php endif; ?>
                                </div>
                                <div>
                                    <?php if ($person['status'] !== 'Active') : ?>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars($person['status']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if ($person['email']) : ?>
                                <small class="text-body-secondary"><?= htmlspecialchars($person['email']) ?></small>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php // --- Course Results --- ?>
                <?php if (!empty($results['courses'])) :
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
                        <a href="<?= $base ?>/course.php?id=<?= urlencode($course['course_id']) ?>"
                           class="list-group-item list-group-item-action">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <strong><?= htmlspecialchars($course['course_name']) ?></strong>
                                    <?php if ($course['course_short']) : ?>
                                        <span class="text-body-secondary">(<?= htmlspecialchars($course['course_short']) ?>)</span>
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
                                    <code><?= htmlspecialchars($course['item_code']) ?></code>
                                    <?php if ($course['partner_name']) : ?>
                                        &middot;
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php if ($course['partner_name']) : ?>
                                    <?= htmlspecialchars($course['partner_name']) ?>
                                <?php endif; ?>
                            </small>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php // --- Partner Results --- ?>
                <?php if (!empty($results['partners'])) : ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0"><i class="bi bi-building" aria-hidden="true"></i> Partners <span class="text-body-secondary fw-normal">(<?= count($results['partners']) ?>)</span></h2>
                        <?php if (count($results['partners']) > $resultLimit) : ?>
                            <a href="<?= $base ?>/partners/?search=<?= htmlspecialchars(urlencode($q)) ?>" class="btn btn-sm btn-outline-primary">View all <?= count($results['partners']) ?></a>
                        <?php endif; ?>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach (array_slice($results['partners'], 0, $resultLimit) as $partner) : ?>
                        <a href="<?= $base ?>/partner_view.php?id=<?= (int)$partner['id'] ?>"
                           class="list-group-item list-group-item-action">
                            <div class="d-flex justify-content-between align-items-center">
                                <strong><?= htmlspecialchars($partner['name']) ?></strong>
                                <?php if ($partner['status'] !== 'active') : ?>
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars($partner['status']) ?></span>
                                <?php endif; ?>
                            </div>
                            <?php if ($partner['description']) : ?>
                                <small class="text-body-secondary"><?= htmlspecialchars(mb_strimwidth($partner['description'], 0, 120, '…')) ?></small>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php // --- Partner Contact Results --- ?>
                <?php if (!empty($results['partner_contacts'])) : ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0"><i class="bi bi-person-badge-fill" aria-hidden="true"></i> Partner Contacts <span class="text-body-secondary fw-normal">(<?= count($results['partner_contacts']) ?>)</span></h2>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach (array_slice($results['partner_contacts'], 0, $resultLimit) as $contact) : ?>
                        <a href="<?= $base ?>/partner_view.php?id=<?= (int)$contact['partner_id'] ?>"
                           class="list-group-item list-group-item-action">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <strong><?= htmlspecialchars($contact['name']) ?></strong>
                                    <?php if ($contact['title'] && $contact['title'] !== 'Unknown') : ?>
                                        <span class="text-body-secondary">&mdash; <?= htmlspecialchars($contact['title']) ?></span>
                                    <?php endif; ?>
                                </div>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars($contact['partner_name']) ?></span>
                            </div>
                            <?php if ($contact['email']) : ?>
                                <small class="text-body-secondary"><?= htmlspecialchars($contact['email']) ?></small>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php // --- Change Request Results --- ?>
                <?php if (!empty($results['change_requests'])) : ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0"><i class="bi bi-pencil-square" aria-hidden="true"></i> Change Requests <span class="text-body-secondary fw-normal">(<?= count($results['change_requests']) ?>)</span></h2>
                        <?php if (count($results['change_requests']) > $resultLimit) : ?>
                            <a href="<?= $base ?>/course-changes/?search=<?= htmlspecialchars(urlencode($q)) ?>" class="btn btn-sm btn-outline-primary">View all <?= count($results['change_requests']) ?></a>
                        <?php endif; ?>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach (array_slice($results['change_requests'], 0, $resultLimit) as $cr) : ?>
                        <a href="<?= $base ?>/course-changes/view.php?id=<?= urlencode((string)$cr['changeid']) ?>"
                           class="list-group-item list-group-item-action">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <strong><?= htmlspecialchars($cr['course_name'] ?: 'Unknown Course') ?></strong>
                                    <?php if ($cr['urgent']) : ?>
                                        <span class="badge bg-danger ms-1">Urgent</span>
                                    <?php endif; ?>
                                </div>
                                <div class="d-flex gap-1">
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= htmlspecialchars($cr['category'] ?: 'General') ?></span>
                                    <span class="badge bg-info-subtle text-info-emphasis"><?= htmlspecialchars($cr['progress']) ?></span>
                                </div>
                            </div>
                            <small class="text-body-secondary"><?= htmlspecialchars(mb_strimwidth($cr['description'], 0, 120, '…')) ?></small>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php // --- Course Guidance Results --- ?>
                <?php if (!empty($results['course_guidance'])) : ?>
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
                        <a href="<?= $guidanceUrl ?>"
                           class="list-group-item list-group-item-action">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <strong><?= htmlspecialchars($guidance['category']) ?></strong>
                                    <?php if (empty($guidance['active'])) : ?>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1">Inactive</span>
                                    <?php endif; ?>
                                </div>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis">Guidance</span>
                            </div>
                            <?php if ($guidancePreview) : ?>
                                <small class="text-body-secondary"><?= htmlspecialchars(mb_strimwidth(trim(strip_tags((string)$guidancePreview)), 0, 160, '…')) ?></small>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php // --- Venue Results --- ?>
                <?php if (!empty($results['venues'])) : ?>
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0"><i class="bi bi-geo-alt-fill" aria-hidden="true"></i> Venues <span class="text-body-secondary fw-normal">(<?= count($results['venues']) ?>)</span></h2>
                        <?php if (count($results['venues']) > $resultLimit) : ?>
                            <a href="<?= $base ?>/venues.php" class="btn btn-sm btn-outline-primary">View all <?= count($results['venues']) ?></a>
                        <?php endif; ?>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach (array_slice($results['venues'], 0, $resultLimit) as $venue) : ?>
                        <a href="<?= $base ?>/venues.php?highlight=<?= urlencode($venue['venue_id']) ?>"
                           class="list-group-item list-group-item-action">
                            <div class="d-flex justify-content-between align-items-center">
                                <strong><?= htmlspecialchars($venue['venue_name']) ?></strong>
                                <?php if ($venue['city']) : ?>
                                    <span class="text-body-secondary"><?= htmlspecialchars($venue['city']) ?></span>
                                <?php endif; ?>
                            </div>
                            <?php if ($venue['contact_name']) : ?>
                                <small class="text-body-secondary">Contact: <?= htmlspecialchars($venue['contact_name']) ?></small>
                            <?php endif; ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php // --- Documentation Results --- ?>
                <?php if (!empty($results['docs'])) : ?>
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
                        <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($doc['path']) ?>"
                           class="list-group-item list-group-item-action">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <strong><?= htmlspecialchars($doc['title']) ?></strong>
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

<?php require_once 'includes/footer.php'; ?>
