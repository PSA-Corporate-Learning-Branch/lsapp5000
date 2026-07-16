<?php

/**
 * Course team roles widget (#264).
 *
 * Extracted from index.php: the $courseTeamRoles query (146-154) and the card
 * (705-737), including the primary/other split that sat inline in the card body
 * at 712-713.
 *
 * Deliberate changes from the original:
 *   - The outer card's mb-5 is gone; the dispatcher's row supplies g-4 gutters.
 *     The inner .row g-3 mb-3 is untouched — that spacing is between the two
 *     role cards and the footer, not between this widget and its neighbours.
 *   - Renders nothing when the query comes back empty. Pre-#264 this card was
 *     unconditional and would have emitted a header, an empty body and no
 *     footer; under the dispatcher that shell would also claim a grid column.
 *     Note the guard is on the whole result, not on $primaryRoles: roles with
 *     no Steward/Developer among them still have a "View all roles" footer
 *     worth showing, which is what the original rendered too.
 */

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{courseTeamRoles: list<array<string, mixed>>}
 */
function dashboardLoadCourseTeamRoles(PDO $db, array $ctx): array
{
    // people_count is DISTINCT people, and the badge below calls it "courses
    // assigned". That mislabel predates #264 and is carried over verbatim — it
    // is not a transcription slip. Fixing it is a separate change.
    $courseTeamRoles = $db->query("
        SELECT ctr.name, ctr.description, ctr.importance, ctr.sort_order,
               COUNT(DISTINCT cp.person_id) as people_count
        FROM course_team_roles ctr
        LEFT JOIN courses_people cp ON cp.role = ctr.name
        GROUP BY ctr.id
        HAVING people_count > 0
        ORDER BY ctr.sort_order
    ")->fetchAll();

    return ['courseTeamRoles' => $courseTeamRoles];
}

/**
 * @param array{courseTeamRoles: list<array<string, mixed>>} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderCourseTeamRoles(array $data, array $ctx): void
{
    if (empty($data['courseTeamRoles'])) {
        return;
    }
    $courseTeamRoles = $data['courseTeamRoles'];
    ?>
    <div class="card">
        <div class="card-header">
            <h2 class="h5 mb-0"><a href="<?= $ctx['base'] ?>/course_roles.php" class="text-decoration-none text-reset">Course Team Roles</a><?= docInfoIcon('docs/guides/course-team-roles.md', 'About Course Team Roles') ?></h2>
        </div>
        <div class="card-body">
            <?php
            // The same literal pair drives the top-stewards and top-developers
            // widgets. Do not reach across widget files to share it: the
            // registry in dashboard_widgets.php is the source of truth for
            // which roles get a widget of their own, and this list is only
            // about which two get a card here versus a footer tally.
            $primaryRoles = array_filter($courseTeamRoles, fn ($r) => in_array($r['name'], ['Course Steward', 'Developer']));
            $otherRoles = array_filter($courseTeamRoles, fn ($r) => !in_array($r['name'], ['Course Steward', 'Developer']));
            ?>
            <div class="row g-3 mb-3">
                <?php foreach ($primaryRoles as $role) : ?>
                <div class="col-md-6">
                    <a href="<?= $ctx['base'] ?>/course_roles.php?role=<?= urlencode($role['name']) ?>" class="card bg-body-tertiary-subtle h-100 text-decoration-none text-reset">
                        <div class="card-header">
                            <h3 class="h6 mb-0"><?= htmlspecialchars($role['name']) ?> <span class="badge bg-secondary-subtle text-body-emphasis"><?= $role['people_count'] ?> courses assigned</span></h3>
                        </div>
                        <div class="card-body">
                            <?php if (!empty($role['description'])) : ?>
                                <p class="text-body-secondary mb-2"><?= htmlspecialchars($role['description']) ?></p>
                            <?php endif; ?>
                        </div>
                    </a>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php if (!empty($otherRoles)) : ?>
        <div class="card-footer">
            <a href="<?= $ctx['base'] ?>/course_roles.php" class="text-decoration-none small">View all roles <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= count($otherRoles) ?> more</span></a>
        </div>
        <?php endif; ?>
    </div>
    <?php
}
