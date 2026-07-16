<?php

/**
 * Top learning partners widget (#264).
 *
 * Extracted from index.php lines 660-703: the $topPartners query (660-668), the
 * card (670-703), and the partner-count query that pre-#264 sat inside the
 * card-footer markup at 695-696. That second query is why the load/render split
 * matters here — rendering the footer used to mean running a COUNT, so the
 * markup could not be exercised without a database.
 *
 * Deliberate changes from the original:
 *   - The outer card's mb-5 is gone; the dispatcher's row supplies g-4 gutters.
 *   - Both queries now run in the loader. Same two queries, same order.
 */

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{topPartners: list<array<string, mixed>>, otherPartnerCount: int}
 */
function dashboardLoadTopPartners(PDO $db, array $ctx): array
{
    $topPartners = $db->query("
        SELECT p.id, p.name, p.description, COUNT(c.course_id) as course_count
        FROM partners p
        JOIN courses c ON c.learninghub_partner_id = p.id AND c.status = 'Active' AND c.hub_published = 1
        WHERE p.status = 'active' AND p.name != 'Unknown' AND p.name != 'PSA Corporate Learning Branch'
        GROUP BY p.id
        ORDER BY course_count DESC
        LIMIT 4
    ")->fetchAll();

    $totalPartnerCount = (int)$db->query("SELECT COUNT(*) FROM partners WHERE status = 'active' AND name != 'Unknown'")->fetchColumn();

    // The bare 1 is PSA Corporate Learning Branch: the total counts it, the
    // $topPartners query excludes it by name, so neither the four cards above
    // nor this remainder should claim it.
    $otherPartnerCount = $totalPartnerCount - 1 - count($topPartners);

    return [
        'topPartners'       => $topPartners,
        'otherPartnerCount' => $otherPartnerCount,
    ];
}

/**
 * @param array{topPartners: list<array<string, mixed>>, otherPartnerCount: int} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderTopPartners(array $data, array $ctx): void
{
    if (empty($data['topPartners'])) {
        return;
    }
    ?>
    <div class="card">
        <div class="card-header">
            <h3 class="h4 mb-2"><i class="bi bi-building me-1" aria-hidden="true"></i> Top 4 Corporate Learning Partners<?= docInfoIcon('docs/guides/partners.md', 'About Learning Partners') ?></h3>
            <p class="text-body-secondary mb-0">In the BC Public Service, corporate learning is a shared space. Corporate learning partners are all committed to offering learning, development and growth opportunities for all our employees.</p>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <?php foreach ($data['topPartners'] as $tp) : ?>
                <div class="col-md-3">
                    <a href="<?= $ctx['base'] ?>/courses.php?partners[]=<?= (int)$tp['id'] ?>" class="card text-decoration-none h-100 border-0 bg-body-tertiary">
                        <div class="card-body py-3">
                            <div class="fw-semibold text-body mb-1"><?= htmlspecialchars($tp['name']) ?></div>
                            <?php if ($tp['description']) : ?>
                            <p class="small text-body-secondary mb-2"><?= htmlspecialchars(mb_strimwidth($tp['description'], 0, 100, '...')) ?></p>
                            <?php endif; ?>
                            <span class="badge bg-secondary-subtle text-body-emphasis fs-6"><?= $tp['course_count'] ?> courses</span>
                        </div>
                    </a>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="card-footer">
            <a href="<?= $ctx['base'] ?>/partners/" class="text-decoration-none small"><i class="bi bi-building me-1" aria-hidden="true"></i>All Corporate Learning Partners <?php if ($data['otherPartnerCount'] > 0) :
                ?><span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill"><?= $data['otherPartnerCount'] ?> more</span><?php
                     endif; ?></a>
        </div>
    </div>
    <?php
}
