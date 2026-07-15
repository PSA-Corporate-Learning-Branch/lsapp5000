<?php

/**
 * Dashboard widget: ed-card — "Executive Director" (#264).
 *
 * Extracted from index.php lines 541-571.
 *
 * No query of its own: the ED comes from dashboardLoadDirectors(), which is
 * memoized so that running this widget alongside team-cards still costs the one
 * query the pre-#264 $dirStmt loop cost.
 *
 * The card must not stretch across a width-12 column — one person's headshot
 * billboarded across 1140px is not the design — so the pre-#264
 * `.justify-content-center` > `.col-xl-4.col-md-6` centring is kept, demoted to
 * an INNER row. Only the outer row's margins go, since the dispatcher's column
 * and the layout row's gutters replace them.
 *
 * The inner row is not cosmetic pedantry over an mx-auto + max-width: nesting
 * col-xl-4 inside the dispatcher's col-12 reproduces the original's width to the
 * pixel at every breakpoint, because the row's negative margins and the column's
 * padding cancel. A hand-picked max-width would silently be ~20px off at xl and
 * ~40px at md. _global-search.php centres the same way.
 */

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{executiveDirector: array<string, mixed>|null}
 */
function dashboardLoadEdCard(PDO $db, array $ctx): array
{
    return ['executiveDirector' => dashboardLoadDirectors($db)['executiveDirector']];
}

/**
 * @param array{executiveDirector?: array<string, mixed>|null} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderEdCard(array $data, array $ctx): void
{
    $executiveDirector = $data['executiveDirector'] ?? null;
    if (!$executiveDirector) {
        return;
    }

    $base = $ctx['base'];
    ?>
    <div class="row g-3 justify-content-center">
        <div class="col-xl-4 col-md-6">
            <div class="card h-100 bg-body-tertiary">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center gap-4">
                        <a href="<?= $base ?>/person.php?id=<?= urlencode($executiveDirector['idir']) ?>" class="flex-shrink-0" aria-hidden="true" tabindex="-1">
                            <?php if (!empty($executiveDirector['profile_image'])) : ?>
                                <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($executiveDirector['idir']) ?>"
                                     alt="<?= htmlspecialchars(displayName($executiveDirector)) ?>"
                                     class="rounded-circle" width="96" height="96" style="object-fit: cover;">
                            <?php else : ?>
                                <?= profilePlaceholder(displayName($executiveDirector), 96) ?>
                            <?php endif; ?>
                        </a>
                        <div>
                            <span class="badge bg-secondary-subtle text-body-emphasis fs-6 mb-1">Executive Director</span>
                            <h2 class="h5 mb-0">
                                <a href="<?= $base ?>/person.php?id=<?= urlencode($executiveDirector['idir']) ?>" class="text-decoration-none"><?= htmlspecialchars(displayName($executiveDirector)) ?></a>
                            </h2>
                            <?php if ($executiveDirector['title']) : ?>
                                <div class="text-body-secondary"><?= htmlspecialchars($executiveDirector['title']) ?></div>
                            <?php endif; ?>
                            <div class="text-body-secondary small mt-1">Corporate Learning Branch</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php
}
