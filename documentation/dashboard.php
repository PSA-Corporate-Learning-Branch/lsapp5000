<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/documentation_dashboard_service.php';

requireAuth();

$base = APP_BASE_PATH;

// Progressive disclosure (#357): one section at a time. $stats is cheap and feeds
// both the Overview tiles and the nav badges, so it always loads; everything else
// is scoped to the active section by documentationDashboardLoadSection().
$sections = documentationDashboardSections();
$activeSection = (string)($_GET['section'] ?? 'overview');
if (!isset($sections[$activeSection])) {
    $activeSection = 'overview';
}
$stats = documentationDashboardStats($db);
$data = documentationDashboardLoadSection($db, $activeSection);

$docLink = static function (string $path) use ($base): string {
    return $base . '/documentation/github-doc.php?path=' . urlencode($path);
};
$fmtDate = static function (string $ts): string {
    $t = strtotime($ts);
    return $t ? date('M j, Y', $t) : $ts;
};
$sectionUrl = static function (string $key) use ($base): string {
    return $base . '/documentation/dashboard.php' . ($key === 'overview' ? '' : '?section=' . $key);
};

// Only the Unowned worklist carries a nav badge, and it comes from $stats — no
// extra query just to decorate the nav.
$navBadges = ['ownership' => (int)$stats['unowned']];

/**
 * The section nav. Rendered in the sidebar on a full load, and again as an
 * out-of-band swap on an htmx section change so the active highlight stays right.
 */
$renderNav = static function (bool $oob) use ($sections, $activeSection, $sectionUrl, $navBadges): void {
    ?>
    <div class="list-group mb-4" id="dashSectionNav"<?= $oob ? ' hx-swap-oob="true"' : '' ?>>
        <?php foreach ($sections as $key => $section) :
            $isActive = $key === $activeSection;
            $url = $sectionUrl($key);
            ?>
            <a href="<?= htmlspecialchars($url) ?>"
               hx-get="<?= htmlspecialchars($url) ?>" hx-target="#dashboard-main" hx-swap="outerHTML" hx-push-url="true"
               class="list-group-item list-group-item-action d-flex justify-content-between align-items-center <?= $isActive ? 'active' : '' ?>"
               <?= $isActive ? 'aria-current="page"' : '' ?>>
                <span><i class="bi <?= htmlspecialchars($section['icon']) ?> me-2" aria-hidden="true"></i><?= htmlspecialchars($section['label']) ?></span>
                <?php if (($navBadges[$key] ?? 0) > 0) : ?>
                    <span class="badge <?= $isActive ? 'bg-light text-primary' : 'bg-warning-subtle text-warning-emphasis' ?> rounded-pill"><?= (int)$navBadges[$key] ?></span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </div>
    <?php
};

/**
 * The swapped main panel: the active section's description and content. The
 * heading and sidebar toggle live outside this element (in the page shell) so they
 * are never replaced by an htmx swap and keep their behaviour.
 */
$renderMain = static function () use ($sections, $activeSection, $stats, $data, $base, $docLink, $fmtDate): void {
    ?>
    <div id="dashboard-main">
        <p class="text-body-secondary mb-4"><?= htmlspecialchars($sections[$activeSection]['description']) ?></p>

        <?php if ($activeSection === 'overview') : ?>
            <div class="row g-3 mb-4">
                <?php
                $tiles = [
                    ['label' => 'Pages',               'value' => $stats['total'],           'icon' => 'bi-file-earmark-text'],
                    ['label' => 'Folders',             'value' => $stats['folders'],         'icon' => 'bi-folder'],
                    ['label' => 'Owned',               'value' => $stats['owned'],           'icon' => 'bi-person-check'],
                    ['label' => 'Unowned',             'value' => $stats['unowned'],         'icon' => 'bi-person-dash'],
                    ['label' => 'Bookmarks',           'value' => $stats['bookmarks'],       'icon' => 'bi-bookmark'],
                    ['label' => 'Linked to functions', 'value' => $stats['function_linked'], 'icon' => 'bi-diagram-3'],
                    ['label' => 'Archived',            'value' => $stats['archived'],        'icon' => 'bi-archive'],
                ];
                foreach ($tiles as $tile) : ?>
                    <div class="col-6 col-md-3 col-xl">
                        <div class="card h-100 text-center">
                            <div class="card-body py-3">
                                <i class="bi <?= $tile['icon'] ?> fs-4 text-body-secondary" aria-hidden="true"></i>
                                <div class="fs-3 fw-semibold"><?= (int)$tile['value'] ?></div>
                                <div class="small text-body-secondary"><?= htmlspecialchars($tile['label']) ?></div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="card">
                <div class="card-header"><i class="bi bi-folder2-open me-1" aria-hidden="true"></i>Pages by folder</div>
                <?php $byFolder = (array)($data['byFolder'] ?? []); ?>
                <?php if ($byFolder === []) : ?>
                    <div class="card-body text-body-secondary small">No pages yet.</div>
                <?php else : ?>
                    <ul class="list-group list-group-flush" style="max-height: 24rem; overflow-y: auto;">
                        <?php foreach ($byFolder as $row) : ?>
                            <li class="list-group-item d-flex justify-content-between gap-2">
                                <a href="<?= $base ?>/documentation/?dir=<?= urlencode($row['directory']) ?>" class="text-truncate"><code><?= htmlspecialchars($row['directory']) ?></code></a>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= (int)$row['count'] ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>

        <?php elseif ($activeSection === 'ownership') : ?>
            <div class="row g-4">
                <div class="col-lg-6">
                    <div class="card h-100">
                        <div class="card-header"><i class="bi bi-trophy me-1" aria-hidden="true"></i>Owners</div>
                        <?php $owners = (array)($data['owners'] ?? []); ?>
                        <?php if ($owners === []) : ?>
                            <div class="card-body text-body-secondary small">No owners yet.</div>
                        <?php else : ?>
                            <ul class="list-group list-group-flush">
                                <?php foreach ($owners as $row) : ?>
                                    <li class="list-group-item d-flex justify-content-between gap-2">
                                        <a href="<?= $base ?>/person.php?id=<?= urlencode($row['idir']) ?>"><?= htmlspecialchars($row['name']) ?></a>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= (int)$row['count'] ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="card h-100">
                        <div class="card-header"><i class="bi bi-person-check me-1" aria-hidden="true"></i>Recent ownership claims</div>
                        <?php $claims = (array)($data['claims'] ?? []); ?>
                        <?php if ($claims === []) : ?>
                            <div class="card-body text-body-secondary small">No pages have been claimed yet.</div>
                        <?php else : ?>
                            <ul class="list-group list-group-flush">
                                <?php foreach ($claims as $row) : ?>
                                    <li class="list-group-item d-flex justify-content-between gap-2">
                                        <span class="text-truncate">
                                            <a href="<?= $docLink($row['doc_path']) ?>"><?= htmlspecialchars($row['title']) ?></a>
                                            <span class="text-body-secondary">— <a href="<?= $base ?>/person.php?id=<?= urlencode($row['owner_idir']) ?>"><?= htmlspecialchars($row['owner_name']) ?></a></span>
                                        </span>
                                        <span class="text-body-secondary text-nowrap small"><?= htmlspecialchars($fmtDate($row['claimed_at'])) ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="col-12">
                    <div class="card">
                        <div class="card-header">
                            <i class="bi bi-person-dash me-1" aria-hidden="true"></i>Unowned pages
                            <?php $unowned = (array)($data['unowned'] ?? []); ?>
                            <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= count($unowned) ?></span>
                        </div>
                        <?php if ($unowned === []) : ?>
                            <div class="card-body text-success-emphasis small">Every active page has an owner.</div>
                        <?php else : ?>
                            <ul class="list-group list-group-flush" style="max-height: 24rem; overflow-y: auto;">
                                <?php foreach ($unowned as $row) : ?>
                                    <li class="list-group-item d-flex justify-content-between gap-2">
                                        <a href="<?= $docLink($row['path']) ?>" class="text-truncate"><?= htmlspecialchars($row['title']) ?></a>
                                        <span class="text-body-secondary text-nowrap small"><?= htmlspecialchars(str_replace('docs/', '', $row['directory'])) ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

        <?php elseif ($activeSection === 'activity') : ?>
            <div class="row g-4">
                <div class="col-lg-6">
                    <div class="card h-100">
                        <div class="card-header"><i class="bi bi-clock-history me-1" aria-hidden="true"></i>Recently updated</div>
                        <?php $recentlyUpdated = (array)($data['recentlyUpdated'] ?? []); ?>
                        <?php if ($recentlyUpdated === []) : ?>
                            <div class="card-body text-body-secondary small">No pages yet.</div>
                        <?php else : ?>
                            <ul class="list-group list-group-flush">
                                <?php foreach ($recentlyUpdated as $row) : ?>
                                    <li class="list-group-item d-flex justify-content-between gap-2">
                                        <a href="<?= $docLink($row['path']) ?>" class="text-truncate"><?= htmlspecialchars($row['title']) ?></a>
                                        <span class="text-body-secondary text-nowrap small"><?= htmlspecialchars($fmtDate($row['synced_at'])) ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="card h-100">
                        <div class="card-header"><i class="bi bi-hourglass-bottom me-1" aria-hidden="true"></i>Longest since updated</div>
                        <?php $stalest = (array)($data['stalest'] ?? []); ?>
                        <?php if ($stalest === []) : ?>
                            <div class="card-body text-body-secondary small">No pages yet.</div>
                        <?php else : ?>
                            <ul class="list-group list-group-flush">
                                <?php foreach ($stalest as $row) : ?>
                                    <li class="list-group-item d-flex justify-content-between gap-2">
                                        <a href="<?= $docLink($row['path']) ?>" class="text-truncate"><?= htmlspecialchars($row['title']) ?></a>
                                        <span class="text-body-secondary text-nowrap small"><?= htmlspecialchars($fmtDate($row['synced_at'])) ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="card h-100">
                        <div class="card-header"><i class="bi bi-bookmark-star me-1" aria-hidden="true"></i>Most bookmarked</div>
                        <?php $mostBookmarked = (array)($data['mostBookmarked'] ?? []); ?>
                        <?php if ($mostBookmarked === []) : ?>
                            <div class="card-body text-body-secondary small">No bookmarks yet.</div>
                        <?php else : ?>
                            <ul class="list-group list-group-flush">
                                <?php foreach ($mostBookmarked as $row) : ?>
                                    <li class="list-group-item d-flex justify-content-between gap-2">
                                        <a href="<?= $docLink($row['doc_path']) ?>" class="text-truncate"><?= htmlspecialchars($row['title']) ?></a>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= (int)$row['count'] ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

        <?php elseif ($activeSection === 'linkages') : ?>
            <div class="row g-4">
                <div class="col-lg-6">
                    <div class="card h-100">
                        <div class="card-header"><i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>Docs by function</div>
                        <?php $docsByFunction = (array)($data['docsByFunction'] ?? []); ?>
                        <?php if ($docsByFunction === []) : ?>
                            <div class="card-body text-body-secondary small">No documentation is linked to a function yet.</div>
                        <?php else : ?>
                            <div class="list-group list-group-flush" style="max-height: 24rem; overflow-y: auto;">
                                <?php $lastCat = null; ?>
                                <?php foreach ($docsByFunction as $fn) : ?>
                                    <?php if ($fn['category'] !== $lastCat) : ?>
                                        <?php $lastCat = $fn['category']; ?>
                                        <div class="list-group-item bg-body-secondary fw-semibold small text-uppercase"><?= htmlspecialchars($fn['category']) ?></div>
                                    <?php endif; ?>
                                    <details class="list-group-item">
                                        <summary style="cursor: pointer;">
                                            <?= htmlspecialchars($fn['name']) ?>
                                            <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= count($fn['docs']) ?></span>
                                        </summary>
                                        <ul class="list-unstyled small mt-1 mb-0 ms-3">
                                            <?php foreach ($fn['docs'] as $doc) : ?>
                                                <li><a href="<?= $docLink($doc['path']) ?>"><?= htmlspecialchars($doc['title']) ?></a></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </details>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="card h-100">
                        <div class="card-header">
                            <i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>Functions without docs
                            <?php $functionsWithoutDocs = (array)($data['functionsWithoutDocs'] ?? []); ?>
                            <?php if ($functionsWithoutDocs !== []) : ?>
                                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle ms-1"><?= count($functionsWithoutDocs) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($functionsWithoutDocs === []) : ?>
                            <div class="card-body text-success-emphasis small">Every function has at least one linked doc.</div>
                        <?php else : ?>
                            <ul class="list-group list-group-flush" style="max-height: 24rem; overflow-y: auto;">
                                <?php foreach ($functionsWithoutDocs as $fn) : ?>
                                    <li class="list-group-item d-flex justify-content-between gap-2">
                                        <span><?= htmlspecialchars($fn['name']) ?></span>
                                        <span class="text-body-secondary small"><?= htmlspecialchars($fn['category']) ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="card h-100">
                        <div class="card-header"><i class="bi bi-people me-1" aria-hidden="true"></i>Docs by team</div>
                        <?php $docsByTeam = (array)($data['docsByTeam'] ?? []); ?>
                        <?php if ($docsByTeam === []) : ?>
                            <div class="card-body text-body-secondary small">No sections are scoped to a team yet.</div>
                        <?php else : ?>
                            <ul class="list-group list-group-flush" style="max-height: 24rem; overflow-y: auto;">
                                <?php foreach ($docsByTeam as $team) : ?>
                                    <li class="list-group-item d-flex justify-content-between gap-2">
                                        <span><?= htmlspecialchars($team['team_name']) ?></span>
                                        <span class="text-body-secondary small text-nowrap">
                                            <?= (int)$team['section_count'] ?> section<?= (int)$team['section_count'] === 1 ? '' : 's' ?>
                                            &middot; <?= (int)$team['doc_count'] ?> doc<?= (int)$team['doc_count'] === 1 ? '' : 's' ?>
                                        </span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>
    <?php
};

// htmx: swap just the main panel and keep the nav's active state in sync out of
// band. The plain href on each nav link is the no-JS fallback (a full reload).
if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
    $renderMain();
    $renderNav(true);
    exit;
}

$page_title = 'Documentation Dashboard';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row gx-0">
        <aside class="app-sidebar col-md-3 bg-body-tertiary border-end" id="docsDashSidebar">
            <div class="app-sidebar-inner p-4">
                <h2 class="h5 mb-3">Dashboard</h2>
                <?php $renderNav(false); ?>

                <h2 class="h6 mb-3">Documentation</h2>
                <div class="list-group list-group-flush small">
                    <a href="<?= $base ?>/documentation/" class="list-group-item list-group-item-action bg-transparent px-0">
                        <i class="bi bi-house-door me-2" aria-hidden="true"></i>Documentation home
                    </a>
                    <?php if (isAdmin()) : ?>
                        <a href="<?= $base ?>/documentation/sections.php" class="list-group-item list-group-item-action bg-transparent px-0">
                            <i class="bi bi-collection me-2" aria-hidden="true"></i>Sections
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </aside>

        <main class="col p-3 p-md-4">
            <div class="d-flex align-items-center gap-2 mb-3">
                <button class="btn btn-outline-secondary app-sidebar-toggle" type="button"
                        data-sidebar-target="#docsDashSidebar" aria-expanded="true" aria-controls="docsDashSidebar"
                        aria-label="Toggle sidebar">
                    <i class="bi bi-layout-sidebar" aria-hidden="true"></i>
                </button>
                <div>
                    <nav aria-label="breadcrumb">
                        <ol class="breadcrumb mb-0">
                            <li class="breadcrumb-item"><a href="<?= $base ?>/documentation/">Documentation</a></li>
                            <li class="breadcrumb-item active">Dashboard</li>
                        </ol>
                    </nav>
                    <h1 class="h3 mb-0">Documentation Dashboard</h1>
                </div>
            </div>

            <?php $renderMain(); ?>
        </main>
    </div>
</div>

<?php include __DIR__ . '/_sidebar_toggle.php'; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
