<?php

/**
 * Top facilitators widget (#264).
 *
 * Extracted from index.php: the two queries at 906-934 and the card at
 * 1034-1076. Those sat ~130 lines apart, on opposite sides of the page's other
 * leaderboards, with the `if (!empty($topFacil))` guard between them — the
 * arrangement this refactor exists to end.
 *
 * Deliberate changes from the original:
 *   - The col-lg-6 wrapper and the card's mb-3 are gone. The card shared that
 *     column with the classes-facilitated chart; both are width-6 widgets now,
 *     so the dispatcher supplies the column and the row's g-4 the spacing.
 *   - The inline medal-colour and rank-suffix match expressions defer to
 *     dashboardMedalColor()/dashboardRankSuffix(), which four leaderboards
 *     duplicated pre-#264.
 *
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{topFacil: array<string, int>, topFacilPeople: array<string, array<string, mixed>>}
 */
function dashboardLoadTopFacilitators(PDO $db, array $ctx): array
{
    $topFacilitators = $db->query("
        SELECT p.idir, COUNT(DISTINCT cp.class_id) AS class_count
        FROM classes_people cp
        JOIN people p ON p.id = cp.person_id
        JOIN classes c ON c.class_id = cp.class_id
        WHERE cp.role = 'Facilitator'
          AND cp.ended_at IS NULL
          AND c.status IN ('Active', 'Closed')
          AND c.start_date >= date('now', '-12 months')
        GROUP BY p.idir
        ORDER BY class_count DESC
        LIMIT 3
    ")->fetchAll(PDO::FETCH_ASSOC);

    $topFacil = [];
    foreach ($topFacilitators as $row) {
        $topFacil[$row['idir']] = (int)$row['class_count'];
    }

    // Conditional because IN () with no placeholders is a syntax error, not an
    // empty result.
    $topFacilPeople = [];
    if (!empty($topFacil)) {
        $idirList = array_keys($topFacil);
        $ph = implode(',', array_fill(0, count($idirList), '?'));
        $pfStmt = $db->prepare("SELECT idir, name, preferred_name, last_name, title, profile_image FROM people WHERE idir IN ($ph)");
        $pfStmt->execute($idirList);
        foreach ($pfStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $topFacilPeople[$p['idir']] = $p;
        }
    }

    return [
        'topFacil'       => $topFacil,
        'topFacilPeople' => $topFacilPeople,
    ];
}

/**
 * @param array{topFacil: array<string, int>, topFacilPeople: array<string, array<string, mixed>>} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderTopFacilitators(array $data, array $ctx): void
{
    if (empty($data['topFacil'])) {
        return;
    }
    ?>
    <div class="card">
        <div class="card-header">
            <h2 class="h6 mb-0">Top Facilitators <span class="text-body-secondary small fw-normal">(12 months)</span><?= docInfoIcon('docs/guides/analytics-and-reports.md', 'About analytics and reports') ?></h2>
        </div>
        <div class="card-body">
            <div class="row g-3">
            <?php $rank = 0; foreach ($data['topFacil'] as $fIdir => $fCount) :
                $rank++;
                $fp = $data['topFacilPeople'][$fIdir] ?? null;
                if (!$fp) {
                    continue;
                }
                $medalColor = dashboardMedalColor($rank);
                ?>
            <div class="col">
                <a href="<?= $ctx['base'] ?>/person.php?id=<?= urlencode($fIdir) ?>" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                    <div class="card-body text-center py-3 d-flex flex-column align-items-center justify-content-end">
                        <?php if ($rank <= 3) : ?>
                            <div class="rounded-circle bg-<?= $medalColor ?>-subtle text-<?= $medalColor ?>-emphasis d-inline-flex align-items-center justify-content-center fw-bold mb-1" style="width: 2rem; height: 2rem;"><?= $rank ?><sup class="ms-0" style="font-size: 0.55em;"><?= dashboardRankSuffix($rank) ?></sup></div>
                        <?php endif; ?>
                        <?php if (!empty($fp['profile_image'])) : ?>
                            <img src="<?= $ctx['base'] ?>/profile-image.php?id=<?= urlencode($fIdir) ?>" alt="" class="rounded-circle mb-1" width="48" height="48" style="object-fit: cover;">
                        <?php else : ?>
                            <div class="mb-1"><?= profilePlaceholder(displayName($fp), 48) ?></div>
                        <?php endif; ?>
                        <div class="fw-semibold text-body small"><?= htmlspecialchars(displayName($fp)) ?></div>
                        <div class="mt-1">
                            <span class="badge bg-primary-subtle text-primary-emphasis rounded-pill"><?= $fCount ?></span>
                            <span class="text-body-secondary small">classes</span>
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
