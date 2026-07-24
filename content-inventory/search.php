<?php

/**
 * Content Inventory — Content Search (#307 Phase 2)
 *
 * Full-text search over the indexed content of production files (FTS5 with
 * ranked snippets) plus a case-sensitive exact-match mode. Super-only while
 * the index beds in.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/content_inventory_service.php';
require_once __DIR__ . '/../includes/content_index_service.php';

requireAuth(true);

$base = APP_BASE_PATH;
$liDb = getContentInventoryDb();

// ----- Filter parameters -----
$query = trim($_GET['q'] ?? '');
$mode = ($_GET['mode'] ?? 'fts') === 'exact' ? 'exact' : 'fts';
$source = trim($_GET['source'] ?? '');
if ($source !== '' && getContentInventorySource($source) === null) {
    $source = '';
}
$extension = trim($_GET['extension'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;

$stats = contentIndexStats($liDb, $source);

$result = ['total' => 0, 'rows' => [], 'error' => null];
if ($query !== '' && $stats['indexed_files'] > 0) {
    $result = contentIndexSearch($liDb, [
        'query'     => $query,
        'mode'      => $mode,
        'source'    => $source,
        'extension' => $extension,
        'page'      => $page,
        'per_page'  => $perPage,
    ]);
}
$totalResults = $result['total'];
$totalPages = max(1, (int)ceil($totalResults / $perPage));

// Indexed extensions for the filter dropdown (from what is actually indexed).
$extRows = $liDb->query(
    "SELECT DISTINCT lower(f.extension) AS ext
     FROM file_contents fc JOIN files f ON f.id = fc.file_id
     WHERE f.extension != '' ORDER BY ext"
)->fetchAll(PDO::FETCH_COLUMN);

/**
 * Render a search context/snippet safely: escape everything, then re-apply
 * the FTS [MARK] tokens (or exact-mode needle) as <mark>.
 */
function contentSearchRenderSnippet(string $context, string $mode, string $needle): string
{
    $safe = htmlspecialchars($context);
    if ($mode === 'fts') {
        return str_replace(
            [htmlspecialchars('[MARK]'), htmlspecialchars('[/MARK]')],
            ['<mark>', '</mark>'],
            $safe
        );
    }
    $safeNeedle = htmlspecialchars($needle);
    return $safeNeedle === '' ? $safe : str_replace($safeNeedle, '<mark>' . $safeNeedle . '</mark>', $safe);
}

/** Query string for pagination links (everything except page). */
function contentSearchQueryString(): string
{
    $params = $_GET;
    unset($params['page']);
    return http_build_query($params);
}

$page_title = 'Search Content — Content Inventory';
include __DIR__ . '/../includes/header.php';
?>

<style>
.collapse-horizontal { transition: none !important; }
#mainContent { transition: none !important; }
@media (max-width: 768px) {
    #filterSidebar { position: fixed; top: 0; left: 0; height: 100vh; z-index: 1050; width: 300px !important; }
    #mainContent { margin-left: 0 !important; width: 100% !important; }
}
.search-snippet { max-width: 44rem; }
</style>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4 collapse collapse-horizontal show" id="filterSidebar" style="min-height: 100vh;">

            <?php $activePage = 'search';
            include __DIR__ . '/includes/sidebar_nav.php'; ?>

            <h2 class="h5 mb-3">Search</h2>
            <form method="get">
                <?php if ($source !== '') : ?>
                    <input type="hidden" name="source" value="<?= htmlspecialchars($source) ?>">
                <?php endif; ?>
                <div class="mb-3">
                    <label for="q" class="form-label fw-semibold">Search for</label>
                    <input type="search" class="form-control" id="q" name="q"
                           value="<?= htmlspecialchars($query) ?>" placeholder="Words or phrase…" autofocus>
                    <div class="form-text">Word search matches stems (learn / learned / learning). Add <code>*</code> for prefixes.</div>
                </div>

                <div class="mb-3">
                    <label for="mode" class="form-label fw-semibold">Mode</label>
                    <select class="form-select" id="mode" name="mode">
                        <option value="fts" <?= $mode === 'fts' ? 'selected' : '' ?>>Word search (ranked)</option>
                        <option value="exact" <?= $mode === 'exact' ? 'selected' : '' ?>>Exact text (case-sensitive)</option>
                    </select>
                </div>

                <div class="mb-3">
                    <label for="extension" class="form-label fw-semibold">File type</label>
                    <select class="form-select" id="extension" name="extension">
                        <option value="">All indexed types</option>
                        <?php foreach ($extRows as $ext) : ?>
                        <option value="<?= htmlspecialchars((string)$ext) ?>" <?= $extension === $ext ? 'selected' : '' ?>><?= htmlspecialchars((string)$ext) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <button type="submit" class="btn btn-primary w-100 mb-2">Search</button>
                <a href="<?= $base ?>/content-inventory/search.php<?= $source !== '' ? '?source=' . urlencode($source) : '' ?>" class="btn btn-secondary w-100">Clear</a>
            </form>
        </div>

        <!-- Main Content -->
        <div class="col p-4" id="mainContent">
            <div class="bg-body-secondary-subtle p-4 rounded-top mb-0">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <div class="d-flex align-items-center">
                        <button class="btn btn-outline-secondary me-3" type="button"
                                data-bs-toggle="collapse" data-bs-target="#filterSidebar"
                                aria-expanded="true" aria-controls="filterSidebar"
                                aria-label="Toggle sidebar">
                            <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                        </button>
                        <div>
                            <nav aria-label="Breadcrumb">
                                <ol class="breadcrumb mb-1">
                                    <li class="breadcrumb-item"><a href="<?= $base ?>/content-inventory/<?= $source !== '' ? '?source=' . urlencode($source) : '' ?>">Inventory</a></li>
                                    <li class="breadcrumb-item active" aria-current="page">Search content</li>
                                </ol>
                            </nav>
                            <h1 class="mb-2">Search Content</h1>
                            <p class="text-body-secondary mb-0">
                                <?= number_format($stats['indexed_files']) ?> file<?= $stats['indexed_files'] !== 1 ? 's' : '' ?> indexed
                                &middot; <?= formatSizeHuman($stats['content_bytes']) ?> of text
                                <?php if ($query !== '') : ?>
                                    &middot; <?= number_format($totalResults) ?> result<?= $totalResults !== 1 ? 's' : '' ?>
                                <?php endif; ?>
                            </p>
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <a href="<?= $base ?>/content-inventory/links.php<?= $source !== '' ? '?source=' . urlencode($source) : '' ?>" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-link-45deg me-1" aria-hidden="true"></i> Link reports
                        </a>
                    </div>
                </div>
            </div>

            <?php if ($stats['indexed_files'] === 0) : ?>
                <div class="alert alert-info mt-3">
                    <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
                    The content index is empty<?= $source !== '' ? ' for this source' : '' ?>.
                    It fills automatically once the <code>content_index</code> scheduled task runs after a completed scan
                    (manual backfill: <code>php tools/content-index.php --loop</code>).
                </div>
            <?php elseif ($result['error'] !== null) : ?>
                <div class="alert alert-warning mt-3">Search failed: <?= htmlspecialchars($result['error']) ?></div>
            <?php elseif ($query === '') : ?>
                <div class="card mt-3">
                    <div class="card-body text-center text-body-secondary py-5">
                        <i class="bi bi-search fs-1 d-block mb-3" aria-hidden="true"></i>
                        <p class="mb-1">Search the full text of every indexed file across the production content folders.</p>
                        <p class="mb-0">HTML, CSS, XML, JSON, TXT and CSV content is searchable; JS files are indexed for links only.</p>
                    </div>
                </div>
            <?php elseif (empty($result['rows'])) : ?>
                <div class="card mt-3">
                    <div class="card-body text-center text-body-secondary py-5">
                        <i class="bi bi-search fs-1 d-block mb-3" aria-hidden="true"></i>
                        <p class="mb-0">No indexed content matches <strong><?= htmlspecialchars($query) ?></strong>.</p>
                    </div>
                </div>
            <?php else : ?>
                <div class="card mt-3">
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="ps-3">File</th>
                                        <th>Match</th>
                                        <th class="text-end">Size</th>
                                        <th>Modified</th>
                                        <th>Source</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($result['rows'] as $row) :
                                        $rowSrcCfg = getContentInventorySource($row['source'] ?? 'learning') ?? [];
                                        $liveUrl = fileToUrl((string)$row['full_path'], $rowSrcCfg['scan_root'] ?? '', $rowSrcCfg['base_url'] ?? '');
                                        ?>
                                    <tr>
                                        <td class="ps-3">
                                            <div class="fw-semibold">
                                                <?php if ($liveUrl !== '#') : ?>
                                                    <a href="<?= htmlspecialchars($liveUrl) ?>" target="_blank" rel="noopener"><?= htmlspecialchars((string)$row['name']) ?></a>
                                                <?php else : ?>
                                                    <?= htmlspecialchars((string)$row['name']) ?>
                                                <?php endif; ?>
                                            </div>
                                            <div class="small text-body-secondary text-break">
                                                <a class="text-reset" href="<?= $base ?>/content-inventory/files.php?dir=<?= urlencode((string)$row['directory']) ?>&amp;dir_exact=1"><?= htmlspecialchars((string)$row['directory']) ?></a>
                                            </div>
                                        </td>
                                        <td class="search-snippet small"><?= contentSearchRenderSnippet((string)($row['context'] ?? ''), $mode, $query) ?></td>
                                        <td class="text-end text-nowrap"><?= formatSizeHuman((int)$row['size_bytes']) ?></td>
                                        <td class="text-nowrap"><?= htmlspecialchars(substr((string)$row['modified_at'], 0, 10)) ?></td>
                                        <td><span class="badge bg-secondary-subtle text-body-emphasis"><?= htmlspecialchars((string)$row['source']) ?></span></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <?php if ($totalPages > 1) : ?>
                <nav aria-label="Search results pages" class="mt-3">
                    <ul class="pagination">
                        <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                            <a class="page-link" href="?<?= contentSearchQueryString() ?>&amp;page=<?= $page - 1 ?>">Previous</a>
                        </li>
                        <li class="page-item disabled"><span class="page-link">Page <?= $page ?> of <?= number_format($totalPages) ?></span></li>
                        <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                            <a class="page-link" href="?<?= contentSearchQueryString() ?>&amp;page=<?= $page + 1 ?>">Next</a>
                        </li>
                    </ul>
                </nav>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
