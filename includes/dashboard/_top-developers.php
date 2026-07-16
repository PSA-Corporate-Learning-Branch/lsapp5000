<?php

/**
 * Top developers widget (#264).
 *
 * Extracted from index.php: the $topByRole query at 289-309 and the card at
 * 1205-1248, both specialized to the 'Developer' role.
 *
 * Deliberate changes from the original:
 *   - The col-lg-6 wrapper and the card's mb-3 are gone; the dispatcher supplies
 *     the column and the row's g-4 the spacing.
 *   - The role, icon and colour are hardcoded rather than read from the
 *     $dashboardRoles config array. Pre-#264 one foreach rendered every role in
 *     that array off a re-executed prepared statement, so adding a role meant
 *     adding a card you could not turn off. Roles are separately toggleable
 *     widgets now, which makes the config array a shared mutable dependency
 *     between two files for no gain — this widget owns its role outright, and
 *     the statement runs once.
 *   - The heading was built as "Top " . $roleName . "s"; "Top Developers" is the
 *     same string.
 *   - The inline medal-colour and rank-suffix match expressions defer to
 *     dashboardMedalColor()/dashboardRankSuffix(), which four leaderboards
 *     duplicated pre-#264.
 */

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{topDevelopers: list<array<string, mixed>>}
 */
function dashboardLoadTopDevelopers(PDO $db, array $ctx): array
{
    $stmt = $db->prepare("
        SELECT p.idir, p.name, p.preferred_name, p.last_name, p.title, p.profile_image,
               COUNT(*) as course_count
        FROM courses_people cp
        JOIN people p ON p.id = cp.person_id
        JOIN courses c ON cp.course_id = c.course_id
        WHERE cp.role = ? AND p.status = 'Active' AND c.status = 'Active'
        AND cp.ended_at IS NULL
        GROUP BY cp.person_id
        ORDER BY course_count DESC
        LIMIT 3
    ");
    $stmt->execute(['Developer']);

    return [
        'topDevelopers' => $stmt->fetchAll(PDO::FETCH_ASSOC),
    ];
}

/**
 * @param array{topDevelopers: list<array<string, mixed>>} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderTopDevelopers(array $data, array $ctx): void
{
    if (empty($data['topDevelopers'])) {
        return;
    }
    ?>
    <div class="card">
        <div class="card-header">
            <h2 class="h6 mb-0"><i class="bi bi-code-slash me-1" aria-hidden="true"></i> Top Developers<?= docInfoIcon('docs/guides/course-team-roles.md', 'About Course Team Roles') ?></h2>
        </div>
        <div class="card-body">
            <div class="row g-3">
            <?php $rank = 0; foreach ($data['topDevelopers'] as $person) :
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
                            <span class="badge bg-success-subtle text-success-emphasis rounded-pill"><?= $person['course_count'] ?></span>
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
