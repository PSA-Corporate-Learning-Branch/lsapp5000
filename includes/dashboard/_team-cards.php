<?php

/**
 * Branch teams widget (#264) — one card per branch team with its headcount and
 * directors. Extracted from index.php: the $teamsList query at lines 41-48 and
 * the render at lines 573-618.
 *
 * The outer row keeps its g-3 gutters but loses mb-5: the dispatcher's row
 * supplies spacing between widgets now, and the widget must not add its own.
 * The row itself stays — these per-team columns are the widget's own inner grid,
 * not the grid column the dispatcher wraps around it.
 */

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{
 *     teams: list<array<string, mixed>>,
 *     directors: array{executiveDirector: array<string, mixed>|null, byTeam: array<string, list<array<string, mixed>>>}
 * }
 */
function dashboardLoadTeamCards(PDO $db, array $ctx): array
{
    // Exclude the Executive Director from the headcount to match teams.php,
    // which removes the ED from their team's member list (the ED is featured on
    // their own card, not counted as a team member). The directory sync can set
    // the ED's people.role to a branch team (e.g. Operations via
    // resolveTeamFromBranch()), so a plain COUNT over-reports that team by one
    // (#77).
    $teams = $db->query("
        SELECT t.id, t.name, t.description, t.parent_team_id,
               COUNT(CASE WHEN COALESCE(p.director, '') != 'Executive Director' THEN p.idir END) as member_count
        FROM teams t
        LEFT JOIN people p ON p.role = t.id AND p.status = 'Active'
        WHERE t.is_branch = 1
        GROUP BY t.id
        ORDER BY t.sort_order
    ")->fetchAll();

    return [
        'teams'     => $teams,
        'directors' => dashboardLoadDirectors($db),
    ];
}

/**
 * @param array{
 *     teams: list<array<string, mixed>>,
 *     directors: array{executiveDirector: array<string, mixed>|null, byTeam: array<string, list<array<string, mixed>>>}
 * } $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderTeamCards(array $data, array $ctx): void
{
    // The ED's own team row is is_branch = 1, so the loader's query returns it
    // and it has to be dropped — the ED is featured by the ed-card widget, not
    // as a one-person team card. Filtering here rather than `continue`-ing mid
    // loop (as index.php did) is what makes the guard below honest: the row div
    // opens before the loop, so a bare `$data['teams'] === []` test would still
    // emit `<div class="row g-3"></div>` if every team were filtered out — that
    // is non-empty output, and the dispatcher would open a grid column around
    // nothing.
    $teams = array_filter($data['teams'], fn($t) => $t['id'] !== 'ExecutiveDirector');
    if ($teams === []) {
        return;
    }

    $base = $ctx['base'];
    $executiveDirector = $data['directors']['executiveDirector'];
    $teamDirectorsMap = $data['directors']['byTeam'];
    ?>
    <div class="row g-3">
        <?php foreach ($teams as $team) : ?>
            <?php $directors = $teamDirectorsMap[$team['id']] ?? [];
            // Subtract the ED whenever one exists, regardless of whether the
            // ed-card widget is on: the ED is featured by their own widget or
            // not at all. Gating this on ed-card would silently duplicate them
            // into their team's card the moment that widget is turned off.
            if ($executiveDirector) {
                $directors = array_filter($directors, fn($m) => $m['idir'] !== $executiveDirector['idir']);
            }
            ?>
            <div class="col-xl-4 col-md-6">
                <div class="card h-100 bg-body-tertiary">
                    <div class="card-body py-4 px-4">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <h2 class="h5 mb-0">
                                <a href="<?= $base ?>/teams.php?team[]=<?= urlencode($team['id']) ?>" class="text-decoration-none"><?= htmlspecialchars($team['name']) ?></a>
                            </h2>
                            <span class="badge bg-primary-subtle text-primary-emphasis fs-6"><?= (int)$team['member_count'] ?> team member<?= (int)$team['member_count'] !== 1 ? 's' : '' ?></span>
                        </div>
                        <?php if (!empty($team['description'])) : ?>
                            <p class="text-body-secondary mb-2"><?= htmlspecialchars($team['description']) ?></p>
                        <?php endif; ?>
                        <?php foreach ($directors as $d) : ?>
                            <div class="d-flex align-items-center gap-2 mt-3">
                                <a href="<?= $base ?>/person.php?id=<?= urlencode($d['idir']) ?>" aria-label="<?= htmlspecialchars(displayName($d)) ?>">
                                    <?php if (!empty($d['profile_image'])) : ?>
                                        <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($d['idir']) ?>"
                                             alt="<?= htmlspecialchars(displayName($d)) ?>"
                                             class="rounded-circle" width="44" height="44" style="object-fit: cover;">
                                    <?php else : ?>
                                        <?= profilePlaceholder(displayName($d), 44) ?>
                                    <?php endif; ?>
                                </a>
                                <div>
                                    <a href="<?= $base ?>/person.php?id=<?= urlencode($d['idir']) ?>" class="text-decoration-none fw-semibold small"><?= htmlspecialchars(displayName($d)) ?></a>
                                    <?php if (!empty($d['title'])) : ?>
                                        <div class="text-body-secondary" style="font-size: 0.75rem;"><?= htmlspecialchars($d['title']) ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <?php
}
