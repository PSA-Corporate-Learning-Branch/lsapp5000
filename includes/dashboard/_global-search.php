<?php

/**
 * Global search widget (#264) — extracted from index.php lines 315–332.
 *
 * No queries: the form GETs /search.php, which owns the FTS5 work. The loader
 * exists only to satisfy the load/render contract every widget file follows.
 *
 * The search box keeps its old col-xl-4 col-md-6 span, but as an *inner* row
 * inside the column the dispatcher hands us rather than a row of its own in
 * container-fluid. A full-width search bar is a different control — it reads as
 * the page's primary action instead of one card among many — so the width and
 * the centering have to survive the move to a col-12 widget slot. The outer
 * row's mb-3 is gone: the dispatcher's g-4 gutters own inter-widget spacing now.
 */

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{}
 */
function dashboardLoadGlobalSearch(PDO $db, array $ctx): array
{
    return [];
}

/**
 * @param array{} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderGlobalSearch(array $data, array $ctx): void
{
    ?>
    <div class="row g-3 justify-content-center">
        <div class="col-xl-4 col-md-6">
            <div class="card bg-dark-subtle">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center small text-body-secondary mb-2">
                        <span>Global search</span>
                        <?= docInfoIcon('docs/guides/admin/search.md', 'About global search') ?>
                    </div>
                    <form method="get" action="<?= $ctx['base'] ?>/search.php" role="search">
                        <div class="input-group input-group-lg">
                            <span class="input-group-text border-end-0"><i class="bi bi-search text-body-secondary" aria-hidden="true"></i></span>
                            <input type="search" name="q" class="form-control border-start-0" placeholder="Search courses, people, classes&hellip;" aria-label="Search">
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php
}
