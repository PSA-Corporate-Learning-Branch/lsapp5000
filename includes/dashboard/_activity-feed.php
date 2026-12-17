<?php

/**
 * Dashboard widget: activity-feed — recent changes across LSApp as a feed.
 *
 * The audit log grouped into posts by includes/activity_feed_service.php; this
 * file only picks how many to show. Opt-in (`'default' => false` in the
 * registry): people add it themselves from the Customize editor.
 */

require_once __DIR__ . '/../activity_feed_service.php';
require_once __DIR__ . '/../activity_feed_render.php';

/** Posts shown on the dashboard; the rest are on activity.php. */
const DASHBOARD_ACTIVITY_FEED_LIMIT = 8;

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{posts: list<array<string, mixed>>, total: int, isAdmin: bool, now: int}
 */
function dashboardLoadActivityFeed(PDO $db, array $ctx): array
{
    // A feed shows the latest posts, however old. The default window is the
    // cheap common case; a quiet fortnight (holidays) widens it rather than
    // leaving an empty widget. Costs a second pass only when quiet.
    $posts = activityFeedLoad($db);
    if (count($posts) < DASHBOARD_ACTIVITY_FEED_LIMIT) {
        $posts = activityFeedLoad($db, ['days' => ACTIVITY_FEED_MAX_DAYS]);
    }

    return [
        'posts'   => array_slice($posts, 0, DASHBOARD_ACTIVITY_FEED_LIMIT),
        'total'   => count($posts),
        'isAdmin' => (int)($ctx['user']['role_level'] ?? 0) >= 1,
        'now'     => time(),
    ];
}

/**
 * @param array{posts?: list<array<string, mixed>>, total?: int, isAdmin?: bool, now?: int} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderActivityFeed(array $data, array $ctx): void
{
    $base = $ctx['base'];
    $posts = $data['posts'] ?? [];
    $total = (int)($data['total'] ?? 0);
    ?>
    <div class="card h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="h6 mb-0">
                <i class="bi bi-activity me-1" aria-hidden="true"></i> Activity
            </h2>
        </div>
        <?php if ($posts === []) : ?>
            <?php // A feed that vanishes when quiet reads as broken; say so instead. ?>
            <div class="card-body text-body-secondary small">
                No recent activity.
            </div>
        <?php else : ?>
            <?php // Scrollable, so it must be focusable for keyboard users (axe scrollable-region-focusable). ?>
            <div class="overflow-auto" style="max-height: 40rem;" tabindex="0" role="region" aria-label="Recent activity">
                <ul class="list-group list-group-flush">
                    <?php renderActivityFeedPosts($posts, [
                        'now'          => (int)($data['now'] ?? time()),
                        'is_admin'     => (bool)($data['isAdmin'] ?? false),
                        'inline'       => 2,
                        'detail_limit' => 15,
                    ]); ?>
                </ul>
            </div>
        <?php endif; ?>
        <div class="card-footer">
            <a href="<?= htmlspecialchars($base) ?>/activity.php" class="small text-decoration-none">
                View all activity<?= $total > count($posts) ? ' (' . $total . ' posts)' : '' ?> <i class="bi bi-arrow-right" aria-hidden="true"></i>
            </a>
        </div>
    </div>
    <?php
}
