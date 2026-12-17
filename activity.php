<?php

/**
 * Activity — the full activity feed: the audit log grouped into posts
 * (includes/activity_feed_service.php), with filters. The dashboard's
 * activity-feed widget shows the newest few and links here.
 *
 * Open to every authenticated user. What can appear is bounded by the feed's
 * allowlist, not by this page; the raw audit log stays admin-only.
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/activity_feed_service.php';
require_once __DIR__ . '/includes/activity_feed_render.php';

requireAuth();

const ACTIVITY_PAGE_SIZE = 25;
const ACTIVITY_WINDOW_OPTIONS = [7 => 'Last 7 days', 14 => 'Last 14 days', 30 => 'Last 30 days', 90 => 'Last 90 days'];

$days = validateInt($_GET['days'] ?? '', 1, ACTIVITY_FEED_MAX_DAYS);
if ($days === null || !isset(ACTIVITY_WINDOW_OPTIONS[$days])) {
    $days = ACTIVITY_FEED_DEFAULT_DAYS;
}

$kindDefs = activitySubjectKinds();
$kinds = array_values(array_intersect(
    array_filter((array)($_GET['kind'] ?? []), 'is_string'),
    array_keys($kindDefs)
));

$actor = is_string($_GET['actor'] ?? null) ? trim($_GET['actor']) : '';

// Checkbox default-on: `filtered` marks a submitted form, so an unchecked box
// means "no" only once the form has been used.
$includeSystem = !isset($_GET['filtered']) || isset($_GET['system']);

$posts = activityFeedLoad($db, [
    'days'           => $days,
    'actor'          => $actor,
    'kinds'          => $kinds,
    'include_system' => $includeSystem,
]);
$actors = activityFeedActors($db, $days);

$total = count($posts);
$pages = max(1, (int)ceil($total / ACTIVITY_PAGE_SIZE));
$page = min(validateInt($_GET['page'] ?? '', 1, 100000) ?? 1, $pages);
$pagePosts = array_slice($posts, ($page - 1) * ACTIVITY_PAGE_SIZE, ACTIVITY_PAGE_SIZE);

$pageUrl = static function (int $p): string {
    return '?' . http_build_query(array_merge($_GET, ['page' => $p]));
};

$page_title = 'Activity';
include 'includes/header.php';
?>
    <div class="container-fluid">
        <div class="row gx-0">
            <aside class="app-sidebar col-md-3 bg-body-tertiary border-end" id="filtersSidebar">
                <div class="app-sidebar-inner p-4">
                    <h2 class="h5 mb-4">Filters</h2>
                    <form method="get" action="">
                        <input type="hidden" name="filtered" value="1">

                        <div class="mb-4">
                            <label for="days" class="form-label">Window</label>
                            <select class="form-select" id="days" name="days">
                                <?php foreach (ACTIVITY_WINDOW_OPTIONS as $value => $label) : ?>
                                    <option value="<?= $value ?>" <?= $days === $value ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-4">
                            <label for="actor" class="form-label">Who</label>
                            <select class="form-select" id="actor" name="actor">
                                <option value="">Everyone</option>
                                <?php $group = null; ?>
                                <?php foreach ($actors as $option) : ?>
                                    <?php $optGroup = $option['human'] ? 'People' : 'Automated'; ?>
                                    <?php if ($optGroup !== $group) : ?>
                                        <?= $group !== null ? '</optgroup>' : '' ?><optgroup label="<?= $optGroup ?>">
                                        <?php $group = $optGroup; ?>
                                    <?php endif; ?>
                                    <option value="<?= htmlspecialchars($option['key']) ?>" <?= activityActorKey($actor) === $option['key'] && $actor !== '' ? 'selected' : '' ?>><?= htmlspecialchars($option['label']) ?></option>
                                <?php endforeach; ?>
                                <?= $group !== null ? '</optgroup>' : '' ?>
                            </select>
                        </div>

                        <fieldset class="mb-4">
                            <legend class="form-label fs-6">What</legend>
                            <?php foreach ($kindDefs as $key => $def) : ?>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="kind[]" value="<?= htmlspecialchars($key) ?>" id="kind_<?= htmlspecialchars($key) ?>" <?= in_array($key, $kinds, true) ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="kind_<?= htmlspecialchars($key) ?>">
                                        <i class="bi <?= htmlspecialchars($def['icon']) ?> me-1" aria-hidden="true"></i><?= htmlspecialchars($def['label']) ?>
                                    </label>
                                </div>
                            <?php endforeach; ?>
                            <div class="form-text">None checked shows everything.</div>
                        </fieldset>

                        <div class="mb-4 form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" name="system" value="1" id="system" <?= $includeSystem ? 'checked' : '' ?>>
                            <label class="form-check-label" for="system">Include automated activity</label>
                            <div class="form-text">Syncs, scheduled tasks and data migrations, summarised one post per run.</div>
                        </div>

                        <div class="d-grid gap-2">
                            <button type="submit" class="btn btn-primary">Apply Filters</button>
                            <a href="activity.php" class="btn btn-secondary">Clear All</a>
                        </div>
                    </form>
                </div>
            </aside>

            <!-- min-width:0 lets this flex column shrink below its content's
                 min-content width (the one-line, nowrap subject list on
                 multi-subject posts); without it the row wraps the column
                 under the sidebar. Same fix as courses.php. -->
            <div class="col p-3 p-md-4" style="min-width: 0;">
                <div class="bg-body-secondary-subtle p-3 p-md-4 mb-4 rounded">
                    <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3">
                        <div>
                            <h1 class="mb-2">Activity</h1>
                            <p class="text-body-secondary mb-0">Recent changes across LSApp, grouped by who made them and what they were working on.</p>
                        </div>
                        <div class="d-flex flex-wrap align-items-center gap-2 gap-md-3">
                            <span class="text-body-emphasis"><strong><?= htmlspecialchars((string)$total) ?></strong> post<?= $total === 1 ? '' : 's' ?></span>
                            <?php if (isAdmin()) : ?>
                                <a href="<?= htmlspecialchars(APP_BASE_PATH) ?>/audit/" class="btn btn-sm btn-outline-secondary">
                                    <i class="bi bi-journal-code" aria-hidden="true"></i> Raw audit log
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <?php if ($pagePosts === []) : ?>
                    <div class="alert alert-info-subtle border border-info-subtle text-body-emphasis" role="status">
                        <i class="bi bi-info-circle me-1" aria-hidden="true"></i> No activity matches these filters
                        in the <?= htmlspecialchars(strtolower(ACTIVITY_WINDOW_OPTIONS[$days])) ?>.
                        <?php if ($days < ACTIVITY_FEED_MAX_DAYS) : ?>
                            <a href="?<?= htmlspecialchars(http_build_query(array_merge($_GET, ['days' => ACTIVITY_FEED_MAX_DAYS, 'page' => 1]))) ?>">Look back <?= ACTIVITY_FEED_MAX_DAYS ?> days</a>.
                        <?php endif; ?>
                    </div>
                <?php else : ?>
                    <div class="card">
                        <ul class="list-group list-group-flush">
                            <?php renderActivityFeedPosts($pagePosts, ['now' => time(), 'is_admin' => isAdmin()]); ?>
                        </ul>
                    </div>

                    <?php if ($pages > 1) : ?>
                        <nav aria-label="Activity pages" class="mt-4">
                            <ul class="pagination justify-content-center flex-wrap">
                                <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                                    <?php if ($page > 1) : ?>
                                        <a class="page-link" href="<?= htmlspecialchars($pageUrl($page - 1)) ?>">Newer</a>
                                    <?php else : ?>
                                        <span class="page-link">Newer</span>
                                    <?php endif; ?>
                                </li>
                                <?php for ($p = max(1, $page - 3); $p <= min($pages, $page + 3); $p++) : ?>
                                    <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                                        <a class="page-link" href="<?= htmlspecialchars($pageUrl($p)) ?>" <?= $p === $page ? 'aria-current="page"' : '' ?>><?= htmlspecialchars((string)$p) ?></a>
                                    </li>
                                <?php endfor; ?>
                                <li class="page-item <?= $page >= $pages ? 'disabled' : '' ?>">
                                    <?php if ($page < $pages) : ?>
                                        <a class="page-link" href="<?= htmlspecialchars($pageUrl($page + 1)) ?>">Older</a>
                                    <?php else : ?>
                                        <span class="page-link">Older</span>
                                    <?php endif; ?>
                                </li>
                            </ul>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>
