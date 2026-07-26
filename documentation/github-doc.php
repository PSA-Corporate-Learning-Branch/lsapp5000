<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/Parsedown.php';
require_once __DIR__ . '/../includes/documentation_service.php';
require_once __DIR__ . '/../includes/documentation_bookmark_service.php';

requireAuth();

/**
 * Render the bookmark toggle as a self-contained form, reused for the initial
 * page render and the htmx swap response so both stay in sync.
 */
function renderDocBookmarkButton(string $base, string $path, bool $bookmarked): string
{
    $action = htmlspecialchars($base . '/documentation/github-doc.php?path=' . urlencode($path));
    $icon = $bookmarked ? 'bi-bookmark-fill' : 'bi-bookmark';
    $cls = $bookmarked ? 'btn-primary' : 'btn-outline-secondary';
    $label = $bookmarked ? 'Bookmarked' : 'Bookmark';
    $aria = $bookmarked ? 'Remove bookmark' : 'Add bookmark';
    ob_start();
    ?>
    <form method="post" action="<?= $action ?>" class="d-inline" id="doc-bookmark-form"
          hx-post="<?= $action ?>" hx-target="#doc-bookmark-form" hx-swap="outerHTML">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="toggle_bookmark">
        <button type="submit" class="btn btn-sm <?= $cls ?>"
                aria-label="<?= $aria ?>" aria-pressed="<?= $bookmarked ? 'true' : 'false' ?>">
            <i class="bi <?= $icon ?> me-1" aria-hidden="true"></i><?= $label ?>
        </button>
    </form>
    <?php
    return (string)ob_get_clean();
}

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

// Bookmark toggle (any authenticated user). Runs before the doc loads — a toggle
// needs only the path. htmx swaps just the button; no-JS does a PRG round-trip.
$bookmarkIdir = getAuthenticatedUser() ?: '';
$isBookmarked = isDocumentationBookmarked($db, $bookmarkIdir, $path);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_bookmark') {
    requireCSRFToken();
    $toggle = toggleDocumentationBookmark($db, $bookmarkIdir, $path);
    $isBookmarked = $toggle['bookmarked'] ?? $isBookmarked;
    if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
        header('Content-Type: text/html; charset=utf-8');
        echo renderDocBookmarkButton($base, $path, $isBookmarked);
        exit;
    }
    redirectWithFlash(
        $base . '/documentation/github-doc.php?path=' . urlencode($path),
        $isBookmarked ? 'Added to your bookmarks.' : 'Removed from your bookmarks.',
        'success'
    );
}

// Page ownership (any authenticated user can claim an unowned page; the owner
// or an admin can release). The owner is emailed when the page is edited in-app.
$pageOwner = getDocumentationOwner($db, $path);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['claim_ownership', 'release_ownership', 'assign_ownership'], true)) {
    requireCSRFToken();
    $ownAction = $_POST['action'];
    $backUrl = $base . '/documentation/github-doc.php?path=' . urlencode($path);

    if ($ownAction === 'claim_ownership') {
        $claim = claimDocumentationOwner($db, $path, $bookmarkIdir);
        redirectWithFlash($backUrl, (string)($claim['message'] ?? 'Done.'), $claim['ok'] ? 'success' : 'danger');
    }

    if ($ownAction === 'assign_ownership') {
        // Admin-only: set (or reassign) the owner to any person.
        if (!$isAdmin) {
            redirectWithFlash($backUrl, 'Only admins can assign ownership.', 'danger');
        }
        $assignId = resolvePersonId($db, trim((string)($_POST['owner_id'] ?? '')));
        if ($assignId === null) {
            redirectWithFlash($backUrl, 'Choose a person to assign.', 'danger');
        }
        $assign = assignDocumentationOwner($db, $path, $assignId);
        redirectWithFlash($backUrl, (string)($assign['message'] ?? 'Done.'), $assign['ok'] ? 'success' : 'danger');
    }

    // release_ownership: only the current owner or an admin.
    $canRelease = $pageOwner !== null
        && ($isAdmin || strcasecmp($pageOwner['idir'], $bookmarkIdir) === 0);
    if (!$canRelease) {
        redirectWithFlash($backUrl, 'You cannot release this page.', 'danger');
    }
    releaseDocumentationOwner($db, $path);
    redirectWithFlash($backUrl, 'Ownership released.', 'success');
}

// Function / section linkage management from the page (#350, admin-only).
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array($_POST['action'] ?? '', ['add_function', 'remove_function', 'add_section', 'remove_section'], true)
) {
    requireCSRFToken();
    $backUrl = $base . '/documentation/github-doc.php?path=' . urlencode($path);
    if (!$isAdmin) {
        redirectWithFlash($backUrl, 'Only admins can manage links.', 'danger');
    }
    require_once __DIR__ . '/../includes/function_docs_service.php';
    require_once __DIR__ . '/../includes/documentation_section_service.php';
    $linkAction = (string)$_POST['action'];

    if ($linkAction === 'add_function') {
        $result = addFunctionDocumentation($db, (int)($_POST['function_id'] ?? 0), $path);
        redirectWithFlash($backUrl, (string)($result['message'] ?? 'Function linked.'), $result['ok'] ? 'success' : 'danger');
    }
    if ($linkAction === 'remove_function') {
        removeFunctionDocumentation($db, (int)($_POST['function_id'] ?? 0), $path);
        redirectWithFlash($backUrl, 'Function link removed.', 'success');
    }
    if ($linkAction === 'add_section') {
        addDocumentationSectionPage($db, (int)($_POST['section_id'] ?? 0), $path);
        redirectWithFlash($backUrl, 'Added to section.', 'success');
    }
    removeDocumentationSectionPage($db, (int)($_POST['section_id'] ?? 0), $path);
    redirectWithFlash($backUrl, 'Removed from section.', 'success');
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

// Linkage badges (#352): the functions this page supports and the sections it is
// in. Read-only here — editing them from the page is #350.
require_once __DIR__ . '/../includes/function_docs_service.php';
require_once __DIR__ . '/../includes/documentation_section_service.php';
$pageFunctions = listDocumentationFunctions($db, $path);
$pageSections = listDocumentationSectionsForPage($db, $path);

// Admins can manage those links from the page (#350) — load the pickers' options,
// minus what is already linked.
$addableFunctions = [];
$addableSections = [];
if ($isAdmin) {
    $linkedFnIds = array_flip(array_map('intval', array_column($pageFunctions, 'id')));
    $allFunctions = $db->query('SELECT id, category, name FROM functions ORDER BY category, name')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($allFunctions as $fn) {
        if (!isset($linkedFnIds[(int)$fn['id']])) {
            $addableFunctions[] = $fn;
        }
    }
    $linkedSecIds = array_flip(array_map('intval', array_column($pageSections, 'id')));
    $allSections = $db->query('SELECT id, name FROM doc_sections ORDER BY sort_order, name')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($allSections as $sec) {
        if (!isset($linkedSecIds[(int)$sec['id']])) {
            $addableSections[] = $sec;
        }
    }
}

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

// Screenshots → thumbnail cards with a native <dialog> lightbox
$html = wrapDocScreenshots($html);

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
/* Cap the reading measure so prose doesn't sprawl on wide/4K screens (#365).
   The card header/toolbar stays full-width; only the rendered content is capped. */
.markdown-body { font-size: 0.95rem; line-height: 1.7; max-width: 48rem; }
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
/* A wide table scrolls within the capped column rather than forcing the whole
   page to scroll sideways (#365). */
.markdown-body table { display: block; width: max-content; max-width: 100%; overflow-x: auto; margin-bottom: 1rem; }
.markdown-body img { max-width: 100%; margin: 0.5rem 0; }

/* Screenshot thumbnail cards — floated so text wraps alongside them */
.markdown-body .doc-shot {
    float: right;
    width: 240px;
    margin: 0.35rem 0 0.9rem 1.5rem;
    text-align: center;
}
/* A new section should start clear of a floated screenshot, never wedged beside it */
.markdown-body h1,
.markdown-body h2,
.markdown-body h3 { clear: right; }
/* On narrow screens the float would strangle the text column — center it as a block instead */
@media (max-width: 640px) {
    .markdown-body .doc-shot { float: none; width: auto; max-width: 240px; margin: 1.25rem auto; }
}
.doc-shot__thumb {
    display: block;
    position: relative;
    padding: 0.5rem;
    background: var(--bs-body-bg);
    border: 1px solid var(--bs-border-color);
    border-radius: 0.5rem;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.06);
    transition: box-shadow 0.15s ease, border-color 0.15s ease, transform 0.15s ease;
}
.doc-shot__thumb:hover,
.doc-shot__thumb:focus-visible {
    border-color: var(--bs-primary);
    box-shadow: 0 0.5rem 1rem rgba(0, 0, 0, 0.12);
    transform: translateY(-2px);
    outline: none;
}
.markdown-body .doc-shot__img {
    display: block;
    width: 100%;
    max-width: 220px;
    height: auto;
    margin: 0 auto;
    border-radius: 0.375rem;
}
.doc-shot__zoom {
    position: absolute;
    right: 0.75rem;
    bottom: 0.75rem;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 1.75rem;
    height: 1.75rem;
    background: var(--bs-body-bg);
    color: var(--bs-body-color);
    border: 1px solid var(--bs-border-color);
    border-radius: 0.375rem;
    font-size: 0.85rem;
    opacity: 0;
    transition: opacity 0.15s ease;
}
.doc-shot__thumb:hover .doc-shot__zoom,
.doc-shot__thumb:focus-visible .doc-shot__zoom {
    opacity: 0.95;
}
.doc-shot__caption {
    margin-top: 0.5rem;
    font-size: 0.825rem;
    font-style: italic;
    color: var(--bs-secondary-color);
}

/* Native <dialog> lightbox — no Bootstrap modal involved */
.doc-lightbox {
    max-width: min(92vw, 1200px);
    max-height: 90vh;
    padding: 0;
    border: none;
    border-radius: 0.5rem;
    background: transparent;
    overflow: visible;
}
.doc-lightbox::backdrop {
    background: rgba(0, 0, 0, 0.72);
}
.doc-lightbox__bar {
    position: absolute;
    top: -0.85rem;
    right: -0.85rem;
    margin: 0;
    z-index: 1;
}
.doc-lightbox__close {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 2rem;
    height: 2rem;
    padding: 0;
    font-size: 1.4rem;
    line-height: 1;
    color: var(--bs-body-color);
    background: var(--bs-body-bg);
    border: 1px solid var(--bs-border-color);
    border-radius: 50%;
    box-shadow: 0 0.25rem 0.75rem rgba(0, 0, 0, 0.35);
    cursor: pointer;
}
.doc-lightbox__close:hover,
.doc-lightbox__close:focus-visible { color: var(--bs-primary); }
.doc-lightbox__img {
    display: block;
    max-width: min(92vw, 1200px);
    max-height: 90vh;
    width: auto;
    height: auto;
    margin: 0;
    border-radius: 0.5rem;
    box-shadow: 0 1rem 3rem rgba(0, 0, 0, 0.5);
}

/* Header toolbar popovers (native Popover API — light-dismiss, no JS). Neutralise
   the UA popover padding/inset and anchor under the trigger where supported;
   elsewhere they fall back to the centred popover default, still fully usable. */
/* overflow: visible so the assign people-picker's absolutely-positioned results
   list can drop below the popover instead of being clipped by its edge. */
.doc-toolbar-pop { padding: 0; min-width: 17rem; max-width: 24rem; overflow: visible; }
.doc-toolbar-pop .list-group-item { border-left: 0; border-right: 0; }
@supports (anchor-name: --a) {
    #docOwnerBtn { anchor-name: --doc-owner; }
    #docOwnerPopover {
        position-anchor: --doc-owner;
        margin: 0; inset: auto;
        top: calc(anchor(bottom) + 0.375rem);
        right: anchor(right);
    }
    #docMoreBtn { anchor-name: --doc-more; }
    #docMorePopover {
        position-anchor: --doc-more;
        margin: 0; inset: auto;
        top: calc(anchor(bottom) + 0.375rem);
        right: anchor(right);
    }
    #docLinksBtn { anchor-name: --doc-links; }
    #docLinksPopover {
        position-anchor: --doc-links;
        margin: 0; inset: auto;
        top: calc(anchor(bottom) + 0.375rem);
        right: anchor(right);
    }
}
</style>

<div class="container-fluid">
    <div class="row gx-0">
        <?php
        // Shared docs-hub sidebar (#356) — search + menu + bookmarks. A doc page has
        // no active search term, so the box renders empty.
        $q = '';
        include __DIR__ . '/_sidebar.php';
        ?>
        <div class="col p-3 p-md-4">
            <button class="btn btn-outline-secondary app-sidebar-toggle mb-3" type="button"
                    data-sidebar-target="#docsSidebar" aria-expanded="true" aria-controls="docsSidebar"
                    aria-label="Toggle sidebar">
                <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
            </button>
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
                <?php if ($pageOwner !== null) : ?>
                    &middot; <i class="bi bi-person-check" aria-hidden="true"></i> Owner:
                    <a href="<?= $base ?>/person.php?id=<?= urlencode($pageOwner['idir']) ?>"><?= htmlspecialchars($pageOwner['name'] !== '' ? $pageOwner['name'] : $pageOwner['idir']) ?></a>
                <?php endif; ?>
                <?php if ($pageFunctions !== [] || $pageSections !== []) : ?>
                    <br>
                    <?php if ($pageFunctions !== []) : ?>
                        <i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>Functions:
                        <?php foreach ($pageFunctions as $fn) : ?>
                            <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle"><?= htmlspecialchars($fn['name']) ?></span>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <?php if ($pageSections !== []) : ?>
                        <i class="bi bi-collection ms-2 me-1" aria-hidden="true"></i>Sections:
                        <?php foreach ($pageSections as $sec) : ?>
                            <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle">
                                <?= htmlspecialchars($sec['name']) ?><?php if ($sec['team_scoped']) :
                                    ?> <i class="bi bi-people" title="Team-scoped" aria-hidden="true"></i><?php
                                endif; ?>
                            </span>
                        <?php endforeach; ?>
                    <?php endif; ?>
                <?php endif; ?>
            </span>
            <?php
            $canReleaseOwnership = $pageOwner !== null && ($isAdmin || strcasecmp($pageOwner['idir'], $bookmarkIdir) === 0);
            $canManageOwnership = $pageOwner === null || $canReleaseOwnership || $isAdmin;
            ?>
            <div class="d-flex gap-2 flex-wrap justify-content-end">
                <?= renderDocBookmarkButton($base, $path, $isBookmarked) ?>

                <?php if ($canEdit) : ?>
                    <a href="<?= htmlspecialchars($editUrl) ?>" <?php // nosemgrep: php.lang.security.injection.echoed-request.echoed-request ?>
                       class="btn btn-sm btn-outline-primary text-nowrap">
                        <i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit
                    </a>
                <?php endif; ?>

                <?php // Ownership: claim / release / (admin) assign, consolidated into one native popover. ?>
                <?php if ($canManageOwnership) : ?>
                    <button type="button" popovertarget="docOwnerPopover" id="docOwnerBtn" class="btn btn-sm btn-outline-secondary text-nowrap">
                        <i class="bi bi-person-gear me-1" aria-hidden="true"></i>Owner
                    </button>
                    <div id="docOwnerPopover" popover class="doc-toolbar-pop bg-body text-body border rounded shadow text-start">
                        <div class="p-3">
                            <div class="small text-body-secondary mb-2">
                                <?php if ($pageOwner !== null) : ?>
                                    Current owner: <strong><?= htmlspecialchars($pageOwner['name'] !== '' ? $pageOwner['name'] : $pageOwner['idir']) ?></strong>
                                <?php else : ?>
                                    This page has no owner yet.
                                <?php endif; ?>
                            </div>
                            <?php if ($pageOwner === null) : ?>
                                <form method="post" class="mb-2">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="claim_ownership">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary w-100">
                                        <i class="bi bi-person-check me-1" aria-hidden="true"></i>Claim it for myself
                                    </button>
                                </form>
                            <?php endif; ?>
                            <?php if ($canReleaseOwnership) : ?>
                                <form method="post" class="mb-2">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="release_ownership">
                                    <button type="submit" class="btn btn-sm btn-outline-danger w-100">
                                        <i class="bi bi-person-dash me-1" aria-hidden="true"></i>Release ownership
                                    </button>
                                </form>
                            <?php endif; ?>
                            <?php if ($isAdmin) : ?>
                                <form method="post" class="pt-1">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="assign_ownership">
                                    <label class="form-label small mb-1"><?= $pageOwner !== null ? 'Reassign to' : 'Assign to' ?></label>
                                    <div class="d-flex gap-2 align-items-end">
                                        <div class="flex-grow-1">
                                            <?= peoplePickerField($db, [
                                                'name' => 'owner_id',
                                                'scope' => 'active',
                                                'label' => 'Assign owner',
                                                'placeholder' => 'Search people…',
                                                'required' => true,
                                                'auto_submit' => false,
                                                'show_submit' => false,
                                                'label_sr_only' => true,
                                            ]) ?>
                                        </div>
                                        <button type="submit" class="btn btn-sm btn-primary">Assign</button>
                                    </div>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <?php // Function / section links (admin) — assign from the page, #350. ?>
                <?php if ($isAdmin) : ?>
                    <button type="button" popovertarget="docLinksPopover" id="docLinksBtn" class="btn btn-sm btn-outline-secondary text-nowrap">
                        <i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>Links
                    </button>
                    <div id="docLinksPopover" popover class="doc-toolbar-pop bg-body text-body border rounded shadow text-start">
                        <div class="p-3">
                            <div class="small fw-semibold mb-1">Functions</div>
                            <?php if ($pageFunctions !== []) : ?>
                                <div class="d-flex flex-wrap gap-1 mb-2">
                                    <?php foreach ($pageFunctions as $fn) : ?>
                                        <form method="post" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="remove_function">
                                            <input type="hidden" name="function_id" value="<?= (int)$fn['id'] ?>">
                                            <button type="submit" class="btn btn-sm py-0 bg-info-subtle text-info-emphasis border border-info-subtle"
                                                    aria-label="Remove function <?= htmlspecialchars($fn['name']) ?>">
                                                <?= htmlspecialchars($fn['name']) ?> <i class="bi bi-x" aria-hidden="true"></i>
                                            </button>
                                        </form>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                            <?php if ($addableFunctions !== []) : ?>
                                <form method="post" class="mb-3">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="add_function">
                                    <combo-picker class="d-block" data-placeholder="Search functions…" data-empty-text="No matching functions.">
                                        <div class="input-group input-group-sm">
                                            <select name="function_id" class="form-select" required aria-label="Add a function">
                                                <option value="">Add a function…</option>
                                                <?php foreach ($addableFunctions as $fn) : ?>
                                                    <option value="<?= (int)$fn['id'] ?>"><?= htmlspecialchars($fn['category'] . ' · ' . $fn['name']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="btn btn-outline-success">Add</button>
                                        </div>
                                    </combo-picker>
                                </form>
                            <?php else : ?>
                                <p class="small text-body-secondary mb-3">All functions are linked.</p>
                            <?php endif; ?>

                            <div class="small fw-semibold mb-1">Sections</div>
                            <?php if ($pageSections !== []) : ?>
                                <div class="d-flex flex-wrap gap-1 mb-2">
                                    <?php foreach ($pageSections as $sec) : ?>
                                        <form method="post" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="remove_section">
                                            <input type="hidden" name="section_id" value="<?= (int)$sec['id'] ?>">
                                            <button type="submit" class="btn btn-sm py-0 bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle"
                                                    aria-label="Remove from section <?= htmlspecialchars($sec['name']) ?>">
                                                <?= htmlspecialchars($sec['name']) ?> <i class="bi bi-x" aria-hidden="true"></i>
                                            </button>
                                        </form>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                            <?php if ($addableSections !== []) : ?>
                                <form method="post">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="add_section">
                                    <combo-picker class="d-block" data-placeholder="Search sections…" data-empty-text="No matching sections.">
                                        <div class="input-group input-group-sm">
                                            <select name="section_id" class="form-select" required aria-label="Add to a section">
                                                <option value="">Add to a section…</option>
                                                <?php foreach ($addableSections as $sec) : ?>
                                                    <option value="<?= (int)$sec['id'] ?>"><?= htmlspecialchars($sec['name']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="btn btn-outline-success">Add</button>
                                        </div>
                                    </combo-picker>
                                </form>
                            <?php elseif ($pageSections === []) : ?>
                                <p class="small text-body-secondary mb-0">No sections exist yet — create them under <strong>Sections</strong>.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <?php // Secondary actions in a native "More" popover to keep the toolbar legible. ?>
                <button type="button" popovertarget="docMorePopover" id="docMoreBtn" class="btn btn-sm btn-outline-secondary" aria-label="More actions">
                    <i class="bi bi-three-dots" aria-hidden="true"></i>
                </button>
                <div id="docMorePopover" popover class="doc-toolbar-pop bg-body text-body border rounded shadow text-start">
                    <div class="list-group list-group-flush">
                        <a href="<?= htmlspecialchars($auditUrl) ?>" <?php // nosemgrep: php.lang.security.injection.echoed-request.echoed-request ?>
                           class="list-group-item list-group-item-action">
                            <i class="bi bi-clock-history me-2" aria-hidden="true"></i>History
                        </a>
                        <a href="<?= htmlspecialchars($githubUrl) ?>" class="list-group-item list-group-item-action" target="_blank" rel="noopener">
                            <i class="bi bi-github me-2" aria-hidden="true"></i>View on GitHub
                        </a>
                        <a href="<?= $base ?>/documentation/export.php?path=<?= urlencode($path) ?>"
                           class="list-group-item list-group-item-action" download>
                            <i class="bi bi-file-earmark-word me-2" aria-hidden="true"></i>Export to Word
                        </a>
                        <?php if ($canEdit) : ?>
                            <a href="<?= $base ?>/documentation/upload.php?update=<?= urlencode($path) ?>"
                               class="list-group-item list-group-item-action">
                                <i class="bi bi-file-earmark-arrow-up me-2" aria-hidden="true"></i>Update from Word
                            </a>
                        <?php endif; ?>
                        <?php if ($canEdit) : ?>
                            <form method="post" action="<?= $base ?>/documentation/archive.php">
                                <?= csrfField() ?>
                                <input type="hidden" name="path" value="<?= htmlspecialchars($path) ?>">
                                <input type="hidden" name="action" value="<?= $isArchived ? 'restore' : 'archive' ?>">
                                <button type="submit" class="list-group-item list-group-item-action border-0 w-100 text-start">
                                    <?php if ($isArchived) : ?>
                                        <i class="bi bi-arrow-counterclockwise me-2" aria-hidden="true"></i>Restore
                                    <?php else : ?>
                                        <i class="bi bi-archive me-2" aria-hidden="true"></i>Archive
                                    <?php endif; ?>
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <div class="card-body">
            <div class="markdown-body">
                <?= $html ?>
            </div>
        </div>
    </div>
        </div><!-- /.col -->
    </div><!-- /.row -->
</div><!-- /.container-fluid -->

<?php if (str_contains($html, 'class="mermaid"')) : ?>
<script src="<?= $base ?>/assets/vendor/mermaid/mermaid.min.js"></script>
<script>
mermaid.initialize({ startOnLoad: true, theme: document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'default' });
</script>
<?php endif; ?>
<?php if (str_contains($html, 'doc-shot__thumb')) : ?>
<script>
// Screenshot lightbox. JavaScript is needed only to OPEN a native <dialog> as a
// modal — showModal() has no HTML-only trigger. This is progressive enhancement:
// each thumbnail is a plain link to the full-size image, so with JS disabled (or
// on a browser without <dialog>) clicking still shows the screenshot.
document.querySelectorAll('.doc-shot__thumb').forEach(function (link) {
    var dlg = link.closest('.doc-shot').querySelector('dialog');
    if (!dlg || typeof dlg.showModal !== 'function') {
        return; // no <dialog> support → the href fallback handles it
    }
    link.addEventListener('click', function (event) {
        event.preventDefault();
        dlg.showModal();
    });
    // Click on the backdrop (outside the image) closes the dialog.
    dlg.addEventListener('click', function (event) {
        if (event.target === dlg) {
            dlg.close();
        }
    });
});
</script>
<?php endif; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
