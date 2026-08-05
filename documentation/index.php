<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth();

$base = APP_BASE_PATH;
$owner = 'PSA-Corporate-Learning-Branch';
$repo = 'lsapp5000';

// Current directory (default: docs root)
$dir = trim($_GET['dir'] ?? '');
$q = trim($_GET['q'] ?? '');
$isRoot = ($dir === '' || $dir === 'docs');
$currentDir = $dir ?: 'docs';

// Archived material is invisible in-app — don't let the folder browser descend
// into docs/archive/. (Individual archived pages remain reachable by direct link
// so they can be restored.)
if ($currentDir === 'docs/archive' || str_starts_with($currentDir, 'docs/archive/')) {
    redirectWithFlash(APP_BASE_PATH . '/documentation/', 'Archived pages are only available on GitHub.', 'info');
}

// Check if github_docs table exists and has data
$docCount = 0;
try {
    $docCount = (int)$db->query("SELECT COUNT(*) FROM github_docs")->fetchColumn();
} catch (PDOException $e) {
    // Table doesn't exist yet
}

// Last synced timestamp
$lastSynced = null;
if ($docCount > 0) {
    $lastSynced = $db->query("SELECT MAX(synced_at) FROM github_docs")->fetchColumn();
}

// Team-aware sections featured on the root landing (#344). Surfacing only:
// getDocumentationSectionsForViewer returns global sections plus those scoped to
// the viewer's team (people.role) and its ancestors. Nothing is hidden elsewhere.
$viewerSections = [];
$viewerTeamName = null;
if ($isRoot && $q === '' && $docCount > 0) {
    require_once __DIR__ . '/../includes/documentation_section_service.php';
    $viewerTeamId = (getCurrentUser()['role'] ?? '') !== '' ? (string)getCurrentUser()['role'] : null;
    $viewerSections = getDocumentationSectionsForViewer($db, $viewerTeamId);
    if ($viewerTeamId !== null) {
        $teamNameStmt = $db->prepare('SELECT name FROM teams WHERE id = ?');
        $teamNameStmt->execute([$viewerTeamId]);
        $foundTeamName = $teamNameStmt->fetchColumn();
        if ($foundTeamName !== false) {
            $viewerTeamName = (string)$foundTeamName;
        }
    }
}
// Name the "For your team" heading after the viewer's actual team when known.
$teamHeading = $viewerTeamName !== null ? 'For ' . $viewerTeamName : 'For your team';

// The functions the viewer is assigned to, each with its active docs (#363) —
// surfaced in a second column beside the team sections on the landing.
$viewerFunctions = [];
if ($isRoot && $q === '' && $docCount > 0) {
    require_once __DIR__ . '/../includes/function_docs_service.php';
    $viewerPersonId = (int)(getCurrentUser()['id'] ?? 0);
    if ($viewerPersonId > 0) {
        $viewerFunctions = listPersonFunctionsWithDocs($db, $viewerPersonId);
    }
}

// "Browse by type" for the root landing (#367 Phase 2 / #372): every active page
// grouped by its type (its top-level docs/ folder), labelled from the type
// registry and shown as a collapsed, sortable table per type. Each row carries its
// section/team and function labels (#372). Archived pages and the root README are
// excluded.
$typeSections = [];
if ($isRoot && $q === '' && $docCount > 0) {
    require_once __DIR__ . '/../includes/documentation_service.php';
    require_once __DIR__ . '/../includes/documentation_dashboard_service.php';
    $typeSections = documentationGroupByType(documentationDocsWithLinkages($db));
}


// Docs grouped by the function they support (#352) — a "By function" browse group.
// Only functions with an active doc appear (archived excluded). Plus the "Unfiled"
// bucket (#367 Phase 2): active docs with no function, section, or team label.
$functionGroups = [];
$unfiledPages = [];
if ($isRoot && $q === '' && $docCount > 0) {
    require_once __DIR__ . '/../includes/documentation_dashboard_service.php';
    $functionGroups = documentationDashboardDocsByFunction($db);
    $unfiledPages = documentationUnfiledPages($db);
}

// --- Search mode ---
// Archived pages (docs/archive/…) are invisible in-app, so search never returns
// them — once archived, a page is only reachable on GitHub.
$searchResults = [];
if ($q !== '' && strlen($q) >= 2 && $docCount > 0) {
    $ftsSafe = preg_replace('/[+\-*(){}[\]^~<>:;!@#$%&|\\\\\/]/', ' ', $q);
    $ftsQuery = '"' . str_replace('"', '""', trim(preg_replace('/\s+/', ' ', $ftsSafe))) . '"';
    $selectCols = "gd.path, gd.name, gd.directory, gd.title, gd.size,
                   snippet(github_docs_fts, 2, '<mark>', '</mark>', '&hellip;', 40) AS snippet,
                   bm25(github_docs_fts) AS rank";
    try {
        $stmt = $db->prepare("
            SELECT $selectCols
            FROM github_docs_fts fts
            JOIN github_docs gd ON gd.path = fts.path
            WHERE github_docs_fts MATCH :q AND gd.path NOT LIKE 'docs/archive/%'
            ORDER BY rank
            LIMIT 30
        ");
        $stmt->execute([':q' => $ftsQuery]);
        $searchResults = $stmt->fetchAll();
    } catch (PDOException $e) {
        // FTS table may not exist
    }
}

// --- Directory browsing mode ---
$subdirs = [];
$files = [];
if ($q === '' && $docCount > 0) {
    // Get subdirectories of the current directory
    // A subdirectory is any distinct directory value that starts with currentDir/
    $prefix = $currentDir . '/';
    $stmt = $db->prepare("
        SELECT directory, COUNT(*) AS file_count
        FROM github_docs
        WHERE directory LIKE :prefix
          AND directory != :currentDir
          AND directory NOT LIKE 'docs/archive%'
        GROUP BY directory
        ORDER BY directory
    ");
    $stmt->execute([':prefix' => $prefix . '%', ':currentDir' => $currentDir]);
    $allSubdirs = $stmt->fetchAll();

    // Only show immediate children (one level deep)
    $seen = [];
    foreach ($allSubdirs as $row) {
        $relative = substr($row['directory'], strlen($prefix));
        $firstSegment = explode('/', $relative)[0];
        $fullPath = $prefix . $firstSegment;
        if (!isset($seen[$fullPath])) {
            $seen[$fullPath] = 0;
        }
        $seen[$fullPath] += $row['file_count'];
    }
    foreach ($seen as $dirPath => $count) {
        $subdirs[] = ['directory' => $dirPath, 'label' => basename($dirPath), 'file_count' => $count];
    }

    // Alphabetical by folder name (the archive folder is excluded above).
    usort($subdirs, static fn ($a, $b) => strcmp($a['label'], $b['label']));

    // Get files in the current directory
    $stmt = $db->prepare("
        SELECT path, name, title, size, synced_at
        FROM github_docs
        WHERE directory = :dir
        ORDER BY
            CASE WHEN name = 'README.md' THEN 0 ELSE 1 END,
            title
    ");
    $stmt->execute([':dir' => $currentDir]);
    $files = $stmt->fetchAll();
}

// Build breadcrumb segments
$breadcrumbs = [];
if (!$isRoot && $q === '') {
    $segments = explode('/', $currentDir);
    $cumulative = '';
    foreach ($segments as $i => $segment) {
        $cumulative .= ($cumulative !== '' ? '/' : '') . $segment;
        $breadcrumbs[] = [
            'label' => $segment === 'docs' ? 'docs' : $segment,
            'dir' => $cumulative,
            'active' => ($i === count($segments) - 1),
        ];
    }
}

require_once __DIR__ . '/../includes/documentation_service.php';

// Highlight "Documentation home" only on the actual landing — a search is its own
// state, so no menu item stays selected while showing results (#370).
$sidebarActive = $q === '' ? 'home' : '';
$page_title = 'Documentation';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row gx-0">
        <?php include __DIR__ . '/_sidebar.php'; ?>
        <div class="col p-3 p-md-4">
            <div class="d-flex align-items-center gap-2 mb-2">
                <button class="btn btn-outline-secondary app-sidebar-toggle" type="button"
                        data-sidebar-target="#docsSidebar" aria-expanded="true" aria-controls="docsSidebar"
                        aria-label="Toggle sidebar">
                    <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                </button>
                <h1 class="mb-0">Documentation<?= docInfoIcon('docs/guides/documentation-hub.md', 'About the Documentation Hub') ?></h1>
            </div>
            <p class="text-body-secondary mb-4">
                <?php if ($docCount > 0) : ?>
                    From the <a href="https://github.com/<?= $owner ?>/<?= $repo ?>/tree/main/docs" target="_blank" rel="noopener"><code>docs/</code></a> directory on GitHub.
                    <?= $docCount ?> document<?= $docCount !== 1 ? 's' : '' ?> indexed.
                    <?php if ($lastSynced) : ?>
                        <span class="small">&middot; Last synced <?= htmlspecialchars(date('M j, Y g:ia', strtotime($lastSynced))) ?></span>
                    <?php endif; ?>
                <?php else : ?>
                    Guides and reference material for the Corporate Learning Branch tools and systems.
                <?php endif; ?>
                <?php if ($q !== '' && strlen($q) < 2) : ?>
                    <span class="text-warning">· Search requires at least 2 characters.</span>
                <?php endif; ?>
            </p>

    <?php if ($docCount > 0) : ?>
        <style>
            /* Search results read as distinct cards, tight but separated (#372). */
            .doc-search-result { transition: border-color .12s ease, box-shadow .12s ease; }
            .doc-search-result:hover,
            .doc-search-result:focus-visible {
                border-color: var(--bs-primary);
                box-shadow: 0 0 0 .15rem rgba(var(--bs-primary-rgb), .15);
            }
            /* Sortable "Browse by type" tables — only interactive once table-sort.js wires them. */
            table[data-sortable].doc-sortable th[data-sort-key] {
                cursor: pointer;
                user-select: none;
                white-space: nowrap;
            }
            table[data-sortable].doc-sortable th[data-sort-key]:hover { color: var(--bs-primary); }
            .doc-sort-caret { font-size: .7em; opacity: .8; }
        </style>
        <?php if ($q !== '') : ?>
        <!-- Search Results -->
            <?php
            $activeCount = count($searchResults);

            // Render one result as its own card so results read as distinct hits
            // instead of a single run-together block (#372).
            $renderDocResult = function (array $result) use ($base, $q) {
                $dirLabel = $result['directory'] === 'docs' ? '' : str_replace('docs/', '', $result['directory']);
                ob_start(); ?>
            <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($result['path']) ?>&hl=<?= htmlspecialchars(urlencode($q)) ?>"
               class="card doc-search-result text-decoration-none">
                <div class="card-header py-2 px-3">
                    <h3 class="h6 mb-0 text-body-emphasis">
                        <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><?= htmlspecialchars($result['title']) ?>
                        <?php if ($dirLabel) : ?>
                            <span class="fw-normal text-body-secondary small ms-1"><?= htmlspecialchars($dirLabel) ?></span>
                        <?php endif; ?>
                    </h3>
                </div>
                <div class="card-body py-2 px-3">
                    <p class="card-text text-body-secondary small mb-0"><?= $result['snippet'] ?></p>
                </div>
            </a>
                <?php return ob_get_clean();
            };
    ?>
        <h2 class="h5 mb-3">
            <?php if ($activeCount > 0) : ?>
                <?= $activeCount ?> result<?= $activeCount !== 1 ? 's' : '' ?> for &ldquo;<?= htmlspecialchars($q) ?>&rdquo;
            <?php else : ?>
                No results for &ldquo;<?= htmlspecialchars($q) ?>&rdquo;
            <?php endif; ?>
        </h2>

            <?php if ($activeCount > 0) : ?>
        <div class="d-flex flex-column gap-2 mb-4">
                <?php foreach ($searchResults as $result) : ?>
                    <?= $renderDocResult($result) ?>
                <?php endforeach; ?>
        </div>
            <?php endif; ?>

        <?php else : ?>
        <!-- Directory Browser -->
            <?php if (!$isRoot) : ?>
        <!-- Breadcrumb -->
        <nav aria-label="Documentation breadcrumb" class="mb-3">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="<?= $base ?>/documentation/">Documentation</a></li>
                <?php foreach ($breadcrumbs as $bc) : ?>
                    <?php if ($bc['active']) : ?>
                        <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($bc['label']) ?></li>
                    <?php else : ?>
                        <li class="breadcrumb-item">
                            <a href="<?= $base ?>/documentation/?dir=<?= urlencode($bc['dir']) ?>"><?= htmlspecialchars($bc['label']) ?></a>
                        </li>
                    <?php endif; ?>
                <?php endforeach; ?>
            </ol>
        </nav>
            <?php endif; ?>

            <?php if (!$isRoot) : ?>
        <!-- Back link -->
                <?php
                $parentDir = dirname($currentDir);
                $backUrl = ($parentDir === 'docs' || $parentDir === '.')
                ? $base . '/documentation/'
                : $base . '/documentation/?dir=' . urlencode($parentDir);
                ?>
        <a href="<?= $backUrl ?>" class="btn btn-sm btn-outline-secondary mb-3">
            <i class="bi bi-arrow-left me-1" aria-hidden="true"></i> Back
        </a>
            <?php endif; ?>

            <?php if ($isRoot && (!empty($viewerSections) || !empty($viewerFunctions) || !empty($functionGroups) || !empty($unfiledPages) || !empty($typeSections))) : ?>
        <!-- Curated sections (expanded) + label-driven browse + Browse-by-type (collapsed) — #344/#349/#367 -->
                <?php
                // One <details> per section. Curated sections open; folders collapsed
                // so all pages stay reachable without a wall of links.
                $renderDocDetails = static function (string $name, array $pages, string $description, bool $open) use ($base): string {
                    ob_start(); ?>
            <details class="border rounded mb-2 bg-body-tertiary"<?= $open ? ' open' : '' ?>>
                <summary class="p-2 fw-semibold" style="cursor: pointer;">
                    <?= htmlspecialchars($name) ?>
                    <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle ms-1"><?= count($pages) ?> page<?= count($pages) === 1 ? '' : 's' ?></span>
                    <?php if ($description !== '') : ?>
                    <span class="text-body-secondary small fw-normal ms-1"><?= htmlspecialchars($description) ?></span>
                    <?php endif; ?>
                </summary>
                <ul class="list-group list-group-flush border-top">
                    <?php foreach ($pages as $page) : ?>
                    <li class="list-group-item bg-transparent">
                        <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($page['path']) ?>">
                            <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><?= htmlspecialchars($page['title']) ?>
                        </a>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </details>
                    <?php return (string)ob_get_clean();
                };
                // "Browse by type" bodies are sortable tables (#372): Name, the
                // combined Section/Team label, and Function. Collapsed by default,
                // like the other browse groups. Sortable client-side via
                // table-sort.js; degrades to a title-ordered static table with JS off.
                $renderTypeTable = static function (string $name, array $pages) use ($base): string {
                    ob_start(); ?>
            <details class="border rounded mb-2 bg-body-tertiary">
                <summary class="p-2 fw-semibold" style="cursor: pointer;">
                    <?= htmlspecialchars($name) ?>
                    <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle ms-1"><?= count($pages) ?> page<?= count($pages) === 1 ? '' : 's' ?></span>
                </summary>
                <div class="table-responsive border-top">
                    <table class="table table-sm align-middle mb-0" data-sortable>
                        <thead>
                            <tr>
                                <th scope="col" data-sort-key="name">Name</th>
                                <th scope="col" data-sort-key="context">Section / Team</th>
                                <th scope="col" data-sort-key="function">Function</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($pages as $page) :
                                $sections = (array)($page['sections'] ?? []);
                                $teams = (array)($page['teams'] ?? []);
                                $functions = (array)($page['functions'] ?? []);
                                $contextSort = strtolower(trim(implode(' ', $sections) . ' ' . implode(' ', $teams)));
                                $functionSort = strtolower(implode(' ', $functions));
                                ?>
                            <tr>
                                <td data-sort-value="<?= htmlspecialchars((string)$page['title']) ?>">
                                    <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode((string)$page['path']) ?>">
                                        <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><?= htmlspecialchars((string)$page['title']) ?>
                                    </a>
                                </td>
                                <td data-sort-value="<?= htmlspecialchars($contextSort) ?>">
                                    <?php if ($sections !== []) : ?>
                                    <div><?= htmlspecialchars(implode(', ', $sections)) ?></div>
                                    <?php endif; ?>
                                    <?php if ($teams !== []) : ?>
                                    <div class="text-body-secondary small"><?= htmlspecialchars(implode(', ', $teams)) ?></div>
                                    <?php endif; ?>
                                    <?php if ($sections === [] && $teams === []) : ?>
                                    <span class="text-body-secondary">—</span>
                                    <?php endif; ?>
                                </td>
                                <td data-sort-value="<?= htmlspecialchars($functionSort) ?>">
                                    <?php if ($functions !== []) : ?>
                                        <?= htmlspecialchars(implode(', ', $functions)) ?>
                                    <?php else : ?>
                                    <span class="text-body-secondary">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
                    <?php return (string)ob_get_clean();
                };
                // A curated section rendered as a two-column sortable table (Name,
                // Type), initially ordered by type (registry order, then title) so
                // same-type pages group together. Sortable client-side via
                // table-sort.js; degrades to the type-ordered static table (#372).
                $renderSectionTable = static function (string $name, array $pages, string $description, bool $open) use ($base): string {
                    $labels = documentationDocTypes();
                    $typeOrder = array_flip(array_keys($labels));
                    usort($pages, static function (array $a, array $b) use ($typeOrder): int {
                        $ta = documentationTypeFromPath((string)$a['path']);
                        $tb = documentationTypeFromPath((string)$b['path']);
                        $oa = $typeOrder[$ta] ?? PHP_INT_MAX;
                        $ob = $typeOrder[$tb] ?? PHP_INT_MAX;
                        return $oa !== $ob ? $oa <=> $ob : strcasecmp((string)$a['title'], (string)$b['title']);
                    });
                    ob_start(); ?>
            <details class="border rounded mb-2 bg-body-tertiary"<?= $open ? ' open' : '' ?>>
                <summary class="p-2 fw-semibold" style="cursor: pointer;">
                    <?= htmlspecialchars($name) ?>
                    <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle ms-1"><?= count($pages) ?> page<?= count($pages) === 1 ? '' : 's' ?></span>
                    <?php if ($description !== '') : ?>
                    <span class="text-body-secondary small fw-normal ms-1"><?= htmlspecialchars($description) ?></span>
                    <?php endif; ?>
                </summary>
                <div class="table-responsive border-top">
                    <table class="table table-sm align-middle mb-0" data-sortable>
                        <thead>
                            <tr>
                                <th scope="col" data-sort-key="name">Name</th>
                                <th scope="col" data-sort-key="type">Type</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($pages as $page) :
                                $type = documentationTypeFromPath((string)$page['path']);
                                $typeLabel = $labels[$type] ?? ucwords(str_replace(['-', '_'], ' ', $type));
                                ?>
                            <tr>
                                <td data-sort-value="<?= htmlspecialchars((string)$page['title']) ?>">
                                    <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode((string)$page['path']) ?>">
                                        <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><?= htmlspecialchars((string)$page['title']) ?>
                                    </a>
                                </td>
                                <td data-sort-value="<?= htmlspecialchars($typeLabel) ?>"><span class="text-body-secondary"><?= htmlspecialchars($typeLabel) ?></span></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
                    <?php return (string)ob_get_clean();
                };
                $teamSections = array_values(array_filter($viewerSections, static fn ($s) => $s['team_scoped']));
                $globalSections = array_values(array_filter($viewerSections, static fn ($s) => !$s['team_scoped']));
    ?>
                <?php if ($teamSections !== [] || $viewerFunctions !== []) : ?>
        <h2 class="h5 mb-2"><?= htmlspecialchars($teamHeading) ?></h2>
        <div class="row g-4 mb-4">
            <div class="col-lg-6">
                    <?php if ($teamSections !== []) : ?>
                        <?php foreach ($teamSections as $s) : ?>
                            <?php // Open by default, but collapse a long section (>3 pages) so it isn't a wall (#370). ?>
                            <?= $renderSectionTable($s['name'], $s['pages'], (string)$s['description'], count($s['pages']) <= 3) ?>
                        <?php endforeach; ?>
                    <?php else : ?>
                <p class="text-body-secondary small mb-0">No sections are featured for your team yet.</p>
                    <?php endif; ?>
            </div>
            <div class="col-lg-6">
                <details class="card" open><?php // collapsible, open by default — mirrors the sidebar bookmarks card ?>
                    <summary class="card-header fw-semibold" style="cursor: pointer;">
                        <i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>Your functions
                        <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle ms-1"><?= count($viewerFunctions) ?></span>
                    </summary>
                    <?php if ($viewerFunctions === []) : ?>
                        <div class="card-body text-body-secondary small">None of your functions have docs yet.</div>
                    <?php else : ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($viewerFunctions as $vf) : ?>
                                <div class="list-group-item">
                                    <div class="d-flex justify-content-between gap-2">
                                        <a href="<?= $base ?>/function-map.php?id=<?= (int)$vf['id'] ?>" class="fw-semibold"><?= htmlspecialchars($vf['name']) ?></a>
                                        <span class="text-body-secondary small text-nowrap"><?= htmlspecialchars($vf['category']) ?></span>
                                    </div>
                                    <ul class="list-unstyled small mt-1 mb-0 ms-3">
                                        <?php foreach ($vf['docs'] as $vfDoc) : ?>
                                            <li>
                                                <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($vfDoc['path']) ?>"><?= htmlspecialchars($vfDoc['title']) ?></a>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </details>
            </div>
        </div>
                <?php endif; ?>
                <?php if ($globalSections !== []) : ?>
        <h2 class="h5 mb-2">Everyone</h2>
        <div class="mb-4">
                    <?php foreach ($globalSections as $s) : ?>
                        <?= $renderDocDetails($s['name'], $s['pages'], (string)$s['description'], true) ?>
                    <?php endforeach; ?>
        </div>
                <?php endif; ?>
                <?php if ($functionGroups !== []) : ?>
        <h2 class="h5 mb-2">By function</h2>
        <div class="mb-4">
                    <?php foreach ($functionGroups as $fn) : ?>
                        <?= $renderSectionTable($fn['name'], $fn['docs'], '', false) ?>
                    <?php endforeach; ?>
        </div>
                <?php endif; ?>
                <?php if ($typeSections !== []) : ?>
        <h2 class="h5 mb-2">Browse by type</h2>
        <p class="text-body-secondary small mb-2">Every page by its folder type. Open one and sort by name, section/team, or function.</p>
        <div class="mb-4">
                    <?php foreach ($typeSections as $type) : ?>
                        <?= $renderTypeTable($type['name'], $type['pages']) ?>
                    <?php endforeach; ?>
        </div>
                <?php endif; ?>
                <?php if ($unfiledPages !== []) : ?>
        <h2 class="h5 mb-2">Unfiled</h2>
        <p class="text-body-secondary small mb-2">
            Not yet linked to a function, team, or section — grouped by type. Open one and use its <strong>Links</strong> to organise it.
        </p>
        <div class="mb-4">
                    <?php foreach (documentationGroupByType($unfiledPages) as $unfiledGroup) : ?>
                        <?= $renderDocDetails($unfiledGroup['name'], $unfiledGroup['pages'], '', false) ?>
                    <?php endforeach; ?>
        </div>
                <?php endif; ?>
            <?php endif; ?>

        <!-- Subdirectories (only when browsing into a folder; the root uses the
             folder outline above) -->
            <?php if (!$isRoot && !empty($subdirs)) : ?>
        <div class="row g-3 mb-4">
                <?php foreach ($subdirs as $sub) : ?>
            <div class="col-sm-6 col-md-4 col-lg-3">
                <a href="<?= $base ?>/documentation/?dir=<?= urlencode($sub['directory']) ?>"
                   class="card h-100 text-decoration-none border-0 bg-body-tertiary">
                    <div class="card-body d-flex align-items-center">
                        <i class="bi bi-folder-fill text-warning me-2 fs-5" aria-hidden="true"></i>
                        <div>
                            <div class="fw-semibold text-body"><?= htmlspecialchars(ucwords(str_replace(['-', '_'], ' ', $sub['label']))) ?></div>
                            <small class="text-body-secondary"><?= $sub['file_count'] ?> doc<?= $sub['file_count'] !== 1 ? 's' : '' ?></small>
                        </div>
                    </div>
                </a>
            </div>
                <?php endforeach; ?>
        </div>
            <?php endif; ?>

        <!-- Files in current directory (skip README.md on root — rendered inline below) -->
            <?php
            $displayFiles = $isRoot ? array_filter($files, fn($f) => $f['name'] !== 'README.md') : $files;
            ?>
            <?php if (!empty($displayFiles)) : ?>
        <div class="list-group mb-4">
                <?php foreach ($displayFiles as $file) : ?>
            <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($file['path']) ?>"
               class="list-group-item list-group-item-action d-flex justify-content-between align-items-center">
                <div>
                    <i class="bi bi-file-earmark-text me-2" aria-hidden="true"></i>
                    <span class="fw-medium"><?= htmlspecialchars($file['title']) ?></span>
                    <span class="text-body-secondary small ms-2"><?= htmlspecialchars($file['name']) ?></span>
                </div>
                <span class="text-body-secondary small"><?= number_format(($file['size'] ?? 0) / 1024, 1) ?> KB</span>
            </a>
                <?php endforeach; ?>
        </div>
            <?php endif; ?>

            <?php if (empty($subdirs) && empty($displayFiles) && empty($typeSections) && empty($viewerSections) && empty($viewerFunctions) && empty($unfiledPages) && empty($functionGroups)) : ?>
        <div class="text-center text-body-secondary py-5">
            <i class="bi bi-folder2-open fs-1 d-block mb-3" aria-hidden="true"></i>
            <p class="mb-0">No documents in this directory.</p>
            <a href="<?= $base ?>/documentation/" class="btn btn-outline-primary mt-3">Back to Documentation</a>
        </div>
            <?php endif; ?>

        <?php endif; ?>

    <?php elseif ($docCount === 0) : ?>
    <div class="alert alert-info">
        <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
        <strong>Documentation not yet synced.</strong>
        Technical documentation from the GitHub repository will appear here once the sync tool has run.
        <?php if (isSuperUser()) : ?>
            <br><code>php tools/github-docs-sync.php</code>
        <?php endif; ?>
    </div>
    <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
