<?php

/**
 * Dashboard widget: doc-bookmarks — the current user's bookmarked documentation
 * pages (#326). Shares listDocumentationBookmarks() with the profile card, so
 * the two never drift.
 */

require_once __DIR__ . '/../documentation_bookmark_service.php';

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{base: string, bookmarks: list<array{doc_path:string,title:string,directory:string,created_at:string,exists:bool}>}
 */
function dashboardLoadDocBookmarks(PDO $db, array $ctx): array
{
    $idir = (string)($ctx['user']['idir'] ?? '');
    return [
        'base'      => $ctx['base'],
        'bookmarks' => $idir !== '' ? listDocumentationBookmarks($db, $idir) : [],
    ];
}

/**
 * @param array{base: string, bookmarks: list<array<string, mixed>>} $data
 * @param array<string, mixed> $ctx
 */
function dashboardRenderDocBookmarks(array $data, array $ctx): void
{
    $base = $data['base'];
    $bookmarks = $data['bookmarks'];
    ?>
    <div class="card h-100">
        <div class="card-header">
            <i class="bi bi-bookmark-fill me-1" aria-hidden="true"></i>Bookmarked docs
        </div>
        <?php if (empty($bookmarks)) : ?>
            <div class="card-body text-body-secondary small">
                No bookmarks yet. Open a documentation page and choose
                <strong>Bookmark</strong> to pin it here.
            </div>
        <?php else : ?>
            <ul class="list-group list-group-flush">
                <?php foreach ($bookmarks as $bookmark) : ?>
                    <li class="list-group-item">
                        <?php if ($bookmark['exists']) : ?>
                            <a href="<?= htmlspecialchars($base) ?>/documentation/github-doc.php?path=<?= urlencode($bookmark['doc_path']) ?>">
                                <i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i><?= htmlspecialchars($bookmark['title']) ?>
                            </a>
                        <?php else : ?>
                            <span class="text-body-secondary">
                                <i class="bi bi-file-earmark-x me-1" aria-hidden="true"></i><?= htmlspecialchars($bookmark['title']) ?>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle ms-1">unavailable</span>
                            </span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
    <?php
}
