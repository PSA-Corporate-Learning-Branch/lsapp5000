<?php

/**
 * Dashboard layout editor (#264).
 *
 * One <form>, two lists: the widgets currently on your dashboard, and a palette
 * of the ones that aren't. Drag or use the up/down chevrons to reorder, ✕ to
 * remove, ✚ to add, Save to keep.
 *
 * Widgets added recently wear a "New" badge and sort to the top of the palette
 * (#266). That is not decoration: resolveDashboardLayout() reads a saved layout
 * verbatim, so a new widget never appears on the dashboard of anyone who has
 * customized — the palette is the only place they will ever meet it.
 *
 * THE FORM IS THE STATE. Every tile carries a hidden widgets[] input; the ones
 * in the palette are `disabled`, and disabled controls don't submit. Browsers
 * serialize form data in DOM order, so the submitted widgets[] IS the live list
 * in display order — dragging a tile is the edit, with no JSON payload, no
 * fetch, and no client state to reconcile. dashboard-editor.js does exactly two
 * things when it moves a tile: insertBefore, and flip that `disabled` flag.
 *
 * NO-JS PATH (CLAUDE.md requires it, and it is the whole fallback):
 *   add / remove / move up / move down -> submit buttons; index.php recomputes
 *                     the working set and re-renders this editor
 *   save / reset   -> submit; index.php persists and redirects (PRG)
 * With JS, all four are intercepted into DOM moves; nothing is hidden.
 *
 * The chevrons deliberately SURVIVE under JS: HTML5 drag is mouse-only, so they
 * are the keyboard and touch route to reordering. They cannot disagree with a
 * drag, because both express themselves the same way — as the order of the tiles
 * in the DOM, which is the order widgets[] submits in. There is no separate
 * position map for Save to reconcile or forget.
 *
 * The intermediate add/remove/move posts re-render rather than redirect, so
 * they are not strictly PRG. That is safe here because the operations are
 * idempotent — normalizeDashboardLayout() dedupes, so re-submitting an add is a
 * no-op — and nothing is persisted until Save.
 */

require_once __DIR__ . '/dashboard_widgets.php';

/**
 * @param list<array{slug: string, width: int}> $layout Widgets currently on the dashboard, in order
 * @param list<string> $available Palette slugs
 * @param array{base: string} $ctx
 */
function renderDashboardEditor(array $layout, array $available, array $ctx): void
{
    $base = $ctx['base'];
    $registry = dashboardWidgetRegistry();
    $liveCount = count($layout);
    // Registry position travels with each tile so the script can drop a removed
    // widget back into its palette slot instead of the bottom — see
    // insertIntoPalette() in dashboard-editor.js.
    $registryIndex = array_flip(array_keys($registry));
    ?>
    <form method="post" action="<?= $base ?>/" id="dashboard-editor" data-dashboard-editor>
        <?= csrfField() ?>
        <input type="hidden" name="layout_set" value="1">

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <div>
                <h1 class="h4 mb-0">Customize dashboard</h1>
                <p class="text-body-secondary mb-0 small">Add, remove, and rearrange the widgets on your dashboard. Only you see these changes.</p>
            </div>
            <div class="d-flex gap-2">
                <a href="<?= $base ?>/" class="btn btn-outline-secondary" data-dashboard-editor-cancel>Cancel</a>
                <button type="submit" name="save" value="1" class="btn btn-primary">
                    <i class="bi bi-check-lg me-1" aria-hidden="true"></i> Save layout
                </button>
            </div>
        </div>

        <div class="row g-4">
            <div class="col-lg-8">
                <div class="card h-100">
                    <div class="card-header">
                        <h2 class="h6 mb-0">
                            <i class="bi bi-layout-sidebar me-1" aria-hidden="true"></i> Your dashboard
                            <span class="badge bg-secondary-subtle text-body-emphasis ms-1" data-dashboard-live-count><?= $liveCount ?></span>
                        </h2>
                    </div>
                    <div class="card-body">
                        <?php // Rendered always, hidden when populated, so the script can toggle it as tiles move. ?>
                        <p class="text-body-secondary mb-0" data-dashboard-live-empty <?= $layout === [] ? '' : 'hidden' ?>>No widgets yet. Add some from the list on the right.</p>
                        <ul class="list-unstyled mb-0 dashboard-editor-list dashboard-editor-live" data-dashboard-editor-live>
                            <?php foreach ($layout as $i => $item) :
                                dashboardEditorTile($item['slug'], $registry[$item['slug']], $i + 1, $liveCount, true, $registryIndex[$item['slug']]);
                            endforeach; ?>
                        </ul>
                    </div>
                    <div class="card-footer d-flex gap-2">
                        <button type="submit" name="reset" value="1" class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i> Reset to default layout
                        </button>
                        <?php // Building a deliberately sparse dashboard otherwise means
                              // removing sixteen widgets one at a time. ?>
                        <button type="submit" name="remove_all" value="1" class="btn btn-sm btn-outline-danger"
                                data-dashboard-remove-all <?= $layout === [] ? 'disabled' : '' ?>>
                            <i class="bi bi-x-lg me-1" aria-hidden="true"></i> Remove all
                        </button>
                    </div>
                </div>
            </div>

            <div class="col-lg-4">
                <div class="card h-100">
                    <div class="card-header">
                        <h2 class="h6 mb-0">
                            <i class="bi bi-plus-circle me-1" aria-hidden="true"></i> Available widgets
                            <span class="badge bg-secondary-subtle text-body-emphasis ms-1" data-dashboard-palette-count><?= count($available) ?></span>
                        </h2>
                    </div>
                    <div class="card-body">
                        <p class="text-body-secondary mb-0" data-dashboard-palette-empty <?= $available === [] ? '' : 'hidden' ?>>Every widget is on your dashboard.</p>
                        <?php // New widgets first: a saved layout never gains a widget on its own,
                              // so the palette is the only place someone meets one (#266). ?>
                        <ul class="list-unstyled mb-0 dashboard-editor-list dashboard-editor-palette" data-dashboard-editor-palette>
                            <?php foreach (dashboardPaletteOrder($available) as $slug) :
                                dashboardEditorTile($slug, $registry[$slug], null, $liveCount, false, $registryIndex[$slug]);
                            endforeach; ?>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </form>
    <?php
}

/**
 * One widget tile. Identical markup in both lists — the parent list's class
 * decides which controls are visible (see basic.css), so JS can move a tile
 * between lists without rebuilding it.
 *
 * @param array{title: string, width: int, description: string} $def
 * @param int|null $position 1-based position in the live list, or null in the palette
 * @param int $registryIndex 0-based position in the registry, so JS can restore
 *                           a removed tile to its palette slot rather than the bottom
 */
function dashboardEditorTile(string $slug, array $def, ?int $position, int $liveCount, bool $isLive, int $registryIndex): void
{
    $title = $def['title'];
    ?>
    <li class="card mb-2 dashboard-tile" data-dashboard-tile data-slug="<?= htmlspecialchars($slug) ?>" data-registry-index="<?= $registryIndex ?>">
        <div class="card-body d-flex align-items-center gap-2 py-2 px-3">
            <input type="hidden" name="widgets[]" value="<?= htmlspecialchars($slug) ?>" <?= $isLive ? '' : 'disabled' ?>>

            <?php // bi-arrows-move, not bi-grip-vertical: the grip icons do not exist in the
                  // vendored Bootstrap Icons 1.10.5, so bi-grip-vertical renders as an
                  // empty zero-width box — present, styled, and invisible. ?>
            <i class="bi bi-arrows-move text-body-secondary dashboard-tile-grip" aria-hidden="true"></i>

            <div class="flex-grow-1" style="min-width: 0;">
                <div class="fw-semibold small">
                    <?= htmlspecialchars($title) ?>
                    <?php if (dashboardWidgetIsNew($slug)) : ?>
                        <span class="badge bg-success-subtle text-success-emphasis ms-1">New</span>
                    <?php endif; ?>
                </div>
                <div class="text-body-secondary" style="font-size: 0.75rem;"><?= htmlspecialchars($def['description']) ?></div>
            </div>

            <?php if ($def['width'] === 6) : ?>
                <span class="badge bg-secondary-subtle text-body-secondary" title="This widget takes up half the width">Half</span>
            <?php endif; ?>

            <?php // Chevrons, not a position number: an arrow says what it will do, where
                  // "7" has nothing to anchor it to. Disabled rather than omitted at the
                  // edges so the controls don't shift under the pointer as tiles move.
                  // courses.php's column arrows are the same idea (moveCourseColumnKey). ?>
            <div class="btn-group btn-group-sm dashboard-tile-move" role="group"
                 aria-label="Move <?= htmlspecialchars($title) ?>">
                <button type="submit" name="move_up" value="<?= htmlspecialchars($slug) ?>"
                        class="btn btn-outline-secondary" data-dashboard-move="up"
                        <?= $position === 1 ? 'disabled' : '' ?>
                        aria-label="Move <?= htmlspecialchars($title) ?> up">
                    <i class="bi bi-chevron-up" aria-hidden="true"></i>
                </button>
                <button type="submit" name="move_down" value="<?= htmlspecialchars($slug) ?>"
                        class="btn btn-outline-secondary" data-dashboard-move="down"
                        <?= $position === $liveCount ? 'disabled' : '' ?>
                        aria-label="Move <?= htmlspecialchars($title) ?> down">
                    <i class="bi bi-chevron-down" aria-hidden="true"></i>
                </button>
            </div>

            <button type="submit" name="remove" value="<?= htmlspecialchars($slug) ?>"
                    class="btn btn-sm btn-outline-secondary dashboard-tile-remove"
                    data-dashboard-remove
                    aria-label="Remove <?= htmlspecialchars($title) ?> from your dashboard">
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>

            <button type="submit" name="add" value="<?= htmlspecialchars($slug) ?>"
                    class="btn btn-sm btn-outline-primary dashboard-tile-add"
                    data-dashboard-add
                    aria-label="Add <?= htmlspecialchars($title) ?> to your dashboard">
                <i class="bi bi-plus-lg" aria-hidden="true"></i>
            </button>
        </div>
    </li>
    <?php
}
