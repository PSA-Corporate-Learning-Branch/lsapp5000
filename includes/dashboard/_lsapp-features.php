<?php

/**
 * LSApp features widget (#264) — Emailer / Resource Reviews / Documentation.
 *
 * Extracted from index.php: the three counts at 134-143, the card at 855-902.
 *
 * Deliberate changes from the original:
 *   - The outer card's mb-5 is gone; the dispatcher's grid column owns spacing.
 *     The inner `row g-3` of three cards is the widget's own layout and stays.
 *   - The newsletter count goes through getNewsletterDb() instead of a hand-rolled
 *     `new PDO('sqlite:' . STORAGE_DIR . 'newsletters.db')`. Same file (the
 *     NEWSLETTER_DB_PATH default), and it still throws rather than fatals when the
 *     database is absent, so the try/catch below catches exactly what it caught
 *     before. The connection is no longer nulled afterwards because getSecondaryDb
 *     memoizes it for the request — closing a shared handle would break the next
 *     caller.
 *
 * The count is deliberately caught, not surfaced: newsletters.db is a separate
 * database that need not exist, and a dashboard tile is not the place to learn so.
 */

require_once __DIR__ . '/../newsletter_db.php';

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{newsletterCount: int, reviewCount: int, docsCount: int}
 */
function dashboardLoadLsappFeatures(PDO $db, array $ctx): array
{
    $reviewCount = (int)$db->query("SELECT COUNT(*) FROM resource_reviews")->fetchColumn();
    $docsCount = (int)$db->query("SELECT COUNT(*) FROM github_docs")->fetchColumn();

    $newsletterCount = 0;
    try {
        $newsletterCount = (int)getNewsletterDb()->query("SELECT COUNT(*) FROM newsletters")->fetchColumn();
    } catch (\Exception $e) {
        // Newsletter DB may not exist
    }

    return [
        'newsletterCount' => $newsletterCount,
        'reviewCount'     => $reviewCount,
        'docsCount'       => $docsCount,
    ];
}

/**
 * No empty guard: the three cards describe features that exist whether or not
 * anything has been created in them yet, so a zero badge is the honest output.
 *
 * @param array{newsletterCount: int, reviewCount: int, docsCount: int} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderLsappFeatures(array $data, array $ctx): void
{
    ?>
    <div class="card">
        <div class="card-header">
            <h2 class="h5 mb-0">LSApp Features</h2>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-4">
                    <div class="card h-100 bg-body-tertiary-subtle">
                        <div class="card-header">
                            <h3 class="h6 mb-0"><i class="bi bi-envelope me-1" aria-hidden="true"></i> Emailer <span class="badge bg-secondary-subtle text-body-emphasis fs-6"><?= $data['newsletterCount'] ?> newsletters</span></h3>
                        </div>
                        <div class="card-body">
                            <p class="small text-body-secondary mb-0">Newsletter campaigns, subscriber management, and automated email notifications via CHES.</p>
                        </div>
                        <div class="card-footer">
                            <a href="<?= $ctx['base'] ?>/newsletters/" class="small text-decoration-none">Manage newsletters and campaigns</a>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card h-100 bg-body-tertiary-subtle">
                        <div class="card-header">
                            <h3 class="h6 mb-0"><i class="bi bi-clipboard-check me-1" aria-hidden="true"></i> Resource Reviews <span class="badge bg-secondary-subtle text-body-emphasis fs-6"><?= $data['reviewCount'] ?> reviews</span></h3>
                        </div>
                        <div class="card-body">
                            <p class="small text-body-secondary mb-0">Evaluate learning resources against the BCPS Corporate Learning Framework principles.</p>
                        </div>
                        <div class="card-footer">
                            <a href="<?= RESOURCE_REVIEW_BASE_PATH ?>/" class="small text-decoration-none">Create or view resource reviews</a>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card h-100 bg-body-tertiary-subtle">
                        <div class="card-header">
                            <h3 class="h6 mb-0"><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i> Documentation <span class="badge bg-secondary-subtle text-body-emphasis fs-6"><?= $data['docsCount'] ?> docs</span></h3>
                        </div>
                        <div class="card-body">
                            <p class="small text-body-secondary mb-0">Guides, technical reference, and assessment documents for CLB tools and systems.</p>
                        </div>
                        <div class="card-footer">
                            <a href="<?= $ctx['base'] ?>/documentation/" class="small text-decoration-none">Browse documentation</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php
}
