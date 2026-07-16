<?php

/**
 * Top administrators widget (#264).
 *
 * Extracted from index.php: the two queries at 937-957 and the card at
 * 1092-1136. The queries shared a `<?php` block with renderLineChart()'s
 * definition and rendered ~155 lines below it — an arrangement where this
 * leaderboard's data and markup could only be read together by scrolling past
 * an unrelated chart helper. renderLineChart() now lives in
 * includes/dashboard_chart.php; this widget draws no chart and does not use it.
 *
 * Deliberate changes from the original:
 *   - The col-lg-6 wrapper and the card's mb-3 are gone. The card shared that
 *     column with the service-requests chart; both are width-6 widgets now, so
 *     the dispatcher supplies the column and the row's g-4 the spacing.
 *   - The inline medal-colour and rank-suffix match expressions defer to
 *     dashboardMedalColor()/dashboardRankSuffix(), which four leaderboards
 *     duplicated pre-#264.
 *
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{topAdmins: list<array<string, mixed>>, topAdminPeople: array<string, array<string, mixed>>}
 */
function dashboardLoadTopAdministrators(PDO $db, array $ctx): array
{
    $topAdmins = $db->query("
        SELECT p.idir AS completed_by_idir, COUNT(*) as request_count
        FROM classes_changes cc
        JOIN people p ON p.id = cc.completed_by_person_id
        WHERE cc.completed_by_person_id IS NOT NULL
        AND cc.date_requested >= date('now', '-12 months')
        GROUP BY p.idir
        ORDER BY request_count DESC
        LIMIT 3
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Conditional because IN () with no placeholders is a syntax error, not an
    // empty result.
    $topAdminPeople = [];
    if (!empty($topAdmins)) {
        $adminIdirs = array_column($topAdmins, 'completed_by_idir');
        $ph = implode(',', array_fill(0, count($adminIdirs), '?'));
        $paStmt = $db->prepare("SELECT idir, name, preferred_name, last_name, title, profile_image FROM people WHERE idir IN ($ph)");
        $paStmt->execute($adminIdirs);
        foreach ($paStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $topAdminPeople[$p['idir']] = $p;
        }
    }

    return [
        'topAdmins'      => $topAdmins,
        'topAdminPeople' => $topAdminPeople,
    ];
}

/**
 * @param array{topAdmins: list<array<string, mixed>>, topAdminPeople: array<string, array<string, mixed>>} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderTopAdministrators(array $data, array $ctx): void
{
    if (empty($data['topAdmins'])) {
        return;
    }
    ?>
    <div class="card">
        <div class="card-header">
            <h2 class="h6 mb-0">Top Administrators <span class="text-body-secondary small fw-normal">(12 months)</span><?= docInfoIcon('docs/guides/analytics-and-reports.md', 'About analytics and reports') ?></h2>
        </div>
        <div class="card-body">
            <div class="row g-3">
            <?php $rank = 0; foreach ($data['topAdmins'] as $admin) :
                $rank++;
                $aIdir = $admin['completed_by_idir'];
                $aCount = (int)$admin['request_count'];
                $ap = $data['topAdminPeople'][$aIdir] ?? null;
                if (!$ap) {
                    continue;
                }
                $medalColor = dashboardMedalColor($rank);
                ?>
            <div class="col">
                <a href="<?= $ctx['base'] ?>/person.php?id=<?= urlencode($aIdir) ?>" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                    <div class="card-body text-center py-3 d-flex flex-column align-items-center justify-content-end">
                        <?php if ($rank <= 3) : ?>
                            <div class="rounded-circle bg-<?= $medalColor ?>-subtle text-<?= $medalColor ?>-emphasis d-inline-flex align-items-center justify-content-center fw-bold mb-1" style="width: 2rem; height: 2rem;"><?= $rank ?><sup class="ms-0" style="font-size: 0.55em;"><?= dashboardRankSuffix($rank) ?></sup></div>
                        <?php endif; ?>
                        <?php if (!empty($ap['profile_image'])) : ?>
                            <img src="<?= $ctx['base'] ?>/profile-image.php?id=<?= urlencode($aIdir) ?>" alt="" class="rounded-circle mb-1" width="48" height="48" style="object-fit: cover;">
                        <?php else : ?>
                            <div class="mb-1"><?= profilePlaceholder(displayName($ap), 48) ?></div>
                        <?php endif; ?>
                        <div class="fw-semibold text-body small"><?= htmlspecialchars(displayName($ap)) ?></div>
                        <div class="mt-1">
                            <span class="badge bg-primary-subtle text-primary-emphasis rounded-pill"><?= $aCount ?></span>
                            <span class="text-body-secondary small">requests</span>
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
