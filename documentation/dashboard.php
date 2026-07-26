<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/documentation_dashboard_service.php';

requireAuth();

$base = APP_BASE_PATH;

$stats = documentationDashboardStats($db);
$recentlyUpdated = documentationDashboardRecentlyUpdated($db, 10);
$recentClaims = documentationDashboardRecentClaims($db, 10);
$ownersBoard = documentationDashboardOwnersLeaderboard($db, 15);
$unowned = documentationDashboardUnownedPages($db, 100);
$mostBookmarked = documentationDashboardMostBookmarked($db, 10);
$stalest = documentationDashboardStalest($db, 10);
$byFolder = documentationDashboardByFolder($db);
$docsByFunction = documentationDashboardDocsByFunction($db);
$functionsWithoutDocs = documentationDashboardFunctionsWithoutDocs($db);
$docsByTeam = documentationDashboardDocsByTeam($db);

$docLink = static function (string $path) use ($base): string {
    return $base . '/documentation/github-doc.php?path=' . urlencode($path);
};
$fmtDate = static function (string $ts): string {
    $t = strtotime($ts);
    return $t ? date('M j, Y', $t) : $ts;
};

$page_title = 'Documentation Dashboard';
include __DIR__ . '/../includes/header.php';
?>

<div class="container py-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/documentation/">Documentation</a></li>
            <li class="breadcrumb-item active">Dashboard</li>
        </ol>
    </nav>

    <h1 class="h3 mb-4">Documentation Dashboard</h1>

    <!-- Stat tiles -->
    <div class="row g-3 mb-4">
        <?php
        $tiles = [
            ['label' => 'Pages',           'value' => $stats['total'],           'icon' => 'bi-file-earmark-text'],
            ['label' => 'Folders',         'value' => $stats['folders'],         'icon' => 'bi-folder'],
            ['label' => 'Owned',           'value' => $stats['owned'],           'icon' => 'bi-person-check'],
            ['label' => 'Unowned',         'value' => $stats['unowned'],         'icon' => 'bi-person-dash'],
            ['label' => 'Bookmarks',       'value' => $stats['bookmarks'],       'icon' => 'bi-bookmark'],
            ['label' => 'Linked to functions', 'value' => $stats['function_linked'], 'icon' => 'bi-diagram-3'],
            ['label' => 'Archived',        'value' => $stats['archived'],        'icon' => 'bi-archive'],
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

    <div class="row g-4">
        <!-- Recently updated -->
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header"><i class="bi bi-clock-history me-1" aria-hidden="true"></i>Recently updated</div>
                <?php if (empty($recentlyUpdated)) : ?>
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

        <!-- Recent ownership claims -->
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header"><i class="bi bi-person-check me-1" aria-hidden="true"></i>Recent ownership claims</div>
                <?php if (empty($recentClaims)) : ?>
                    <div class="card-body text-body-secondary small">No pages have been claimed yet.</div>
                <?php else : ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($recentClaims as $row) : ?>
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

        <!-- Owners leaderboard -->
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header"><i class="bi bi-trophy me-1" aria-hidden="true"></i>Owners</div>
                <?php if (empty($ownersBoard)) : ?>
                    <div class="card-body text-body-secondary small">No owners yet.</div>
                <?php else : ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($ownersBoard as $row) : ?>
                            <li class="list-group-item d-flex justify-content-between gap-2">
                                <a href="<?= $base ?>/person.php?id=<?= urlencode($row['idir']) ?>"><?= htmlspecialchars($row['name']) ?></a>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= (int)$row['count'] ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>

        <!-- Most bookmarked -->
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header"><i class="bi bi-bookmark-star me-1" aria-hidden="true"></i>Most bookmarked</div>
                <?php if (empty($mostBookmarked)) : ?>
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

        <!-- Unowned pages -->
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header">
                    <i class="bi bi-person-dash me-1" aria-hidden="true"></i>Unowned pages
                    <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= count($unowned) ?></span>
                </div>
                <?php if (empty($unowned)) : ?>
                    <div class="card-body text-success-emphasis small">Every active page has an owner.</div>
                <?php else : ?>
                    <ul class="list-group list-group-flush" style="max-height: 20rem; overflow-y: auto;">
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

        <!-- Stalest pages -->
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header"><i class="bi bi-hourglass-bottom me-1" aria-hidden="true"></i>Longest since updated</div>
                <?php if (empty($stalest)) : ?>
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

        <!-- Pages by folder -->
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header"><i class="bi bi-folder2-open me-1" aria-hidden="true"></i>Pages by folder</div>
                <?php if (empty($byFolder)) : ?>
                    <div class="card-body text-body-secondary small">No pages yet.</div>
                <?php else : ?>
                    <ul class="list-group list-group-flush" style="max-height: 20rem; overflow-y: auto;">
                        <?php foreach ($byFolder as $row) : ?>
                            <li class="list-group-item d-flex justify-content-between gap-2">
                                <a href="<?= $base ?>/documentation/?dir=<?= urlencode($row['directory']) ?>" class="text-truncate"><code><?= htmlspecialchars($row['directory']) ?></code></a>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= (int)$row['count'] ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>

        <!-- Docs by function -->
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header"><i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>Docs by function</div>
                <?php if (empty($docsByFunction)) : ?>
                    <div class="card-body text-body-secondary small">No documentation is linked to a function yet.</div>
                <?php else : ?>
                    <div class="list-group list-group-flush" style="max-height: 22rem; overflow-y: auto;">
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

        <!-- Functions without docs (coverage gap) -->
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header">
                    <i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>Functions without docs
                    <?php if (!empty($functionsWithoutDocs)) : ?>
                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle ms-1"><?= count($functionsWithoutDocs) ?></span>
                    <?php endif; ?>
                </div>
                <?php if (empty($functionsWithoutDocs)) : ?>
                    <div class="card-body text-success-emphasis small">Every function has at least one linked doc.</div>
                <?php else : ?>
                    <ul class="list-group list-group-flush" style="max-height: 22rem; overflow-y: auto;">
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

        <!-- Docs by team -->
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header"><i class="bi bi-people me-1" aria-hidden="true"></i>Docs by team</div>
                <?php if (empty($docsByTeam)) : ?>
                    <div class="card-body text-body-secondary small">No sections are scoped to a team yet.</div>
                <?php else : ?>
                    <ul class="list-group list-group-flush" style="max-height: 22rem; overflow-y: auto;">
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
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
