<?php

/**
 * Top contributors widget (#264).
 *
 * Extracted from index.php: the query at 275-285 and the card at 1163-1202.
 * The query ranks by GitHub activity, so it carries its own total_activity sum
 * rather than reusing the leaderboard shape the other three widgets share.
 *
 * Deliberate changes from the original:
 *   - The col-lg-6 wrapper is gone. This card was one half of a `row g-3 mb-5`
 *     it shared with the course-team-role leaderboards, all of them behind a
 *     single $hasAnyTop guard; they are independently toggleable width-6 widgets
 *     now, so the dispatcher supplies the column and the row's g-4 the spacing.
 *   - The inline medal-colour and rank-suffix match expressions defer to
 *     dashboardMedalColor()/dashboardRankSuffix(), which four leaderboards
 *     duplicated pre-#264.
 *
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{topContributors: list<array<string, mixed>>}
 */
function dashboardLoadTopContributors(PDO $db, array $ctx): array
{
    $topContributors = $db->query("
        SELECT idir, name, preferred_name, last_name, title, profile_image, github_handle,
               github_commits, github_prs, github_issues,
               (github_commits + github_prs + github_issues) as total_activity
        FROM people
        WHERE github_handle IS NOT NULL AND github_handle != ''
        AND github_commits + github_prs + github_issues > 0
        AND status = 'Active'
        ORDER BY total_activity DESC
        LIMIT 3
    ")->fetchAll(PDO::FETCH_ASSOC);

    return [
        'topContributors' => $topContributors,
    ];
}

/**
 * @param array{topContributors: list<array<string, mixed>>} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderTopContributors(array $data, array $ctx): void
{
    if (empty($data['topContributors'])) {
        return;
    }
    ?>
    <div class="card">
        <div class="card-header">
            <h2 class="h6 mb-0"><i class="bi bi-github me-1" aria-hidden="true"></i> Top Contributors <span class="text-body-secondary small fw-normal">(all time)</span><?= docInfoIcon('docs/guides/analytics-and-reports.md', 'About analytics and reports') ?></h2>
        </div>
        <div class="card-body">
            <div class="row g-3">
            <?php $rank = 0; foreach ($data['topContributors'] as $contrib) :
                $rank++;
                $medalColor = dashboardMedalColor($rank);
                ?>
            <div class="col">
                <a href="<?= $ctx['base'] ?>/person.php?id=<?= urlencode($contrib['idir']) ?>" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                    <div class="card-body text-center py-3 d-flex flex-column align-items-center justify-content-end">
                        <div class="rounded-circle bg-<?= $medalColor ?>-subtle text-<?= $medalColor ?>-emphasis d-inline-flex align-items-center justify-content-center fw-bold mb-1" style="width: 2rem; height: 2rem;"><?= $rank ?><sup class="ms-0" style="font-size: 0.55em;"><?= dashboardRankSuffix($rank) ?></sup></div>
                        <?php if (!empty($contrib['profile_image'])) : ?>
                            <img src="<?= $ctx['base'] ?>/profile-image.php?id=<?= urlencode($contrib['idir']) ?>" alt="" class="rounded-circle mb-1" width="48" height="48" style="object-fit: cover;">
                        <?php else : ?>
                            <div class="mb-1"><?= profilePlaceholder(displayName($contrib), 48) ?></div>
                        <?php endif; ?>
                        <div class="fw-semibold text-body small"><?= htmlspecialchars(displayName($contrib)) ?></div>
                        <div class="text-body-secondary small mt-1">
                            <?= number_format($contrib['github_commits']) ?> commits &middot;
                            <?= number_format($contrib['github_prs']) ?> PRs &middot;
                            <?= number_format($contrib['github_issues']) ?> issues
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
