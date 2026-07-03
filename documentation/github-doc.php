<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/Parsedown.php';
require_once __DIR__ . '/../includes/documentation_service.php';

requireAuth();

$base = APP_BASE_PATH;
$owner = 'PSA-Corporate-Learning-Branch';
$repo = 'lsapp5000';

$isAdmin = isAdmin();
$writesEnabled = isDocumentationWriteEnabled();
$canEdit = $isAdmin && $writesEnabled;
$isEditMode = $canEdit && ($_GET['edit'] ?? '') === '1';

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

$path = trim($_GET['path'] ?? '', '/');
$path = normalizeDocPath($path);

// Only allow docs/ directory files ending in .md
if (!$path || !str_ends_with($path, '.md') || !str_starts_with($path, 'docs/')) {
    header('Location: ' . $base . '/documentation/');
    exit;
}

// Query from local database mirror
$doc = null;
try {
    $stmt = $db->prepare("SELECT title, content, directory, synced_at FROM github_docs WHERE path = ?");
    $stmt->execute([$path]);
    $doc = $stmt->fetch();
} catch (PDOException $e) {
    // Table may not exist yet
}

if (!$doc) {
    $page_title = 'Document Not Found';
    include __DIR__ . '/../includes/header.php';
    ?>
    <div class="container py-5 text-center">
        <h1 class="mb-3">Document Not Found</h1>
        <p class="text-body-secondary">Could not find <code><?= htmlspecialchars($path) ?></code> in the local documentation mirror.</p>
        <p class="text-body-secondary">The documentation may not have been synced yet.</p>
        <a href="<?= $base ?>/documentation/" class="btn btn-outline-primary">Back to Documentation</a>
    </div>
    <?php
    include __DIR__ . '/../includes/footer.php';
    exit;
}

// Edit-mode branch — render the editor instead of the rendered markdown.
if ($isEditMode) {
    $fresh = loadDocumentationFromGithubAndCache($db, $path);
    $title = $doc['title'];
    $docDirectory = $doc['directory'];
    $page_title = 'Editing ' . $title;
    include __DIR__ . '/../includes/header.php';
    include __DIR__ . '/edit_form.php';
    include __DIR__ . '/../includes/footer.php';
    exit;
}

$content = $doc['content'];
$title = $doc['title'];
$docDirectory = $doc['directory'];
$syncedAt = $doc['synced_at'];

// Rewrite relative paths before Parsedown processes the markdown
$dirPath = dirname($path);

// Images → proxy endpoint
$content = preg_replace_callback(
    '/!\[([^\]]*)\]\((?!https?:\/\/)([^)]+)\)/',
    function ($matches) use ($base, $dirPath) {
        $imgPath = normalizeDocPath($dirPath . '/' . $matches[2]);
        return '![' . $matches[1] . '](' . $base . '/documentation/github-image.php?path=' . urlencode($imgPath) . ')';
    },
    $content
);

// Internal .md links → viewer (must run after images to avoid matching image syntax)
$content = preg_replace_callback(
    '/\[([^\]]*)\]\((?!https?:\/\/)([^)]*\.md(?:#[^)]*)?)\)/',
    function ($matches) use ($base, $dirPath) {
        $linkTarget = $matches[2];
        // Split off anchor
        $anchor = '';
        if (str_contains($linkTarget, '#')) {
            [$linkTarget, $anchor] = explode('#', $linkTarget, 2);
            $anchor = '#' . $anchor;
        }
        $docPath = normalizeDocPath($dirPath . '/' . $linkTarget);
        return '[' . $matches[1] . '](' . $base . '/documentation/github-doc.php?path=' . urlencode($docPath) . $anchor . ')';
    },
    $content
);

$parsedown = new Parsedown();
$parsedown->setSafeMode(true);
$html = $parsedown->text($content);

// Post-process: add Bootstrap classes to tables and images
$html = str_replace('<table>', '<table class="table table-sm table-bordered">', $html);
$html = str_replace('<img ', '<img class="img-fluid rounded" ', $html);

// Convert mermaid code blocks to mermaid divs for client-side rendering
$html = preg_replace(
    '#<pre><code class="language-mermaid">(.*?)</code></pre>#s',
    '<pre class="mermaid">$1</pre>',
    $html
);

$githubUrl = "https://github.com/$owner/$repo/blob/main/" . $path;
$auditUrl = $base . '/audit/?entity_type=github_docs&entity_id=' . urlencode($path);
$editUrl = '?path=' . urlencode($path) . '&edit=1';
$isArchived = isArchivedDocPath($path);

$page_title = $title;
include __DIR__ . '/../includes/header.php';
?>

<style>
.markdown-body { font-size: 0.95rem; line-height: 1.7; }
.markdown-body h1 { font-size: 1.75rem; margin-top: 2rem; margin-bottom: 0.75rem; padding-bottom: 0.3rem; border-bottom: 1px solid var(--bs-border-color); }
.markdown-body h2 { font-size: 1.4rem; margin-top: 1.75rem; margin-bottom: 0.6rem; padding-bottom: 0.25rem; border-bottom: 1px solid var(--bs-border-color); }
.markdown-body h3 { font-size: 1.15rem; margin-top: 1.5rem; margin-bottom: 0.5rem; }
.markdown-body h4 { font-size: 1rem; margin-top: 1.25rem; margin-bottom: 0.4rem; }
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
.markdown-body .table { margin-bottom: 1rem; }
.markdown-body .table th { background: var(--bs-tertiary-bg); }
.markdown-body img { max-width: 100%; margin: 0.5rem 0; }
</style>

<div class="container py-4">
    <?php
    // Build breadcrumb linking back to directory browser
    $bcSegments = explode('/', $docDirectory);
    $bcCumulative = '';
    ?>
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/documentation/">Documentation</a></li>
            <?php foreach ($bcSegments as $i => $seg) :
                $bcCumulative .= ($bcCumulative !== '' ? '/' : '') . $seg;
                if ($i === 0 && $seg === 'docs') {
                    continue; // skip root 'docs' — that's the Documentation link above
                }
                ?>
                <li class="breadcrumb-item">
                    <a href="<?= $base ?>/documentation/?dir=<?= urlencode($bcCumulative) ?>"><?= htmlspecialchars(ucwords(str_replace(['-', '_'], ' ', $seg))) ?></a>
                </li>
            <?php endforeach; ?>
            <li class="breadcrumb-item active"><?= htmlspecialchars($title) ?></li>
        </ol>
    </nav>

    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span class="text-body-secondary small">
                <code><?= htmlspecialchars($path) ?></code>
                <?php if ($isArchived) : ?>
                    <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle ms-1">
                        <i class="bi bi-archive me-1" aria-hidden="true"></i>Archived
                    </span>
                <?php endif; ?>
                <?php if ($syncedAt) : ?>
                    &middot; Synced <?= htmlspecialchars(date('M j, Y g:ia', strtotime($syncedAt))) ?>
                <?php endif; ?>
            </span>
            <div class="d-flex gap-2">
                <a href="<?= htmlspecialchars($auditUrl) ?>" <?php // nosemgrep: php.lang.security.injection.echoed-request.echoed-request ?>
                   class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-clock-history me-1" aria-hidden="true"></i>History
                </a>
                <?php if ($canEdit) : ?>
                    <a href="<?= htmlspecialchars($editUrl) ?>" <?php // nosemgrep: php.lang.security.injection.echoed-request.echoed-request ?>
                       class="btn btn-sm btn-outline-primary">
                        <i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit
                    </a>
                    <form method="post" action="<?= $base ?>/documentation/archive.php" class="d-inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="path" value="<?= htmlspecialchars($path) ?>">
                        <input type="hidden" name="action" value="<?= $isArchived ? 'restore' : 'archive' ?>">
                        <button type="submit" class="btn btn-sm btn-outline-secondary">
                            <?php if ($isArchived) : ?>
                                <i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Restore
                            <?php else : ?>
                                <i class="bi bi-archive me-1" aria-hidden="true"></i>Archive
                            <?php endif; ?>
                        </button>
                    </form>
                <?php endif; ?>
                <a href="<?= htmlspecialchars($githubUrl) ?>" class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener">
                    <i class="bi bi-github me-1" aria-hidden="true"></i>View on GitHub
                </a>
            </div>
        </div>
        <div class="card-body">
            <div class="markdown-body">
                <?= $html ?>
            </div>
        </div>
    </div>
</div>

<?php if (str_contains($html, 'class="mermaid"')) : ?>
<script src="<?= $base ?>/assets/vendor/mermaid/mermaid.min.js"></script>
<script>
mermaid.initialize({ startOnLoad: true, theme: document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'default' });
</script>
<?php endif; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
