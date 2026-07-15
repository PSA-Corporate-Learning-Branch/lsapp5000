<?php

/**
 * Org stat tiles widget (#264) — People / Teams / Functions / Collaborators.
 *
 * Extracted from index.php: counts at 512-539, markup at 620-657.
 *
 * The counting block sat under a `<!-- People & Teams -->` comment directly
 * above the Executive Director card, which made it read like setup for the team
 * cards. It never was: the only consumers of these four numbers are the four
 * tiles below. So this loader runs its own teams query rather than leaning on
 * $teamsList being left over from the team-cards widget — with widgets
 * independently toggleable, that dependency would have made these tiles read
 * zeroes (or fatal) whenever someone turned team-cards off.
 *
 * The outer `mb-5` is gone; the dispatcher's grid column owns the spacing. The
 * inner `row g-3` of tiles stays — it is the widget's own layout, not a wrapper.
 */

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{totalMembers: int, branchTeamCount: int, totalFunctions: int, collaboratorCount: int}
 */
function dashboardLoadOrgStatTiles(PDO $db, array $ctx): array
{
    $teamsList = $db->query("
        SELECT t.id, t.name, t.description, t.parent_team_id, COUNT(p.idir) as member_count
        FROM teams t
        LEFT JOIN people p ON p.role = t.id AND p.status = 'Active'
        WHERE t.is_branch = 1
        GROUP BY t.id
        ORDER BY t.sort_order
    ")->fetchAll();

    // The ED is counted by their own card, never as a team of one.
    $totalMembers = 0;
    $branchTeamCount = 0;
    foreach ($teamsList as $t) {
        if ($t['id'] === 'ExecutiveDirector') {
            continue;
        }
        $totalMembers += (int)$t['member_count'];
        $branchTeamCount++;
    }

    $totalFunctions = 0;
    try {
        $totalFunctions = (int)$db->query("SELECT COUNT(*) FROM functions")->fetchColumn();
    } catch (PDOException $e) {
        // Table may not exist
    }

    // Count collaborators (active people not on a branch team)
    $collaboratorCount = (int)$db->query("
        SELECT COUNT(*) FROM people
        WHERE status = 'Active'
        AND (role IS NULL OR role = '' OR role NOT IN (SELECT id FROM teams WHERE is_branch = 1))
    ")->fetchColumn();

    return [
        'totalMembers'      => $totalMembers,
        'branchTeamCount'   => $branchTeamCount,
        'totalFunctions'    => $totalFunctions,
        'collaboratorCount' => $collaboratorCount,
    ];
}

/**
 * @param array{totalMembers: int, branchTeamCount: int, totalFunctions: int, collaboratorCount: int} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderOrgStatTiles(array $data, array $ctx): void
{
    ?>
    <div class="row g-3">
        <div class="col">
            <a href="<?= $ctx['base'] ?>/people.php" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                <div class="card-body text-center py-3">
                    <i class="bi bi-people-fill fs-2 text-primary d-block mb-1" aria-hidden="true"></i>
                    <div class="fs-3 fw-bold text-body"><?= $data['totalMembers'] ?></div>
                    <div class="small text-body-secondary">People</div>
                </div>
            </a>
        </div>
        <div class="col">
            <a href="<?= $ctx['base'] ?>/teams.php" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                <div class="card-body text-center py-3">
                    <i class="bi bi-diagram-3-fill fs-2 text-primary d-block mb-1" aria-hidden="true"></i>
                    <div class="fs-3 fw-bold text-body"><?= $data['branchTeamCount'] ?></div>
                    <div class="small text-body-secondary">Teams</div>
                </div>
            </a>
        </div>
        <div class="col">
            <a href="<?= $ctx['base'] ?>/function-map.php" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                <div class="card-body text-center py-3">
                    <i class="bi bi-gear-wide-connected fs-2 text-primary d-block mb-1" aria-hidden="true"></i>
                    <div class="fs-3 fw-bold text-body"><?= $data['totalFunctions'] ?></div>
                    <div class="small text-body-secondary">Functions</div>
                </div>
            </a>
        </div>
        <div class="col">
            <a href="<?= $ctx['base'] ?>/people.php" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                <div class="card-body text-center py-3">
                    <i class="bi bi-person-plus-fill fs-2 text-primary d-block mb-1" aria-hidden="true"></i>
                    <div class="fs-3 fw-bold text-body"><?= $data['collaboratorCount'] ?></div>
                    <div class="small text-body-secondary">Collaborators</div>
                </div>
            </a>
        </div>
    </div>
    <?php
}
