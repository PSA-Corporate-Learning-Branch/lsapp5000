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

// Folder outline for the root landing (#349): every active page grouped by its
// top-level docs/ folder, shown as collapsed sections so all pages are reachable
// without a wall of links. Archived pages and the root README are excluded.
$folderSections = [];
if ($isRoot && $q === '' && $docCount > 0) {
    $rows = $db->query(
        "SELECT path, title, directory FROM github_docs
         WHERE path NOT LIKE 'docs/archive/%' AND path != 'docs/README.md'
         ORDER BY title COLLATE NOCASE"
    )->fetchAll(PDO::FETCH_ASSOC);
    $grouped = [];
    foreach ($rows as $row) {
        if ($row['directory'] === 'docs') {
            continue; // root-level pages are listed on their own below
        }
        $top = explode('/', substr((string)$row['directory'], strlen('docs/')))[0];
        $grouped[$top][] = ['path' => (string)$row['path'], 'title' => (string)$row['title']];
    }
    ksort($grouped);
    foreach ($grouped as $folder => $pages) {
        $folderSections[] = ['name' => ucwords(str_replace(['-', '_'], ' ', $folder)), 'pages' => $pages];
    }
}

// The viewer's own bookmarks power a side widget beside "For your team" (#349).
// Archived bookmarks are excluded, matching the archived-invisible invariant.
$landingBookmarks = [];
if ($isRoot && $q === '' && $docCount > 0) {
    require_once __DIR__ . '/../includes/documentation_bookmark_service.php';
    foreach (listDocumentationBookmarks($db, getAuthenticatedUser() ?: '') as $bm) {
        if (!str_starts_with((string)$bm['doc_path'], 'docs/archive/')) {
            $landingBookmarks[] = $bm;
        }
    }
}

// Docs grouped by the function they support (#352) — a "By function" browse group
// beside the folders. Only functions with an active doc appear (archived excluded).
$functionGroups = [];
if ($isRoot && $q === '' && $docCount > 0) {
    require_once __DIR__ . '/../includes/documentation_dashboard_service.php';
    $functionGroups = documentationDashboardDocsByFunction($db);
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
$canCreateDocs = isAdmin() && isDocumentationWriteEnabled();

$page_title = 'Documentation';
include __DIR__ . '/../includes/header.php';
?>

<div class="container py-4">
    <div class="d-flex justify-content-between align-items-start mb-2">
        <h1 class="mb-0">Documentation<?= docInfoIcon('docs/guides/documentation-hub.md', 'About the Documentation Hub') ?></h1>
        <div class="d-flex gap-2">
            <a href="<?= $base ?>/documentation/dashboard.php" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-speedometer2 me-1" aria-hidden="true"></i>Dashboard
            </a>
            <?php if (isAdmin()) : ?>
                <a href="<?= $base ?>/documentation/sections.php" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-collection me-1" aria-hidden="true"></i>Sections
                </a>
            <?php endif; ?>
            <?php if ($canCreateDocs) : ?>
                <a href="<?= $base ?>/documentation/upload.php<?= $currentDir !== 'docs' ? '?dir=' . urlencode($currentDir) : '' ?>"
                   class="btn btn-sm btn-outline-primary">
                    <i class="bi bi-file-earmark-word me-1" aria-hidden="true"></i>Import Word
                </a>
                <a href="<?= $base ?>/documentation/new.php<?= $currentDir !== 'docs' ? '?dir=' . urlencode($currentDir) : '' ?>"
                   class="btn btn-sm btn-primary">
                    <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New page
                </a>
            <?php endif; ?>
        </div>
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
    </p>

    <?php if ($docCount > 0) : ?>
    <!-- Search -->
    <form method="get" class="mb-4">
        <div class="input-group">
            <input type="search" name="q" class="form-control"
                   placeholder="Search documentation&hellip;"
                   value="<?= htmlspecialchars($q) ?>"
                   aria-label="Search documentation">
            <button class="btn btn-outline-primary" type="submit">
                <i class="bi bi-search" aria-hidden="true"></i> Search
            </button>
            <?php if ($q !== '') : ?>
                <a href="<?= $base ?>/documentation/" class="btn btn-outline-secondary">Clear</a>
            <?php endif; ?>
        </div>
        <?php if ($q !== '' && strlen($q) < 2) : ?>
            <div class="form-text text-warning">Search requires at least 2 characters.</div>
        <?php endif; ?>
    </form>

        <?php if ($q !== '') : ?>
        <!-- Search Results -->
            <?php
            $activeCount = count($searchResults);

            // Render one result row.
            $renderDocResult = function (array $result) use ($base, $q) {
                $dirLabel = $result['directory'] === 'docs' ? '' : str_replace('docs/', '', $result['directory']);
                ob_start(); ?>
            <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($result['path']) ?>&hl=<?= htmlspecialchars(urlencode($q)) ?>"
               class="list-group-item list-group-item-action">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <h3 class="h6 mb-1">
                            <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>
                            <?= htmlspecialchars($result['title']) ?>
                        </h3>
                        <?php if ($dirLabel) : ?>
                            <span class="badge bg-body-secondary text-body-emphasis me-2"><?= htmlspecialchars($dirLabel) ?></span>
                        <?php endif; ?>
                        <span class="text-body-secondary small"><?= $result['snippet'] ?></span>
                    </div>
                    <span class="text-body-secondary small text-nowrap ms-3"><?= number_format(($result['size'] ?? 0) / 1024, 1) ?> KB</span>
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
        <div class="list-group mb-4">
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

            <?php if ($isRoot && (!empty($viewerSections) || !empty($folderSections) || !empty($landingBookmarks) || !empty($functionGroups))) : ?>
        <!-- Curated sections (expanded) + folder outline (collapsed) — #344/#349 -->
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
                // Bookmarks side-widget (only when the viewer has non-archived bookmarks).
                $renderBookmarkWidget = static function (array $bookmarks) use ($base): string {
                    if ($bookmarks === []) {
                        return '';
                    }
                    ob_start(); ?>
            <div class="card">
                <div class="card-header"><i class="bi bi-bookmark-fill me-1" aria-hidden="true"></i>Your bookmarks</div>
                <ul class="list-group list-group-flush">
                    <?php foreach ($bookmarks as $bm) : ?>
                    <li class="list-group-item">
                        <?php if ($bm['exists']) : ?>
                        <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($bm['doc_path']) ?>">
                            <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><?= htmlspecialchars($bm['title']) ?>
                        </a>
                        <?php else : ?>
                        <span class="text-body-secondary">
                            <i class="bi bi-file-earmark-x me-1" aria-hidden="true"></i><?= htmlspecialchars($bm['title']) ?>
                            <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle ms-1">unavailable</span>
                        </span>
                        <?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>
                    <?php return (string)ob_get_clean();
                };
                $teamSections = array_values(array_filter($viewerSections, static fn ($s) => $s['team_scoped']));
                $globalSections = array_values(array_filter($viewerSections, static fn ($s) => !$s['team_scoped']));
                $teamHtml = '';
    foreach ($teamSections as $s) {
        $teamHtml .= $renderDocDetails($s['name'], $s['pages'], (string)$s['description'], true);
    }
                $bookmarkWidget = $renderBookmarkWidget($landingBookmarks);
    ?>
                <?php if ($bookmarkWidget !== '') : ?>
        <div class="row g-4 mb-2">
            <div class="col-lg-8">
                    <?php if ($teamHtml !== '') : ?>
                <h2 class="h5 mb-2"><?= htmlspecialchars($teamHeading) ?></h2>
                <div class="mb-3"><?= $teamHtml ?></div>
                    <?php endif; ?>
            </div>
            <div class="col-lg-4"><?= $bookmarkWidget ?></div>
        </div>
                <?php elseif ($teamHtml !== '') : ?>
        <h2 class="h5 mb-2"><?= htmlspecialchars($teamHeading) ?></h2>
        <div class="mb-4"><?= $teamHtml ?></div>
                <?php endif; ?>
                <?php if ($globalSections !== []) : ?>
        <h2 class="h5 mb-2">Everyone</h2>
        <div class="mb-4">
                    <?php foreach ($globalSections as $s) : ?>
                        <?= $renderDocDetails($s['name'], $s['pages'], (string)$s['description'], true) ?>
                    <?php endforeach; ?>
        </div>
                <?php endif; ?>
                <?php if ($folderSections !== []) : ?>
        <h2 class="h5 mb-2">Browse the docs</h2>
        <div class="mb-4">
                    <?php foreach ($folderSections as $folder) : ?>
                        <?= $renderDocDetails($folder['name'], $folder['pages'], '', false) ?>
                    <?php endforeach; ?>
        </div>
                <?php endif; ?>
                <?php if ($functionGroups !== []) : ?>
        <h2 class="h5 mb-2">By function</h2>
        <div class="mb-4">
                    <?php foreach ($functionGroups as $fn) : ?>
                        <?= $renderDocDetails($fn['name'], $fn['docs'], '', false) ?>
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

            <?php if (empty($subdirs) && empty($displayFiles) && empty($folderSections) && empty($viewerSections) && empty($landingBookmarks) && empty($functionGroups)) : ?>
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

<?php include __DIR__ . '/../includes/footer.php'; ?>
