<?php

/**
 * Documentation hub sidebar (#356) — the standard app-sidebar, shared by the
 * landing and the doc viewer. Holds search, the hub menu (Dashboard / Sections /
 * Import / New, gated), and the viewer's bookmarks. Archived bookmarks are
 * excluded, matching the archived-invisible invariant.
 *
 * Self-contained: it derives $base and admin state from the canonical helpers, so
 * the only scope contract is $db (PDO). Optional: $q (current search term, to
 * pre-fill the box), $sidebarActive ('home'|'dashboard'|'sections'|'import'|'new'
 * to highlight the current menu item), and $sidebarExtra (a callable rendered below
 * the menu — the dashboard uses it for its section nav, the viewer for page
 * context, so the menu keeps a consistent place).
 */

require_once __DIR__ . '/../includes/documentation_bookmark_service.php';
require_once __DIR__ . '/../includes/documentation_service.php';

$base = APP_BASE_PATH;
$isAdmin = isAdmin();
$sidebarQ = $q ?? '';
$sidebarCanCreate = $isAdmin && isDocumentationWriteEnabled();
$sidebarBookmarks = [];
foreach (listDocumentationBookmarks($db, getAuthenticatedUser() ?: '') as $sidebarBm) {
    if (!str_starts_with((string)$sidebarBm['doc_path'], 'docs/archive/')) {
        $sidebarBookmarks[] = $sidebarBm;
    }
}
?>
<aside class="app-sidebar col-md-3 bg-body-tertiary border-end" id="docsSidebar">
    <div class="app-sidebar-inner p-4">
        <form method="get" action="<?= $base ?>/documentation/" class="mb-4" role="search">
            <label for="docs-search" class="form-label">Search docs</label>
            <div class="input-group">
                <input type="search" name="q" id="docs-search" class="form-control"
                       value="<?= htmlspecialchars($sidebarQ) ?>" placeholder="Search documentation…"
                       aria-label="Search documentation">
                <button class="btn btn-outline-primary" type="submit" aria-label="Search">
                    <i class="bi bi-search" aria-hidden="true"></i>
                </button>
            </div>
        </form>

        <div class="list-group mb-4">
            <a href="<?= $base ?>/documentation/" class="list-group-item list-group-item-action<?= ($sidebarActive ?? '') === 'home' ? ' active' : '' ?>">
                <i class="bi bi-house-door me-2" aria-hidden="true"></i>Documentation home
            </a>
            <a href="<?= $base ?>/documentation/dashboard.php" class="list-group-item list-group-item-action<?= ($sidebarActive ?? '') === 'dashboard' ? ' active' : '' ?>">
                <i class="bi bi-speedometer2 me-2" aria-hidden="true"></i>Dashboard
            </a>
            <?php if ($isAdmin) : ?>
                <a href="<?= $base ?>/documentation/sections.php" class="list-group-item list-group-item-action<?= ($sidebarActive ?? '') === 'sections' ? ' active' : '' ?>">
                    <i class="bi bi-collection me-2" aria-hidden="true"></i>Sections
                </a>
            <?php endif; ?>
            <?php if ($sidebarCanCreate) : ?>
                <a href="<?= $base ?>/documentation/upload.php" class="list-group-item list-group-item-action<?= ($sidebarActive ?? '') === 'import' ? ' active' : '' ?>">
                    <i class="bi bi-file-earmark-word me-2" aria-hidden="true"></i>Import Word
                </a>
                <a href="<?= $base ?>/documentation/new.php" class="list-group-item list-group-item-action<?= ($sidebarActive ?? '') === 'new' ? ' active' : '' ?>">
                    <i class="bi bi-plus-lg me-2" aria-hidden="true"></i>New page
                </a>
            <?php endif; ?>
        </div>

        <?php // Your bookmarks — a collapsible card under the main menu (#370). ?>
        <?php if ($sidebarBookmarks !== []) : ?>
            <details class="card mb-4">
                <summary class="card-header small fw-semibold" style="cursor: pointer;">
                    <i class="bi bi-bookmark-fill me-1" aria-hidden="true"></i>Your bookmarks
                    <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle ms-1"><?= count($sidebarBookmarks) ?></span>
                </summary>
                <div class="list-group list-group-flush small">
                    <?php foreach ($sidebarBookmarks as $sidebarBm) : ?>
                        <?php if ($sidebarBm['exists']) : ?>
                            <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($sidebarBm['doc_path']) ?>"
                               class="list-group-item list-group-item-action py-2 text-truncate">
                                <i class="bi bi-file-earmark-text me-2" aria-hidden="true"></i><?= htmlspecialchars($sidebarBm['title']) ?>
                            </a>
                        <?php else : ?>
                            <span class="list-group-item py-2 text-truncate text-body-secondary" title="No longer available">
                                <i class="bi bi-file-earmark-x me-2" aria-hidden="true"></i><?= htmlspecialchars($sidebarBm['title']) ?>
                            </span>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            </details>
        <?php endif; ?>

        <?php // Optional slot — the dashboard's section nav or the doc viewer's page
              // context ride here, below the menu + bookmarks (#361/#370). ?>
        <?php if (isset($sidebarExtra) && is_callable($sidebarExtra)) : ?>
            <?php $sidebarExtra(); ?>
        <?php endif; ?>
    </div>
</aside>
<?php include __DIR__ . '/_sidebar_toggle.php'; ?>
