    </main>

    <?php /*
     * Persistent polite live region for status announcements after htmx swaps
     * (WCAG 4.1.3). Empty on load (so nothing is announced on page load); its
     * text is updated out-of-band by htmxAnnounce() (includes/helpers.php) when
     * an htmx response carries an hx-swap-oob update targeting #a11y-live.
     */ ?>
    <div id="a11y-live" role="status" aria-live="polite" class="visually-hidden"></div>

<?php
// Load footer links (graceful if tables don't exist yet)
$footerCategories = [];
$footerLinks = [];
try {
    if (isset($db)) {
        $footerCategories = $db->query("SELECT * FROM link_categories ORDER BY sort_order, name")->fetchAll(PDO::FETCH_ASSOC);
        $footerLinks = $db->query("SELECT * FROM links ORDER BY sort_order, title")->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    // Tables may not exist yet — skip footer links
}

$footerHasLinks = !empty($footerCategories) && !empty($footerLinks);

if ($footerHasLinks) {
    // Build tree: top-level categories with children and links
    $topCats = [];
    $childCats = [];
    $linksByCat = [];

    foreach ($footerLinks as $link) {
        $linksByCat[$link['category_id']][] = $link;
    }
    foreach ($footerCategories as $cat) {
        if ($cat['parent_id']) {
            $childCats[$cat['parent_id']][] = $cat;
        } else {
            $topCats[] = $cat;
        }
    }

    // Calculate column class based on number of top-level categories
    $colCount = count($topCats);
    $colClass = match (true) {
        $colCount <= 2 => 'col-md-6',
        $colCount === 3 => 'col-md-4',
        $colCount === 4 => 'col-md-3',
        default => 'col-lg-3 col-md-4',
    };

    $isSuper = function_exists('isAdmin') && isAdmin();
    $footerBase = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
}

$footerNav = [
    'Courses' => [
        ['Course Catalog', '/courses.php'],
        ['Course Changes', '/course-changes/'],
        ['Course Team Roles', '/course_roles.php'],
        ['Classes', '/classes.php'],
    ],
    'Colleagues' => [
        ['All People', '/people.php'],
        ['CLB Teams', '/teams.php'],
        ['Corporate Partners', '/partners/'],
        ['Development Partners', '/partners-development/'],
    ],
    'More' => [
        ['Functions', '/function-map.php'],
        ['Emailer', '/newsletters/'],
        ['Taxonomy', '/taxonomy.php'],
        ['Venues', '/venues.php']
    ],
];
$footerBase = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
$footerIsSuper = function_exists('isAdmin') && isAdmin();
?>

<footer class="border-top mt-5 pt-4 pb-3 bg-body-tertiary">
    <div class="container-fluid px-4">
        <div class="row g-4">
            <!-- Branding -->
            <div class="col-lg-3 col-md-4 mb-3 mb-md-0 text-center">
                <img src="<?= $footerBase ?>/assets/img/wiw.svg" alt="BC Public Service" class="mb-3" style="height: 80px;">
                <div class="fs-5 fw-semibold text-body">Corporate Learning Branch</div>
                <div class="fs-6 text-body-secondary">Leadership, Learning &amp; Culture</div>
                <div class="fs-6 text-body-secondary mb-3">BC Public Service Agency</div>
                <address class="text-body-secondary mb-0" style="font-style: normal;">
                    King&rsquo;s Printer Building<br>
                    563 Superior Street<br>
                    Victoria, BC&ensp;V8V 0C5
                </address>
            </div>

            <!-- Links -->
            <div class="col-lg-9 col-md-8">
                <!-- Navigation -->
                <div class="row g-4 mb-4">
                    <?php foreach ($footerNav as $section => $items) : ?>
                    <div class="col-md-4 col-6">
                        <h2 class="h6 fw-semibold mb-2"><?= $section ?></h2>
                        <ul class="list-unstyled small">
                            <?php foreach ($items as [$label, $path]) : ?>
                            <li class="mb-1"><a href="<?= $footerBase . $path ?>" class="text-body-secondary text-decoration-none"><?= $label ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php endforeach; ?>
                </div>

                <?php if ($footerHasLinks) : ?>
                <!-- Managed Links -->
                <h2 class="h6 fw-semibold mb-2">External Resources</h2>
                <div class="row g-4">
                    <?php foreach ($topCats as $cat) :
                        $catLinks = $linksByCat[$cat['id']] ?? [];
                        $children = $childCats[$cat['id']] ?? [];
                        ?>
                    <div class="<?= $colClass ?>">
                        <div class="bg-dark-subtle p-3 rounded">
                            <h2 class="h6 fw-semibold mb-2"><?= htmlspecialchars($cat['name']) ?></h2>
                            <?php if (!empty($catLinks)) : ?>
                            <ul class="list-unstyled small mb-2">
                                <?php foreach ($catLinks as $link) : ?>
                                <li class="mb-1">
                                    <a href="<?= htmlspecialchars($link['url']) ?>" class="text-body-secondary text-decoration-none" target="_blank" rel="noopener"><?= htmlspecialchars($link['title']) ?></a>
                                    <?php if ($link['description']) : ?>
                                        <span class="text-body-tertiary d-none d-lg-inline"> &mdash; <?= htmlspecialchars($link['description']) ?></span>
                                    <?php endif; ?>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                            <?php endif; ?>

                            <?php foreach ($children as $child) :
                                $childLinks = $linksByCat[$child['id']] ?? [];
                                if (empty($childLinks)) {
                                    continue;
                                }
                                ?>
                            <details class="mb-2">
                                <summary class="small text-body-secondary fw-semibold" style="cursor: pointer;"><?= htmlspecialchars($child['name']) ?></summary>
                                <ul class="list-unstyled small mt-1 ps-2">
                                    <?php foreach ($childLinks as $link) : ?>
                                    <li class="mb-1">
                                        <a href="<?= htmlspecialchars($link['url']) ?>" class="text-body-secondary text-decoration-none" target="_blank" rel="noopener"><?= htmlspecialchars($link['title']) ?></a>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                            </details>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="border-top mt-3 pt-3 d-flex justify-content-center align-items-center gap-3">
            <?php if ($footerIsSuper) : ?>
                <a href="<?= $footerBase ?>/links/" class="small text-body-secondary text-decoration-none"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Manage Links</a>
            <?php endif; ?>
            <a href="<?= $footerBase ?>/documentation/" class="small text-body-secondary text-decoration-none"><i class="bi bi-book me-1" aria-hidden="true"></i>Documentation</a>
        </div>
    </div>
</footer>

<script>document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function(el){new bootstrap.Tooltip(el)})</script>
<script src="<?= $footerBase ?>/assets/js/doc-help.js?v=<?= @filemtime(__DIR__ . '/../assets/js/doc-help.js') ?: '0' ?>" defer></script>
<?php if (function_exists('canViewPageFeedback') && canViewPageFeedback()) : ?>
<?php require_once __DIR__ . '/page_feedback_service.php'; ?>
<link rel="stylesheet" href="<?= $footerBase ?>/assets/css/page-feedback.css">
<?php
$pageFeedbackRequestUri = $_SERVER['REQUEST_URI'] ?? '/';
$pageFeedbackPath = parse_url($pageFeedbackRequestUri, PHP_URL_PATH) ?: '/';
if (str_ends_with($pageFeedbackPath, '/documentation/github-doc.php')) {
    $pageFeedbackDocPath = pageFeedbackDocPathValue($pageFeedbackRequestUri);
    if ($pageFeedbackDocPath !== null) {
        $pageFeedbackPath .= '?path=' . $pageFeedbackDocPath;
    }
} else {
    $pageFeedbackTab = pageFeedbackQueryParamValue($pageFeedbackRequestUri, 'tab');
    if ($pageFeedbackTab !== null) {
        $pageFeedbackPath .= '?tab=' . $pageFeedbackTab;
    }
}
$pageFeedbackAcceptingNew = pageFeedbackIsAcceptingNew();
$pageFeedbackClosedMessage = $pageFeedbackAcceptingNew ? '' : pageFeedbackClosedMessage();
$pageFeedbackCanCreate = canCreatePageFeedback() && $pageFeedbackAcceptingNew;
?>
<div id="pageFeedbackRoot"
     data-api-url="<?= htmlspecialchars($footerBase . '/feedback/api.php') ?>"
     data-page-path="<?= htmlspecialchars($pageFeedbackPath) ?>"
     data-page-url="<?= htmlspecialchars((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . ($_SERVER['REQUEST_URI'] ?? '/')) ?>"
     data-page-title="<?= htmlspecialchars($page_title ?? '') ?>"
     data-current-user="<?= htmlspecialchars((string)getAuthenticatedUser()) ?>"
     data-can-create="<?= $pageFeedbackCanCreate ? '1' : '0' ?>"
     data-can-moderate="<?= canModeratePageFeedback() ? '1' : '0' ?>"
     data-accepting-new="<?= $pageFeedbackAcceptingNew ? '1' : '0' ?>">
    <?php if ($pageFeedbackAcceptingNew) : ?>
    <button type="button"
            class="btn btn-primary rounded-pill shadow page-feedback-launcher"
            id="pageFeedbackLauncher"
            data-bs-toggle="offcanvas"
            data-bs-target="#pageFeedbackPanel"
            aria-controls="pageFeedbackPanel">
        <i class="bi bi-chat-square-text me-1" aria-hidden="true"></i>Feedback
    </button>
    <?php else : ?>
    <button type="button"
            class="btn btn-secondary rounded-pill shadow page-feedback-launcher page-feedback-launcher-paused"
            id="pageFeedbackLauncher"
            aria-disabled="true"
            title="<?= htmlspecialchars($pageFeedbackClosedMessage) ?>">
        <i class="bi bi-pause-circle me-1" aria-hidden="true"></i>Feedback paused
    </button>
    <?php endif; ?>

    <div class="page-feedback-review-banner" id="pageFeedbackReviewBanner" hidden role="status" aria-live="polite" data-bs-theme="dark">
        <span class="me-2"><i class="bi bi-pin-map me-1" aria-hidden="true"></i>Review mode</span>
        <span class="text-body-secondary me-3">Click anywhere on the page to drop a pin.</span>
        <button type="button" class="btn btn-sm btn-outline-light" id="pageFeedbackReviewBannerCancel">Cancel</button>
    </div>

    <aside class="offcanvas offcanvas-end" tabindex="-1" id="pageFeedbackPanel" aria-labelledby="pageFeedbackPanelLabel" role="complementary">
        <div class="offcanvas-header">
            <h2 class="offcanvas-title h5 mb-0" id="pageFeedbackPanelLabel">Page Feedback</h2>
            <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
        </div>
        <div class="offcanvas-body d-flex flex-column gap-3">
            <p class="text-body-secondary small mb-0">Spotted a bug or have an idea? Leave feedback about this page, or pin a note to the exact spot. Existing notes for this page are listed below. <a href="<?= $footerBase ?>/documentation/github-doc.php?path=<?= urlencode('docs/guides/page-feedback.md') ?>" target="_blank" rel="noopener">Read the Page Feedback guide<i class="bi bi-box-arrow-up-right ms-1 small" aria-hidden="true"></i></a></p>
            <?php if (canCreatePageFeedback()) : ?>
            <div class="d-grid gap-2">
                <button type="button" class="btn btn-primary" id="pageFeedbackLeave">
                    <i class="bi bi-chat-square-text me-1" aria-hidden="true"></i>Leave feedback
                </button>
                <button type="button" class="btn btn-outline-primary" id="pageFeedbackToggleMode">
                    <i class="bi bi-pin-map me-1" aria-hidden="true"></i>Pin the exact spot
                </button>
            </div>
            <div class="small text-body-secondary" id="pageFeedbackModeHint" hidden>Click anywhere on the page to drop a pin.</div>
            <details class="small page-feedback-guidance">
                <summary class="text-body-secondary">How to write helpful feedback</summary>
                <div class="mt-2">
                    <p class="mb-1">Tell us whether it's a <strong>bug</strong> or an <strong>idea</strong>:</p>
                    <ul class="mb-1 ps-3">
                        <li><strong>Bug</strong> — what you did, what you expected, and what actually happened. Add a screenshot if you can (attach it on the thread after saving).</li>
                        <li><strong>Idea</strong> — the problem you're trying to solve, not just the fix you have in mind.</li>
                    </ul>
                    <p class="mb-0 text-body-secondary">One issue per note keeps things easy to track.</p>
                </div>
            </details>
            <?php endif; ?>
            <div class="border-top pt-3">
                <div class="d-flex flex-column gap-1 mb-2 small">
                    <div class="form-check form-switch mb-0">
                        <input class="form-check-input" type="checkbox" id="pageFeedbackHidePins">
                        <label class="form-check-label" for="pageFeedbackHidePins">Hide pins on page</label>
                    </div>
                    <div class="form-check form-switch mb-0">
                        <input class="form-check-input" type="checkbox" id="pageFeedbackMineOnly">
                        <label class="form-check-label" for="pageFeedbackMineOnly">Show only my feedback</label>
                    </div>
                    <div class="form-check form-switch mb-0">
                        <input class="form-check-input" type="checkbox" id="pageFeedbackShowResolved">
                        <label class="form-check-label" for="pageFeedbackShowResolved">Include resolved/closed</label>
                    </div>
                </div>
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <strong class="small text-uppercase">Notes On This Page</strong>
                    <span class="badge text-bg-secondary" id="pageFeedbackCount">0</span>
                </div>
                <div id="pageFeedbackList" class="list-group list-group-flush small"></div>
            </div>
            <div class="mt-auto pt-3 border-top">
                <a href="<?= $footerBase ?>/feedback/index.php" class="btn btn-sm btn-outline-secondary">Open Review Dashboard</a>
            </div>
        </div>
    </aside>

    <div class="modal fade" id="pageFeedbackCreateModal" tabindex="-1" aria-labelledby="pageFeedbackCreateModalLabel" aria-hidden="true" inert>
        <div class="modal-dialog">
            <div class="modal-content">
                <form id="pageFeedbackCreateForm">
                    <div class="modal-header">
                        <h2 class="modal-title h5 mb-0" id="pageFeedbackCreateModalLabel">New Page Feedback</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="page_url">
                        <input type="hidden" name="page_path">
                        <input type="hidden" name="page_title">
                        <input type="hidden" name="selector">
                        <input type="hidden" name="selector_text">
                        <input type="hidden" name="selector_hash">
                        <input type="hidden" name="anchor_text_before">
                        <input type="hidden" name="anchor_text_after">
                        <input type="hidden" name="x">
                        <input type="hidden" name="y">
                        <input type="hidden" name="anchor_offset_x">
                        <input type="hidden" name="anchor_offset_y">
                        <input type="hidden" name="anchor_strategies">
                        <input type="hidden" name="viewport_width">
                        <input type="hidden" name="viewport_height">
                        <input type="hidden" name="scroll_x">
                        <input type="hidden" name="scroll_y">

                        <div class="mb-3 page-feedback-guidance">
                            <p class="small text-body-secondary mb-1">
                                <i class="bi bi-info-circle me-1" aria-hidden="true"></i>Start your title with <strong>Bug:</strong> or <strong>Idea:</strong> so we can triage faster.
                            </p>
                            <details class="small">
                                <summary class="text-body-secondary">Tips for a report we can act on</summary>
                                <div class="mt-2">
                                    <p class="mb-1"><strong>Is it a bug or an idea?</strong> Say so up front.</p>
                                    <p class="mb-1 mt-2"><strong>For a bug, include:</strong></p>
                                    <ul class="mb-1 ps-3">
                                        <li>What you were doing — the steps to get there.</li>
                                        <li>What you expected to happen.</li>
                                        <li>What actually happened.</li>
                                        <li>A screenshot if you have one (attach it on the thread after saving).</li>
                                    </ul>
                                    <p class="mb-0"><strong>For an idea:</strong> describe the problem you're solving, not only the solution.</p>
                                </div>
                            </details>
                        </div>

                        <!-- Scope control: only revealed by page-feedback.js when the
                             modal is opened via the drawer's "Leave feedback" button.
                             When checked, the thread is filed as general (site-wide)
                             feedback instead of being tied to the current page. Hidden
                             (and irrelevant) for pin-drop and suggest-edit flows. -->
                        <div class="mb-3 page-feedback-scope" hidden>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" value="general" id="pageFeedbackScopeGeneral" name="scope">
                                <label class="form-check-label" for="pageFeedbackScopeGeneral">This isn't about a specific page</label>
                            </div>
                            <div class="form-text page-feedback-scope-hint">
                                Otherwise this is filed under <code class="page-feedback-scope-path"></code>.
                            </div>
                        </div>

                        <!-- Suggested-edit block: hidden by default, revealed by
                             page-feedback.js when the modal is opened from a text
                             selection. The original_text hidden input is the
                             canonical "this is an edit suggestion" marker; the
                             visible blockquote and proposed_text textarea are
                             surfaced together. -->
                        <input type="hidden" name="original_text" value="">
                        <div class="mb-3 page-feedback-suggest-edit" hidden>
                            <label class="form-label">Original text</label>
                            <blockquote class="page-feedback-original border-start border-3 ps-3 py-1 mb-3 small text-body-secondary"
                                        id="pageFeedbackOriginalQuote"></blockquote>
                            <label class="form-label" for="pageFeedbackProposedText">Proposed change</label>
                            <textarea class="form-control" id="pageFeedbackProposedText" name="proposed_text" rows="3"
                                      aria-describedby="pageFeedbackProposedHelp"></textarea>
                            <div class="form-text" id="pageFeedbackProposedHelp">
                                Edit the text directly. Leave blank to suggest deleting it entirely.
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="pageFeedbackNoteTitle">Title</label>
                            <input type="text" class="form-control" id="pageFeedbackNoteTitle" name="note_title" maxlength="180">
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="pageFeedbackPriority">Priority</label>
                            <select class="form-select" id="pageFeedbackPriority" name="priority">
                                <option value="normal">Normal</option>
                                <option value="low">Low</option>
                                <option value="high">High</option>
                                <option value="critical">Critical</option>
                            </select>
                        </div>
                        <div class="mb-0">
                            <label class="form-label" for="pageFeedbackNoteBody">
                                <span class="page-feedback-note-label-default">Feedback</span>
                                <span class="page-feedback-note-label-suggest" hidden>Reason for change</span>
                            </label>
                            <textarea class="form-control" id="pageFeedbackNoteBody" name="note_body" rows="5"
                                      data-easymde data-easymde-min-height="140px"
                                      data-easymde-placeholder="Describe the bug or idea. Markdown is supported."></textarea>
                            <?php // The EasyMDE editor hides the real <textarea>, so native `required`
                                  // can't be used (the browser reports it as "not focusable"). This
                                  // role="alert" message is unhidden by page-feedback.js when an empty
                                  // note is submitted, so the error is both visible and announced. ?>
                            <div class="text-danger small mt-1 page-feedback-note-error" role="alert" hidden>
                                Please describe the bug or idea before saving.
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save Feedback</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
<?php // EasyMDE for the feedback note editor. Idempotent — no-op if a page already loaded it. ?>
<?php include __DIR__ . '/easymde.php'; ?>
<script src="<?= $footerBase ?>/assets/js/page-feedback.js"></script>
<?php endif; ?>
<script src="<?= $footerBase ?>/assets/js/people-picker.js?v=<?= @filemtime(__DIR__ . '/../assets/js/people-picker.js') ?: '0' ?>" defer></script>
<script src="<?= $footerBase ?>/assets/js/outcome-picker.js?v=<?= @filemtime(__DIR__ . '/../assets/js/outcome-picker.js') ?: '0' ?>" defer></script>
<?php // Highlights ?hl= search terms in #main-content on any page (no-op without the param). ?>
<script src="<?= $footerBase ?>/assets/js/search-highlight.js?v=<?= @filemtime(__DIR__ . '/../assets/js/search-highlight.js') ?: '0' ?>" defer></script>
<?php // Drag-to-rearrange columns on tables marked data-reorder-url (no-op elsewhere; chevron links remain the no-JS path). ?>
<script src="<?= $footerBase ?>/assets/js/table-reorder.js?v=<?= @filemtime(__DIR__ . '/../assets/js/table-reorder.js') ?: '0' ?>" defer></script>
</body>
</html>
