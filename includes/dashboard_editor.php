<?php

/**
 * Dashboard layout editor (#264).
 *
 * One <form>, two lists: the widgets currently on your dashboard, and a palette
 * of the ones that aren't. Drag to reorder, ✕ to remove, + to add, Save to keep.
 *
 * THE FORM IS THE STATE. Every tile carries a hidden widgets[] input; the ones
 * in the palette are `disabled`, and disabled controls don't submit. Browsers
 * serialize form data in DOM order, so the submitted widgets[] IS the live list
 * in display order — dragging a tile is the edit, with no JSON payload, no
 * fetch, and no client state to reconcile. dashboard-editor.js does exactly two
 * things when it moves a tile: insertBefore, and flip that `disabled` flag.
 *
 * NO-JS PATH (CLAUDE.md requires it, and it is the whole fallback):
 *   add / remove   -> submit buttons; index.php recomputes the working set and
 *                     re-renders this editor
 *   reorder        -> a position <select> per tile plus an Apply order button
 *   save / reset   -> submit; index.php persists and redirects (PRG)
 * With JS, add/remove are intercepted into DOM moves and only the Apply button is
 * hidden (see .dashboard-editor-dnd in basic.css). The position selects
 * deliberately SURVIVE: HTML5 drag is mouse-only, so they are the keyboard route
 * to reordering. dashboard-editor.js keeps them renumbered and reorders live on
 * change, and index.php applies them on save as well as on Apply order — so the
 * two controls cannot disagree, whichever button you press.
 *
 * The intermediate add/remove/reorder posts re-render rather than redirect, so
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
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h2 class="h6 mb-0">
                            <i class="bi bi-layout-sidebar me-1" aria-hidden="true"></i> Your dashboard
                            <span class="badge bg-secondary-subtle text-body-emphasis ms-1" data-dashboard-live-count><?= $liveCount ?></span>
                        </h2>
                        <button type="submit" name="reorder" value="1" class="btn btn-sm btn-outline-secondary dashboard-editor-reorder">
                            Apply order
                        </button>
                    </div>
                    <div class="card-body">
                        <?php // Rendered always, hidden when populated, so the script can toggle it as tiles move. ?>
                        <p class="text-body-secondary mb-0" data-dashboard-live-empty <?= $layout === [] ? '' : 'hidden' ?>>No widgets yet. Add some from the list on the right.</p>
                        <ul class="list-unstyled mb-0 dashboard-editor-list dashboard-editor-live" data-dashboard-editor-live>
                            <?php foreach ($layout as $i => $item) :
                                dashboardEditorTile($item['slug'], $registry[$item['slug']], $i + 1, $liveCount, true);
                            endforeach; ?>
                        </ul>
                    </div>
                    <div class="card-footer">
                        <button type="submit" name="reset" value="1" class="btn btn-sm btn-outline-danger">
                            <i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i> Reset to default layout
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
                        <ul class="list-unstyled mb-0 dashboard-editor-list dashboard-editor-palette" data-dashboard-editor-palette>
                            <?php foreach ($available as $slug) :
                                dashboardEditorTile($slug, $registry[$slug], null, $liveCount, false);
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
 */
function dashboardEditorTile(string $slug, array $def, ?int $position, int $liveCount, bool $isLive): void
{
    $title = $def['title'];
    ?>
    <li class="card mb-2 dashboard-tile" data-dashboard-tile data-slug="<?= htmlspecialchars($slug) ?>">
        <div class="card-body d-flex align-items-center gap-2 py-2 px-3">
            <input type="hidden" name="widgets[]" value="<?= htmlspecialchars($slug) ?>" <?= $isLive ? '' : 'disabled' ?>>

            <?php // bi-arrows-move, not bi-grip-vertical: the grip icons do not exist in the
                  // vendored Bootstrap Icons 1.10.5, so bi-grip-vertical renders as an
                  // empty zero-width box — present, styled, and invisible. ?>
            <i class="bi bi-arrows-move text-body-secondary dashboard-tile-grip" aria-hidden="true"></i>

            <div class="flex-grow-1" style="min-width: 0;">
                <div class="fw-semibold small"><?= htmlspecialchars($title) ?></div>
                <div class="text-body-secondary" style="font-size: 0.75rem;"><?= htmlspecialchars($def['description']) ?></div>
            </div>

            <?php if ($def['width'] === 6) : ?>
                <span class="badge bg-secondary-subtle text-body-secondary" title="This widget takes up half the width">Half</span>
            <?php endif; ?>

            <select class="form-select form-select-sm w-auto dashboard-tile-pos"
                    name="pos[<?= htmlspecialchars($slug) ?>]"
                    aria-label="Position of <?= htmlspecialchars($title) ?>">
                <?php for ($p = 1; $p <= max(1, $liveCount); $p++) : ?>
                    <option value="<?= $p ?>" <?= $p === $position ? 'selected' : '' ?>><?= $p ?></option>
                <?php endfor; ?>
            </select>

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
