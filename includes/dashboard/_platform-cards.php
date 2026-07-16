<?php

/**
 * Learning platforms widget (#264) — LearningHUB / PSA Learning System / Moodle.
 *
 * Extracted from index.php: the $cardCounts query at 119-133, the three cards at
 * 805-853.
 *
 * Deliberate changes from the original:
 *   - The outer `row g-3 mb-5` loses its mb-5; the dispatcher's grid column owns
 *     the spacing. The `row g-3` itself stays — the three cards are the widget's
 *     own layout, not a wrapper the dispatcher duplicates.
 *   - The query's comment claimed these counts fed "platform and feature
 *     sections". They never fed the features card, which counts newsletters,
 *     reviews and docs of its own; only the three cards below read $cardCounts.
 *     The moodle rationale below is the original's, unchanged.
 *   - index.php's line 814 link is still missing rel="noopener" alongside its
 *     target="_blank" — preserved as-is so this stays an extraction. Worth a
 *     follow-up, but not a silent one buried in a move.
 */

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{cardCounts: array<string, mixed>}
 */
function dashboardLoadPlatformCards(PDO $db, array $ctx): array
{
    // Card counts for the three platform cards (single query).
    // moodle_courses now counts Active courses linked to the 'moodle' hosting
    // platform via the courses_hosting_platforms junction (the scalar
    // courses.hosting_platform column was replaced by a MULTI-select junction).
    /** @var array<string, mixed> $cardCounts */
    $cardCounts = $db->query("
        SELECT
            SUM(CASE WHEN hub_published = 1 AND status = 'Active' THEN 1 ELSE 0 END) as hub_courses,
            SUM(CASE WHEN platform = 'PSA Learning System' AND status = 'Active' THEN 1 ELSE 0 END) as psals_courses,
            (
                SELECT COUNT(*) FROM courses c
                WHERE c.status = 'Active'
                  AND EXISTS (
                      SELECT 1 FROM courses_hosting_platforms j
                      JOIN hosting_platforms hp ON hp.id = j.hosting_platform_id
                      WHERE j.course_id = c.course_id AND hp.slug = 'moodle'
                  )
            ) as moodle_courses
        FROM courses
    ")->fetch();

    return ['cardCounts' => $cardCounts];
}

/**
 * @param array{cardCounts: array<string, mixed>} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderPlatformCards(array $data, array $ctx): void
{
    ?>
    <div class="row g-3">
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-header">
                    <h3 class="h5 mb-0">Learning<strong>HUB</strong> <span class="badge bg-secondary-subtle text-body-emphasis fs-5"><?= (int)$data['cardCounts']['hub_courses'] ?> courses</span></h3>
                </div>
                <div class="card-body">
                    <p>The PSA Corporate Learning Branch and its partners offer hundreds of courses, available to all BCPS employees. The Learning<strong>HUB</strong> is the place to see that full catalogue of corporate offerings.</p>
                    <h4 class="h6 fw-bold">Not sure where to start?</h4>
                    <p class="mb-0">Get the details on <a href="https://corporatelearning.gww.gov.bc.ca/learninghub/foundational-corporate-learning/" target="_blank">Mandatory and Foundational learning</a> for all employees and people leaders in their first year and beyond.</p>
                </div>
                <div class="card-footer">
                    <a href="https://corporatelearning.gww.gov.bc.ca/learninghub/" class="btn btn-outline-primary" target="_blank" rel="noopener">
                        <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i> Visit the Learning<strong>HUB</strong>
                    </a>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-header">
                    <h3 class="h5 mb-0">PSA Learning System (ELM) <span class="badge bg-secondary-subtle text-body-emphasis fs-5"><?= (int)$data['cardCounts']['psals_courses'] ?> courses</span></h3>
                </div>
                <div class="card-body">
                    <p class="mb-0">The PSA Learning System, also known as "ELM," is the BC Gov's primary course registration system and provides a learning record for employees.</p>
                </div>
                <div class="card-footer">
                    <a href="https://learning.gov.bc.ca/CHIPSPLM/signon.html" class="btn btn-outline-primary" target="_blank" rel="noopener">
                        <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i> Visit PSA Learning System
                    </a>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-header">
                    <h3 class="h5 mb-0">PSA Moodle <span class="badge bg-secondary-subtle text-body-emphasis fs-5"><?= (int)$data['cardCounts']['moodle_courses'] ?> courses</span></h3>
                </div>
                <div class="card-body">
                    <p class="mb-0">PSA Moodle is a virtual learning environment that hosts several different courses, including Curated Pathways and Micro-learning. We self-manage PSA Moodle on the BC Gov Private Cloud and it is fully integrated with PSA Learning System (ELM) via Datamart API endpoints.</p>
                </div>
                <div class="card-footer">
                    <a href="https://learning.gww.gov.bc.ca/login/index.php" class="btn btn-outline-primary" target="_blank" rel="noopener">
                        <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i> Visit PSA Moodle
                    </a>
                </div>
            </div>
        </div>
    </div>
    <?php
}
