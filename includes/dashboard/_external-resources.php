<?php

/**
 * Dashboard widget: external-resources — "External resources" (#266).
 *
 * The managed links that used to live in the footer (includes/footer.php:11-54
 * and :112-157, both removed in #266). They now render here and nowhere else, so
 * this file owns them outright — there is no second consumer to drift from.
 *
 * link_categories + links hold ONLY external resources: the footer's nav columns
 * (Courses / Colleagues / More) were a hardcoded $footerNav array, never
 * database-driven. So there is no flag, slug, or parent sentinel to filter on —
 * the widget is the whole table, and its two queries are the footer's verbatim.
 *
 * Hierarchy: parent_id NULL is a top-level category and gets its own box;
 * children collapse into a <details> inside their parent's box. No child
 * categories exist today, so that path is currently unexercised — kept because
 * the links admin (/links/) can create one at any time.
 */

/**
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 * @return array{
 *     hasLinks: bool,
 *     topCats: list<array<string, mixed>>,
 *     childCats: array<int, list<array<string, mixed>>>,
 *     linksByCat: array<int, list<array<string, mixed>>>
 * }
 */
function dashboardLoadExternalResources(PDO $db, array $ctx): array
{
    $categories = [];
    $links = [];

    // Tolerated rather than assumed, as the footer did: a database predating the
    // links tables must not fatal the whole dashboard over a link box.
    try {
        $categories = $db->query('SELECT * FROM link_categories ORDER BY sort_order, name')->fetchAll(PDO::FETCH_ASSOC);
        $links = $db->query('SELECT * FROM links ORDER BY sort_order, title')->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        // Tables may not exist yet — the widget renders nothing and its column is
        // dropped by the dispatcher.
    }

    // AND, matching the footer's old $footerHasLinks: categories with no links at
    // all is an empty box, not a widget.
    $hasLinks = !empty($categories) && !empty($links);

    $topCats = [];
    $childCats = [];
    $linksByCat = [];
    if ($hasLinks) {
        foreach ($links as $link) {
            $linksByCat[$link['category_id']][] = $link;
        }
        foreach ($categories as $cat) {
            if ($cat['parent_id']) {
                $childCats[$cat['parent_id']][] = $cat;
            } else {
                $topCats[] = $cat;
            }
        }
    }

    return [
        'hasLinks'   => $hasLinks,
        'topCats'    => $topCats,
        'childCats'  => $childCats,
        'linksByCat' => $linksByCat,
    ];
}

/**
 * @param array{hasLinks?: bool, topCats?: list<array<string, mixed>>, childCats?: array<int, list<array<string, mixed>>>, linksByCat?: array<int, list<array<string, mixed>>>} $data
 * @param array{base: string, user: array<string, mixed>, weekOffset: int, tax: string} $ctx
 */
function dashboardRenderExternalResources(array $data, array $ctx): void
{
    if (empty($data['hasLinks'])) {
        return;
    }

    $topCats = $data['topCats'];
    $childCats = $data['childCats'];
    $linksByCat = $data['linksByCat'];

    // Carried over from the footer: the boxes divide the row evenly, so the class
    // depends on how many top-level categories an admin has created.
    $colClass = match (true) {
        count($topCats) <= 2 => 'col-md-6',
        count($topCats) === 3 => 'col-md-4',
        count($topCats) === 4 => 'col-md-3',
        default => 'col-lg-3 col-md-4',
    };
    ?>
    <div class="card">
        <div class="card-header">
            <h2 class="h5 mb-0"><i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i> External Resources</h2>
        </div>
        <div class="card-body">
            <div class="row g-4">
                <?php foreach ($topCats as $cat) :
                    $catLinks = $linksByCat[$cat['id']] ?? [];
                    $children = $childCats[$cat['id']] ?? [];
                    ?>
                <div class="<?= $colClass ?>">
                    <div class="bg-dark-subtle p-3 rounded h-100">
                        <h3 class="h6 fw-semibold mb-2"><?= htmlspecialchars($cat['name']) ?></h3>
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
        </div>
        <?php if (function_exists('isAdmin') && isAdmin()) : ?>
        <div class="card-footer">
            <a href="<?= $ctx['base'] ?>/links/" class="small text-decoration-none"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Manage links</a>
        </div>
        <?php endif; ?>
    </div>
    <?php
}
