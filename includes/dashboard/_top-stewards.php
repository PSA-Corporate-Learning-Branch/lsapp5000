<?php

/**
 * Top course stewards widget (#264).
 *
 * Extracted from index.php: the $topByRole query (289-309) and the card
 * (1205-1248), both specialized to the 'Course Steward' role.
 *
 * Pre-#264 one foreach over a $dashboardRoles map emitted a col-lg-6 per role,
 * so Course Steward and Developer were the same markup twice with two literals
 * swapped in. They are separate widgets now — either can be turned off — so the
 * role, icon and colour are hardcoded here and again in _top-developers.php.
 * That duplication is deliberate: do not reach across the two files to share a
 * map or a helper. The registry in dashboard_widgets.php is the source of truth
 * for which roles exist as widgets, and a shared table would be a second one
 * that has to agree with it.
 *
 * Deliberate changes from the original:
 *   - The col-lg-6 wrapper and the card's mb-3 are gone. This is a width-6
 *     widget now, so the dispatcher supplies the column and the row's g-4 the
 *     spacing.
 *   - Renders nothing when no stewards come back. Pre-#264 that was the
 *     `if (empty($roleTop)) continue;` at the top of the role loop, plus the
 *     page-level $hasAnyTop guard (1153-1161) that suppressed the whole
 *     contributors/stewards row when every leaderboard in it was empty. That
 *     outer guard has no widget equivalent and needs none — the dispatcher
 *     skips the grid column of any widget that renders nothing.
 *   - The role is a SQL literal rather than a bound parameter. The pre-#264
 *     statement was prepared once and executed per role; with one fixed,
 *     in-file role there is no value to bind.
 *   - The inline medal-colour and rank-suffix match expressions defer to
 *     dashboardMedalColor()/dashboardRankSuffix(), which four leaderboards
 *     duplicated pre-#264.
 */

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{topStewards: list<array<string, mixed>>}
 */
function dashboardLoadTopStewards(PDO $db, array $ctx): array
{
    $topStewards = $db->query("
        SELECT p.idir, p.name, p.preferred_name, p.last_name, p.title, p.profile_image,
               COUNT(*) as course_count
        FROM courses_people cp
        JOIN people p ON p.id = cp.person_id
        JOIN courses c ON cp.course_id = c.course_id
        WHERE cp.role = 'Course Steward' AND p.status = 'Active' AND c.status = 'Active'
        AND cp.ended_at IS NULL
        GROUP BY cp.person_id
        ORDER BY course_count DESC
        LIMIT 3
    ")->fetchAll(PDO::FETCH_ASSOC);

    return ['topStewards' => $topStewards];
}

/**
 * @param array{topStewards: list<array<string, mixed>>} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderTopStewards(array $data, array $ctx): void
{
    if (empty($data['topStewards'])) {
        return;
    }
    ?>
    <div class="card">
        <div class="card-header">
            <h2 class="h6 mb-0"><i class="bi bi-shield-check me-1" aria-hidden="true"></i> Top Course Stewards<?= docInfoIcon('docs/guides/course-team-roles.md', 'About Course Team Roles') ?></h2>
        </div>
        <div class="card-body">
            <div class="row g-3">
            <?php $rank = 0; foreach ($data['topStewards'] as $person) :
                $rank++;
                $medalColor = dashboardMedalColor($rank);
                ?>
            <div class="col">
                <a href="<?= $ctx['base'] ?>/person.php?id=<?= urlencode($person['idir']) ?>" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                    <div class="card-body text-center py-3 d-flex flex-column align-items-center justify-content-end">
                        <div class="rounded-circle bg-<?= $medalColor ?>-subtle text-<?= $medalColor ?>-emphasis d-inline-flex align-items-center justify-content-center fw-bold mb-1" style="width: 2rem; height: 2rem;"><?= $rank ?><sup class="ms-0" style="font-size: 0.55em;"><?= dashboardRankSuffix($rank) ?></sup></div>
                        <?php if (!empty($person['profile_image'])) : ?>
                            <img src="<?= $ctx['base'] ?>/profile-image.php?id=<?= urlencode($person['idir']) ?>" alt="" class="rounded-circle mb-1" width="48" height="48" style="object-fit: cover;">
                        <?php else : ?>
                            <div class="mb-1"><?= profilePlaceholder(displayName($person), 48) ?></div>
                        <?php endif; ?>
                        <div class="fw-semibold text-body small"><?= htmlspecialchars(displayName($person)) ?></div>
                        <div class="mt-1">
                            <span class="badge bg-primary-subtle text-primary-emphasis rounded-pill"><?= $person['course_count'] ?></span>
                            <span class="text-body-secondary small">courses</span>
                        </div>
                    </div>
                </a>
            </div>
            <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php
}
