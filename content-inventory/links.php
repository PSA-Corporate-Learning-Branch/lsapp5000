<?php

/**
 * Content Inventory — Link Reports (#307 Phase 2)
 *
 * Reports over the extracted link graph: broken internal links (grouped by
 * target and drillable to occurrences), external domains, and a "who links
 * to this URL?" lookup. Super-only while the index beds in.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/content_inventory_service.php';
require_once __DIR__ . '/../includes/content_index_service.php';
require_once __DIR__ . '/../includes/link_search_service.php';

requireAuth(true);

$base = APP_BASE_PATH;
$liDb = getContentInventoryDb();

// ----- Parameters -----
$view = $_GET['view'] ?? 'urls';
if ($view === 'targets') {
    $view = 'urls'; // legacy links
}
if (!in_array($view, ['urls', 'files', 'occurrences', 'domains', 'lookup'], true)) {
    $view = 'urls';
}
$source = trim($_GET['source'] ?? '');
if ($source !== '' && getContentInventorySource($source) === null) {
    $source = '';
}
$target = trim($_GET['target'] ?? '');
$lookupUrl = trim($_GET['url'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;

$stats = contentIndexStats($liDb, $source);

$viewLabels = [
    'urls'        => 'Dead URLs',
    'files'       => 'Missing files',
    'occurrences' => 'Broken link occurrences',
    'domains'     => 'External domains',
    'lookup'      => 'URL lookup',
];
$viewHints = [
    'urls'  => 'Links written as addresses — absolute or root-relative URLs — whose target no longer exists on our sites.',
    'files' => 'Document-relative references inside content packages whose target file is missing (package integrity).',
];

// ----- Per-view data -----
$targetsResult = ['total' => 0, 'rows' => []];
$occurrencesResult = ['total' => 0, 'rows' => []];
$domains = [];
$lookupResult = null;
$repoLookup = ['total' => 0, 'rows' => []];
$totalPages = 1;

// The lookup view works even with an empty filesystem index — the repo
// plane is independent (#307 Phase 4).
if ($stats['indexed_files'] > 0 || $view === 'lookup') {
    if ($view === 'urls' || $view === 'files') {
        $targetsResult = contentIndexBrokenLinkTargets($liDb, $source, $perPage, ($page - 1) * $perPage, $view);
        $totalPages = max(1, (int)ceil($targetsResult['total'] / $perPage));
    } elseif ($view === 'occurrences') {
        $kind = in_array($_GET['kind'] ?? '', ['urls', 'files'], true) ? $_GET['kind'] : 'all';
        $drilled = $target !== '' || trim($_GET['rpath'] ?? '') !== '';
        $occurrencesResult = contentIndexBrokenLinks($liDb, [
            'source' => $source, 'target' => $target,
            'resolved_source' => trim($_GET['rsrc'] ?? ''), 'resolved_path' => trim($_GET['rpath'] ?? ''),
            'kind' => $drilled ? 'all' : $kind,
            'page' => $page, 'per_page' => $perPage,
        ]);
        $totalPages = max(1, (int)ceil($occurrencesResult['total'] / $perPage));
    } elseif ($view === 'domains') {
        $domains = contentIndexExternalDomains($liDb, $source);
    } elseif ($view === 'lookup' && $lookupUrl !== '') {
        $sourcesRegistry = [];
        foreach (getContentInventorySourceKeys() as $key) {
            $cfg = getContentInventorySource($key);
            if (($cfg['base_url'] ?? '') !== '') {
                $sourcesRegistry[$key] = ['scan_root' => (string)($cfg['scan_root'] ?? ''), 'base_url' => $cfg['base_url']];
            }
        }
        // Unified (#307 Phase 4): filesystem occurrences by resolution, PLUS
        // course-repo occurrences by normalized-spelling match — one answer
        // across both planes.
        $unified = linkSearchLookup($db, $liDb, $lookupUrl, $sourcesRegistry, [
            'fs_page' => $page, 'repo_page' => max(1, (int)($_GET['rpage'] ?? 1)), 'per_page' => $perPage,
        ]);
        $lookupResult = $unified['fs'];
        $repoLookup = $unified['repos'];
        $totalPages = max(1, (int)ceil($lookupResult['total'] / $perPage));
    }
}

/** Query string for pagination links (everything except the page params). */
function contentLinksQueryString(): string
{
    $params = $_GET;
    unset($params['page'], $params['rpage']);
    return http_build_query($params);
}

/**
 * Occurrence-table rows shared by the occurrences and lookup views.
 *
 * @param list<array<string,mixed>> $rows
 */
function contentLinksRenderOccurrenceRows(array $rows, string $base): void
{
    foreach ($rows as $row) {
        $rowSrcCfg = getContentInventorySource((string)($row['source'] ?? 'learning')) ?? [];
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
            <td class="text-break"><code><?= htmlspecialchars((string)$row['raw_target']) ?></code></td>
            <td class="text-nowrap"><?= htmlspecialchars((string)($row['context'] ?? $row['link_type'])) ?></td>
            <td class="text-end text-nowrap">line <?= (int)$row['line_number'] ?></td>
            <td><span class="badge bg-secondary-subtle text-body-emphasis"><?= htmlspecialchars((string)$row['source']) ?></span></td>
        </tr>
        <?php
    }
}

$page_title = $viewLabels[$view] . ' — Content Inventory';
include __DIR__ . '/../includes/header.php';
?>

<style>
.collapse-horizontal { transition: none !important; }
#mainContent { transition: none !important; }
@media (max-width: 768px) {
    #filterSidebar { position: fixed; top: 0; left: 0; height: 100vh; z-index: 1050; width: 300px !important; }
    #mainContent { margin-left: 0 !important; width: 100% !important; }
}
</style>

<div class="container-fluid">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 bg-body-tertiary border-end p-4 collapse collapse-horizontal show" id="filterSidebar" style="min-height: 100vh;">

            <?php $activePage = 'links';
            include __DIR__ . '/includes/sidebar_nav.php'; ?>

            <h2 class="h5 mb-3">Report</h2>
            <div class="list-group mb-4">
                <?php
                $sourceQsAmp = $source !== '' ? '&amp;source=' . urlencode($source) : '';
                foreach (['urls', 'files', 'occurrences', 'domains', 'lookup'] as $v) : ?>
                <a href="<?= $base ?>/content-inventory/links.php?view=<?= $v ?><?= $sourceQsAmp ?>"
                   class="list-group-item list-group-item-action <?= $view === $v ? 'active' : '' ?>">
                    <?= htmlspecialchars($viewLabels[$v]) ?>
                </a>
                <?php endforeach; ?>
            </div>

            <?php if ($view === 'lookup') : ?>
            <h2 class="h5 mb-3">Look up a URL</h2>
            <form method="get">
                <input type="hidden" name="view" value="lookup">
                <?php if ($source !== '') : ?>
                    <input type="hidden" name="source" value="<?= htmlspecialchars($source) ?>">
                <?php endif; ?>
                <div class="mb-3">
                    <label for="url" class="form-label fw-semibold">URL or path</label>
                    <input type="text" class="form-control" id="url" name="url"
                           value="<?= htmlspecialchars($lookupUrl) ?>"
                           placeholder="https://… or fin/course/index.html">
                    <div class="form-text">Finds every reference across production content AND course repos — any spelling (relative, absolute, default document).</div>
                </div>
                <button type="submit" class="btn btn-primary w-100">Find links</button>
            </form>
            <?php endif; ?>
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
                                    <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($viewLabels[$view]) ?></li>
                                </ol>
                            </nav>
                            <h1 class="mb-2"><?= htmlspecialchars($viewLabels[$view]) ?></h1>
                            <p class="text-body-secondary mb-0">
                                <?= number_format($stats['links']) ?> links extracted
                                &middot; <?= number_format($stats['broken_urls']) ?> dead URLs
                                &middot; <?= number_format($stats['broken_files']) ?> missing files
                                &middot; <?= number_format($stats['external']) ?> external
                            </p>
                            <?php if (isset($viewHints[$view])) : ?>
                            <p class="text-body-secondary small mb-0 mt-1"><?= htmlspecialchars($viewHints[$view]) ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <a href="<?= $base ?>/content-inventory/search.php<?= $source !== '' ? '?source=' . urlencode($source) : '' ?>" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-search me-1" aria-hidden="true"></i> Search content
                        </a>
                    </div>
                </div>
            </div>

            <?php if ($stats['indexed_files'] === 0 && $view !== 'lookup') : ?>
                <div class="alert alert-info mt-3">
                    <i class="bi bi-info-circle me-1" aria-hidden="true"></i>
                    The content index is empty<?= $source !== '' ? ' for this source' : '' ?> — link reports appear once
                    the <code>content_index</code> scheduled task has run after a completed scan.
                </div>

            <?php elseif ($view === 'urls' || $view === 'files') : ?>
                <div class="card mt-3">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span><?= number_format($targetsResult['total']) ?> <?= $view === 'urls' ? 'dead URL' : 'missing target' ?><?= $targetsResult['total'] !== 1 ? 's' : '' ?>, most-referenced first</span>
                    </div>
                    <div class="card-body p-0">
                        <?php if (empty($targetsResult['rows'])) : ?>
                            <div class="text-center text-body-secondary py-5">
                                <i class="bi bi-check2-circle fs-1 d-block mb-3" aria-hidden="true"></i>
                                <p class="mb-0">No <?= $view === 'urls' ? 'dead URLs' : 'missing in-package files' ?><?= $source !== '' ? ' in this source' : '' ?>.</p>
                            </div>
                        <?php else : ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="ps-3"><?= $view === 'urls' ? 'Dead URL' : 'Missing target' ?></th>
                                        <th class="text-end">Occurrences</th>
                                        <th class="text-end">In files</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($targetsResult['rows'] as $row) :
                                        // Drill by canonical identity when resolved (collapses
                                        // spellings); by normalized spelling otherwise.
                                        $drill = $row['resolved_path'] !== null
                                            ? 'rsrc=' . urlencode((string)$row['resolved_source']) . '&amp;rpath=' . urlencode((string)$row['resolved_path'])
                                            : 'target=' . urlencode($row['normalized_target']);
                                        ?>
                                    <tr>
                                        <td class="ps-3 text-break">
                                            <?php if ($row['resolved_path'] !== null) : ?>
                                                <code><?= htmlspecialchars((string)$row['resolved_path']) ?></code>
                                                <span class="badge bg-secondary-subtle text-body-emphasis ms-1"><?= htmlspecialchars((string)$row['resolved_source']) ?></span>
                                            <?php else : ?>
                                                <code><?= htmlspecialchars($row['normalized_target']) ?></code>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end"><?= number_format($row['occurrences']) ?></td>
                                        <td class="text-end"><?= number_format($row['files']) ?></td>
                                        <td class="text-end pe-3">
                                            <a class="btn btn-sm btn-outline-secondary"
                                               href="<?= $base ?>/content-inventory/links.php?view=occurrences&amp;<?= $drill ?><?= $sourceQsAmp ?>">
                                                Where?
                                            </a>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

            <?php elseif ($view === 'occurrences') : ?>
                <div class="card mt-3">
                    <div class="card-header">
                        <?= number_format($occurrencesResult['total']) ?> occurrence<?= $occurrencesResult['total'] !== 1 ? 's' : '' ?>
                        <?php if (trim($_GET['rpath'] ?? '') !== '') : ?>
                            of <code><?= htmlspecialchars(trim($_GET['rpath'])) ?></code>
                            <span class="badge bg-secondary-subtle text-body-emphasis"><?= htmlspecialchars(trim($_GET['rsrc'] ?? '')) ?></span>
                            <a class="ms-2 small" href="<?= $base ?>/content-inventory/links.php?view=occurrences<?= $sourceQsAmp ?>">show all</a>
                        <?php elseif ($target !== '') : ?>
                            of <code><?= htmlspecialchars($target) ?></code>
                            <a class="ms-2 small" href="<?= $base ?>/content-inventory/links.php?view=occurrences<?= $sourceQsAmp ?>">show all</a>
                        <?php endif; ?>
                    </div>
                    <div class="card-body p-0">
                        <?php if (empty($occurrencesResult['rows'])) : ?>
                            <div class="text-center text-body-secondary py-5">
                                <i class="bi bi-check2-circle fs-1 d-block mb-3" aria-hidden="true"></i>
                                <p class="mb-0">No broken link occurrences match.</p>
                            </div>
                        <?php else : ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="ps-3">In file</th>
                                        <th>Link as written</th>
                                        <th>Context</th>
                                        <th class="text-end">Where</th>
                                        <th>Source</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php contentLinksRenderOccurrenceRows($occurrencesResult['rows'], $base); ?>
                                </tbody>
                            </table>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

            <?php elseif ($view === 'domains') : ?>
                <div class="card mt-3">
                    <div class="card-header"><?= number_format(count($domains)) ?> external host<?= count($domains) !== 1 ? 's' : '' ?> linked</div>
                    <div class="card-body p-0">
                        <?php if (empty($domains)) : ?>
                            <div class="text-center text-body-secondary py-5">
                                <i class="bi bi-globe fs-1 d-block mb-3" aria-hidden="true"></i>
                                <p class="mb-0">No external links recorded<?= $source !== '' ? ' in this source' : '' ?>.</p>
                            </div>
                        <?php else : ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="ps-3">Host</th>
                                        <th class="text-end">Links</th>
                                        <th class="text-end">Distinct URLs</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($domains as $d) : ?>
                                    <tr>
                                        <td class="ps-3"><code><?= htmlspecialchars($d['host']) ?></code></td>
                                        <td class="text-end"><?= number_format($d['links']) ?></td>
                                        <td class="text-end"><?= number_format($d['targets']) ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

            <?php elseif ($view === 'lookup') : ?>
                <?php if ($lookupUrl === '') : ?>
                    <div class="card mt-3">
                        <div class="card-body text-center text-body-secondary py-5">
                            <i class="bi bi-link-45deg fs-1 d-block mb-3" aria-hidden="true"></i>
                            <p class="mb-0">Paste a URL or path in the sidebar to find every file that links to it.</p>
                        </div>
                    </div>
                <?php else : ?>
                    <?php if ($lookupResult['kind'] === 'internal' && $lookupResult['file'] !== null) : ?>
                        <div class="alert alert-success mt-3 mb-0">
                            <i class="bi bi-file-earmark-check me-1" aria-hidden="true"></i>
                            Resolves to inventory file <code><?= htmlspecialchars((string)$lookupResult['file']['full_path']) ?></code>
                            — inbound links found via resolution, so every spelling is included.
                        </div>
                    <?php elseif ($lookupResult['kind'] === 'missing') : ?>
                        <div class="alert alert-warning mt-3 mb-0">
                            <i class="bi bi-file-earmark-x me-1" aria-hidden="true"></i>
                            This location is inside the inventory but <strong>no such file exists</strong>
                            (<code><?= htmlspecialchars((string)($lookupResult['resolved_source'] ?? '')) ?>: <?= htmlspecialchars((string)($lookupResult['resolved_path'] ?? '')) ?></code>)
                            — showing everything that links to the dead location, any spelling.
                        </div>
                    <?php elseif ($lookupResult['kind'] === 'external') : ?>
                        <div class="alert alert-secondary mt-3 mb-0">
                            <i class="bi bi-globe me-1" aria-hidden="true"></i>
                            Not an inventory file — matching on the link target as written (normalized).
                        </div>
                    <?php endif; ?>

                    <div class="card mt-3">
                        <div class="card-header"><?= number_format($lookupResult['total']) ?> inbound link<?= $lookupResult['total'] !== 1 ? 's' : '' ?> in production content</div>
                        <div class="card-body p-0">
                            <?php if (empty($lookupResult['rows'])) : ?>
                                <div class="text-center text-body-secondary py-5">
                                    <i class="bi bi-link-45deg fs-1 d-block mb-3" aria-hidden="true"></i>
                                    <p class="mb-0">Nothing links to <strong><?= htmlspecialchars($lookupUrl) ?></strong> in the indexed production content.</p>
                                </div>
                            <?php else : ?>
                            <div class="table-responsive">
                                <table class="table table-sm table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th class="ps-3">In file</th>
                                            <th>Link as written</th>
                                            <th>Context</th>
                                            <th class="text-end">Where</th>
                                            <th>Source</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php contentLinksRenderOccurrenceRows($lookupResult['rows'], $base); ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Course repos (#307 Phase 4: unified across both planes) -->
                    <div class="card mt-3">
                        <div class="card-header"><?= number_format($repoLookup['total']) ?> inbound link<?= $repoLookup['total'] !== 1 ? 's' : '' ?> in course repos</div>
                        <div class="card-body p-0">
                            <?php if (empty($repoLookup['rows'])) : ?>
                                <div class="text-center text-body-secondary py-4">
                                    <p class="mb-0 small">No course repos link to this URL<span class="text-body-tertiary"> — the repo index covers course-attached and <code>lsapp-index</code>-tagged repos.</span></p>
                                </div>
                            <?php else : ?>
                            <div class="table-responsive">
                                <table class="table table-sm table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th class="ps-3">Repo</th>
                                            <th>File</th>
                                            <th>Link as written</th>
                                            <th>Context</th>
                                            <th class="text-end">Where</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($repoLookup['rows'] as $row) : ?>
                                        <tr>
                                            <td class="ps-3"><span class="badge bg-secondary-subtle text-body-emphasis"><?= htmlspecialchars((string)$row['full_name']) ?></span></td>
                                            <td class="text-break">
                                                <a href="<?= htmlspecialchars(linkSearchRepoBlobUrl($row)) ?>" target="_blank" rel="noopener"><?= htmlspecialchars((string)$row['path']) ?></a>
                                            </td>
                                            <td class="text-break"><code><?= htmlspecialchars((string)$row['raw_target']) ?></code></td>
                                            <td class="text-nowrap"><?= htmlspecialchars((string)($row['context'] ?? $row['link_type'])) ?></td>
                                            <td class="text-end text-nowrap">line <?= (int)$row['line_number'] ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                                <?php if ($repoLookup['total'] > count($repoLookup['rows'])) : ?>
                            <div class="p-2 small text-body-secondary border-top">
                                Showing <?= count($repoLookup['rows']) ?> of <?= number_format($repoLookup['total']) ?> —
                                <a href="?<?= contentLinksQueryString() ?>&amp;rpage=<?= max(1, (int)($_GET['rpage'] ?? 1)) + 1 ?>">next page of repo results</a>
                            </div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($stats['indexed_files'] > 0 && $totalPages > 1 && in_array($view, ['urls', 'files', 'occurrences', 'lookup'], true)) : ?>
            <nav aria-label="Report pages" class="mt-3">
                <ul class="pagination">
                    <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                        <a class="page-link" href="?<?= contentLinksQueryString() ?>&amp;page=<?= $page - 1 ?>">Previous</a>
                    </li>
                    <li class="page-item disabled"><span class="page-link">Page <?= $page ?> of <?= number_format($totalPages) ?></span></li>
                    <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                        <a class="page-link" href="?<?= contentLinksQueryString() ?>&amp;page=<?= $page + 1 ?>">Next</a>
                    </li>
                </ul>
            </nav>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
