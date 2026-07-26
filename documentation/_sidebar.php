<?php

/**
 * Documentation hub sidebar (#356) — the standard app-sidebar, shared by the
 * landing and the doc viewer. Holds search, the hub menu (Dashboard / Sections /
 * Import / New, gated), and the viewer's bookmarks. Archived bookmarks are
 * excluded, matching the archived-invisible invariant.
 *
 * Self-contained: it derives $base and admin state from the canonical helpers, so
 * the only scope contract is $db (PDO) and an optional $q (the current search
 * term, used to pre-fill the box on the landing).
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

        <div class="d-grid gap-2 mb-4">
            <a href="<?= $base ?>/documentation/" class="btn btn-sm btn-outline-secondary text-start">
                <i class="bi bi-house-door me-1" aria-hidden="true"></i>Documentation home
            </a>
            <a href="<?= $base ?>/documentation/dashboard.php" class="btn btn-sm btn-outline-secondary text-start">
                <i class="bi bi-speedometer2 me-1" aria-hidden="true"></i>Dashboard
            </a>
            <?php if ($isAdmin) : ?>
                <a href="<?= $base ?>/documentation/sections.php" class="btn btn-sm btn-outline-secondary text-start">
                    <i class="bi bi-collection me-1" aria-hidden="true"></i>Sections
                </a>
            <?php endif; ?>
            <?php if ($sidebarCanCreate) : ?>
                <a href="<?= $base ?>/documentation/upload.php" class="btn btn-sm btn-outline-primary text-start">
                    <i class="bi bi-file-earmark-word me-1" aria-hidden="true"></i>Import Word
                </a>
                <a href="<?= $base ?>/documentation/new.php" class="btn btn-sm btn-primary text-start">
                    <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New page
                </a>
            <?php endif; ?>
        </div>

        <?php if ($sidebarBookmarks !== []) : ?>
            <div class="small fw-semibold mb-2">
                <i class="bi bi-bookmark-fill me-1" aria-hidden="true"></i>Your bookmarks
            </div>
            <ul class="list-unstyled small mb-0">
                <?php foreach ($sidebarBookmarks as $sidebarBm) : ?>
                    <li class="mb-1 text-truncate">
                        <?php if ($sidebarBm['exists']) : ?>
                            <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($sidebarBm['doc_path']) ?>">
                                <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><?= htmlspecialchars($sidebarBm['title']) ?>
                            </a>
                        <?php else : ?>
                            <span class="text-body-secondary">
                                <i class="bi bi-file-earmark-x me-1" aria-hidden="true"></i><?= htmlspecialchars($sidebarBm['title']) ?>
                            </span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</aside>
<?php include __DIR__ . '/_sidebar_toggle.php'; ?>
