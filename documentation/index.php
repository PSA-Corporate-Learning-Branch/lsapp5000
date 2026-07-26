<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/Parsedown.php';

requireAuth();

$base = APP_BASE_PATH;
$owner = 'PSA-Corporate-Learning-Branch';
$repo = 'lsapp5000';

function normalizeDocPath(string $path): string
{
    $segments = preg_split('#/+#', trim($path, '/')) ?: [];
    $normalized = [];

    foreach ($segments as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }
        if ($segment === '..') {
            if (!empty($normalized)) {
                array_pop($normalized);
            }
            continue;
        }
        $normalized[] = $segment;
    }

    return implode('/', $normalized);
}

// Current directory (default: docs root)
$dir = trim($_GET['dir'] ?? '');
$q = trim($_GET['q'] ?? '');
$isRoot = ($dir === '' || $dir === 'docs');
$currentDir = $dir ?: 'docs';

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

// Fetch README.md for root view
$readmeHtml = '';
if ($isRoot && $docCount > 0) {
    $readmeStmt = $db->prepare("SELECT content FROM github_docs WHERE path = 'docs/README.md'");
    $readmeStmt->execute();
    $readmeContent = $readmeStmt->fetchColumn();
    if ($readmeContent) {
        // Rewrite relative .md links to doc viewer
        $readmeContent = preg_replace_callback(
            '/\[([^\]]*)\]\((?!https?:\/\/)([^)]*\.md(?:#[^)]*)?)\)/',
            function ($matches) use ($base) {
                $linkTarget = $matches[2];
                $anchor = '';
                if (str_contains($linkTarget, '#')) {
                    [$linkTarget, $anchor] = explode('#', $linkTarget, 2);
                    $anchor = '#' . $anchor;
                }
                $docPath = normalizeDocPath('docs/' . ltrim($linkTarget, './'));
                return '[' . $matches[1] . '](' . $base . '/documentation/github-doc.php?path=' . urlencode($docPath) . $anchor . ')';
            },
            $readmeContent
        );
        $parsedown = new Parsedown();
        $parsedown->setSafeMode(true);
        $readmeHtml = $parsedown->text($readmeContent);
        $readmeHtml = str_replace('<table>', '<table class="table table-sm table-bordered">', $readmeHtml);
    }
}

// Team-aware sections featured on the root landing (#344). Surfacing only:
// getDocumentationSectionsForViewer returns global sections plus those scoped to
// the viewer's team (people.role) and its ancestors. Nothing is hidden elsewhere.
$viewerSections = [];
if ($isRoot && $q === '' && $docCount > 0) {
    require_once __DIR__ . '/../includes/documentation_section_service.php';
    $viewerTeamId = (getCurrentUser()['role'] ?? '') !== '' ? (string)getCurrentUser()['role'] : null;
    $viewerSections = getDocumentationSectionsForViewer($db, $viewerTeamId);
}

// --- Search mode ---
// Active and archived matches are queried separately so archived docs (tucked
// under docs/archive/) never crowd active results out of the result limit —
// they surface only behind a disclosure below the active list.
$searchResults = [];
$archivedResults = [];
if ($q !== '' && strlen($q) >= 2 && $docCount > 0) {
    $ftsSafe = preg_replace('/[+\-*(){}[\]^~<>:;!@#$%&|\\\\\/]/', ' ', $q);
    $ftsQuery = '"' . str_replace('"', '""', trim(preg_replace('/\s+/', ' ', $ftsSafe))) . '"';
    $selectCols = "gd.path, gd.name, gd.directory, gd.title, gd.size,
                   snippet(github_docs_fts, 2, '<mark>', '</mark>', '&hellip;', 40) AS snippet,
                   bm25(github_docs_fts) AS rank";
    $archiveFilter = "(gd.directory = 'docs/archive' OR gd.directory LIKE 'docs/archive/%')";
    try {
        $stmt = $db->prepare("
            SELECT $selectCols
            FROM github_docs_fts fts
            JOIN github_docs gd ON gd.path = fts.path
            WHERE github_docs_fts MATCH :q AND NOT $archiveFilter
            ORDER BY rank
            LIMIT 30
        ");
        $stmt->execute([':q' => $ftsQuery]);
        $searchResults = $stmt->fetchAll();

        $stmt = $db->prepare("
            SELECT $selectCols
            FROM github_docs_fts fts
            JOIN github_docs gd ON gd.path = fts.path
            WHERE github_docs_fts MATCH :q AND $archiveFilter
            ORDER BY rank
            LIMIT 30
        ");
        $stmt->execute([':q' => $ftsQuery]);
        $archivedResults = $stmt->fetchAll();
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

    // Keep the archive folder at the end of the listing so active material
    // reads first; everything else stays alphabetical.
    usort($subdirs, function ($a, $b) {
        $aArch = $a['directory'] === 'docs/archive' ? 1 : 0;
        $bArch = $b['directory'] === 'docs/archive' ? 1 : 0;
        return $aArch <=> $bArch ?: strcmp($a['label'], $b['label']);
    });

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
            $archivedCount = count($archivedResults);

            // Render one result row. Shared by the active list and the archived
            // disclosure so both stay identical.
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
            <?php elseif ($archivedCount > 0) : ?>
                No active results for &ldquo;<?= htmlspecialchars($q) ?>&rdquo;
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

            <?php if ($archivedCount > 0) : ?>
        <details class="mb-4"<?= $activeCount === 0 ? ' open' : '' ?>>
            <summary class="text-body-secondary mb-2" style="cursor: pointer;">
                <i class="bi bi-archive me-1" aria-hidden="true"></i>
                <?= $archivedCount ?> archived result<?= $archivedCount !== 1 ? 's' : '' ?>
            </summary>
            <div class="list-group">
                <?php foreach ($archivedResults as $result) : ?>
                    <?= $renderDocResult($result) ?>
                <?php endforeach; ?>
            </div>
        </details>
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

            <?php if ($isRoot && !empty($viewerSections)) : ?>
        <!-- Team-aware featured sections (#344) -->
                <?php
                $teamSections = array_values(array_filter($viewerSections, static fn ($s) => $s['team_scoped']));
                $globalSections = array_values(array_filter($viewerSections, static fn ($s) => !$s['team_scoped']));
                $renderDocSectionGroup = static function (array $group, string $heading) use ($base): string {
                    if ($group === []) {
                        return '';
                    }
                    ob_start(); ?>
        <h2 class="h5 mb-3"><?= htmlspecialchars($heading) ?></h2>
        <div class="row g-3 mb-4">
                    <?php foreach ($group as $section) : ?>
            <div class="col-md-6">
                <div class="card h-100">
                    <div class="card-body">
                        <h3 class="h6 mb-1"><?= htmlspecialchars($section['name']) ?></h3>
                        <?php if ($section['description'] !== '') : ?>
                            <p class="text-body-secondary small mb-2"><?= htmlspecialchars($section['description']) ?></p>
                        <?php endif; ?>
                        <ul class="list-unstyled mb-0">
                            <?php foreach ($section['pages'] as $page) : ?>
                            <li class="mb-1">
                                <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($page['path']) ?>">
                                    <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><?= htmlspecialchars($page['title']) ?>
                                </a>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            </div>
                    <?php endforeach; ?>
        </div>
                    <?php return (string)ob_get_clean();
                };
                echo $renderDocSectionGroup($teamSections, 'For your team');
                echo $renderDocSectionGroup($globalSections, 'Everyone');
    ?>
            <?php endif; ?>

        <!-- Subdirectories -->
            <?php if (!empty($subdirs)) : ?>
        <div class="row g-3 mb-4">
                <?php foreach ($subdirs as $sub) :
                    $subIsArchive = $sub['directory'] === 'docs/archive';
                    ?>
            <div class="col-sm-6 col-md-4 col-lg-3">
                <a href="<?= $base ?>/documentation/?dir=<?= urlencode($sub['directory']) ?>"
                   class="card h-100 text-decoration-none border-0 <?= $subIsArchive ? 'bg-body-secondary' : 'bg-body-tertiary' ?>">
                    <div class="card-body d-flex align-items-center">
                        <i class="bi <?= $subIsArchive ? 'bi-archive-fill text-body-secondary' : 'bi-folder-fill text-warning' ?> me-2 fs-5" aria-hidden="true"></i>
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

            <?php if ($isRoot && $readmeHtml) : ?>
        <div class="markdown-body mt-4">
                <?= $readmeHtml ?>
        </div>
            <?php endif; ?>

            <?php if (empty($subdirs) && empty($displayFiles) && !$readmeHtml) : ?>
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

<?php if ($readmeHtml) : ?>
<style>
.markdown-body { font-size: 0.95rem; line-height: 1.7; }
.markdown-body h1 { font-size: 1.75rem; margin-top: 2rem; margin-bottom: 0.75rem; padding-bottom: 0.3rem; border-bottom: 1px solid var(--bs-border-color); }
.markdown-body h2 { font-size: 1.4rem; margin-top: 1.75rem; margin-bottom: 0.6rem; padding-bottom: 0.25rem; border-bottom: 1px solid var(--bs-border-color); }
.markdown-body h3 { font-size: 1.15rem; margin-top: 1.5rem; margin-bottom: 0.5rem; }
.markdown-body h1:first-child { margin-top: 0; }
.markdown-body p { margin-bottom: 0.75rem; }
.markdown-body pre { background: var(--bs-tertiary-bg); border: 1px solid var(--bs-border-color); border-radius: 0.375rem; padding: 1rem; overflow-x: auto; font-size: 0.85rem; margin-bottom: 1rem; }
.markdown-body code { background: var(--bs-tertiary-bg); padding: 0.15rem 0.35rem; border-radius: 0.25rem; font-size: 0.875em; }
.markdown-body pre code { background: none; padding: 0; font-size: inherit; }
.markdown-body blockquote { border-left: 4px solid var(--bs-primary); padding: 0.5rem 1rem; margin: 1rem 0; background: var(--bs-tertiary-bg); border-radius: 0 0.375rem 0.375rem 0; }
.markdown-body blockquote p:last-child { margin-bottom: 0; }
.markdown-body ul, .markdown-body ol { padding-left: 1.5rem; margin-bottom: 0.75rem; }
.markdown-body li { margin-bottom: 0.25rem; }
.markdown-body hr { margin: 1.5rem 0; }
.markdown-body .table th { background: var(--bs-tertiary-bg); }
</style>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
