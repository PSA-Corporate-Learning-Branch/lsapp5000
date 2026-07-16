/**
 * Dashboard layout editor — drag to reorder, click to add/remove/move. (#264)
 *
 * WHY JS (per CLAUDE.md's "hard justification + graceful degradation" rule):
 * arranging cards on a canvas by direct manipulation cannot be expressed in
 * HTML/CSS, and the htmx alternative costs a server round-trip per drag. The
 * server-rendered form underneath is fully functional without this file — the
 * up/down chevrons and the add/remove buttons are real submits that round-trip
 * through index.php — so this is enhancement, not implementation.
 *
 * The trick that keeps it small: THE FORM IS THE STATE. Every tile carries a
 * hidden widgets[] input, disabled in the palette and enabled on the dashboard,
 * and browsers serialize form data in DOM order. So a drag is one insertBefore,
 * and an add/remove is one appendChild plus one `disabled` toggle. Nothing is
 * mirrored, serialized, or POSTed by hand; Save is an ordinary form submit and
 * the server sees the same widgets[] shape whether or not this file ran.
 *
 * Both lists render identical tiles — the parent list's class decides which
 * controls show (see .dashboard-editor-live / -palette in basic.css) — so
 * moving a tile between lists needs no markup surgery.
 *
 * The chevrons stay VISIBLE under JS rather than being hidden as redundant:
 * HTML5 drag-and-drop is mouse-only, so they are the keyboard and touch path to
 * reordering. They cannot disagree with a drag, because both express themselves
 * as the order of tiles in the DOM — there is no separate position state.
 *
 * FOCUS is load-bearing here, not a nicety. Curating a dashboard means removing
 * a dozen widgets in a row, and the obvious implementation — focus the tile's
 * button in the list it just moved to — scrolls the viewport to the bottom of a
 * growing palette on every click, so you have to scroll back up to remove the
 * next one. Focus therefore stays in the list you are working in.
 *
 * Touch is not supported for DRAG — the HTML5 drag-and-drop API has no touch
 * story at all. Touch users get the chevrons, which work fine. If that ever
 * matters, a touch layer or SortableJS drops in behind the same form contract.
 */
(function () {
    'use strict';

    // HTML5 drag-and-drop only. Without it the server-rendered chevrons and
    // submit buttons are already a complete editor, so bail and change nothing.
    if (!('draggable' in document.createElement('li'))) {
        return;
    }

    function tiles(list) {
        return Array.prototype.slice.call(list.querySelectorAll('[data-dashboard-tile]'));
    }

    function enhance(form) {
        if (form.__dashboardEditorWired) {
            return;
        }
        form.__dashboardEditorWired = true;

        var live = form.querySelector('[data-dashboard-editor-live]');
        var palette = form.querySelector('[data-dashboard-editor-palette]');
        if (!live || !palette) {
            return;
        }

        // Signals to CSS that grips/drag are available and the Apply button is not
        // needed. Set only now, so the affordances never appear if we bailed above.
        form.classList.add('dashboard-editor-dnd');

        var dragging = null;
        var draggingHome = null;
        var dropped = false;

        // The server-rendered state, so Cancel inside the overlay can genuinely
        // discard. Delegated listeners live on `form`/`live`/`palette`, which
        // survive replacing their children.
        var pristine = { live: live.innerHTML, palette: palette.innerHTML };

        /**
         * Disable the up chevron on the first tile and the down chevron on the
         * last, matching what the server renders. Called after every move, since
         * a tile that just arrived at an edge must lose the arrow that would take
         * it nowhere.
         */
        function refreshEdges() {
            var items = tiles(live);
            items.forEach(function (tile, index) {
                var up = tile.querySelector('[data-dashboard-move="up"]');
                var down = tile.querySelector('[data-dashboard-move="down"]');
                if (up) {
                    up.disabled = index === 0;
                }
                if (down) {
                    down.disabled = index === items.length - 1;
                }
            });
            syncCounts();
        }

        function syncCounts() {
            [[live, '[data-dashboard-live-count]', '[data-dashboard-live-empty]'],
             [palette, '[data-dashboard-palette-count]', '[data-dashboard-palette-empty]']]
                .forEach(function (pair) {
                    var count = tiles(pair[0]).length;
                    var badge = form.querySelector(pair[1]);
                    var empty = form.querySelector(pair[2]);
                    if (badge) {
                        badge.textContent = String(count);
                    }
                    if (empty) {
                        empty.hidden = count > 0;
                    }
                });

            var removeAll = form.querySelector('[data-dashboard-remove-all]');
            if (removeAll) {
                removeAll.disabled = tiles(live).length === 0;
            }
        }

        function setListed(tile, isLive) {
            var input = tile.querySelector('input[name="widgets[]"]');
            if (input) {
                // Disabled controls are not submitted — this one flag is the
                // entire difference between "on my dashboard" and "in the palette".
                input.disabled = !isLive;
            }
            tile.draggable = isLive;
        }

        /**
         * Put a tile back in the palette at its REGISTRY position, not the bottom.
         * The server builds the palette in registry order (dashboardAvailableWidgets),
         * so appending would make the list JS shows disagree with the list a reload
         * shows, and would shuffle a widget to a new place every time you removed it.
         */
        function insertIntoPalette(tile) {
            var order = Number(tile.dataset.registryIndex);
            var before = tiles(palette).find(function (other) {
                return Number(other.dataset.registryIndex) > order;
            });
            if (before) {
                palette.insertBefore(tile, before);
            } else {
                palette.appendChild(tile);
            }
        }

        /**
         * The control to focus after a tile leaves $list — the same-position
         * neighbour, so the viewport does not move and the next click is already
         * under the pointer. Falls back to the other list only when this one has
         * emptied out and there is genuinely nothing left to do here.
         */
        function neighbourControl(tile, selector) {
            var sibling = tile.nextElementSibling || tile.previousElementSibling;
            return sibling ? sibling.querySelector(selector) : null;
        }

        /**
         * The live tile whose midpoint sits below the cursor — i.e. the one the
         * dragged tile should be inserted before. Null means "past the end".
         */
        function tileAfterCursor(y) {
            var closest = null;
            var closestOffset = Number.NEGATIVE_INFINITY;
            tiles(live).forEach(function (tile) {
                if (tile === dragging) {
                    return;
                }
                var box = tile.getBoundingClientRect();
                var offset = y - box.top - box.height / 2;
                if (offset < 0 && offset > closestOffset) {
                    closestOffset = offset;
                    closest = tile;
                }
            });
            return closest;
        }

        tiles(live).forEach(function (tile) {
            tile.draggable = true;
        });

        live.addEventListener('dragstart', function (e) {
            var tile = e.target.closest('[data-dashboard-tile]');
            if (!tile) {
                return;
            }
            dragging = tile;
            // Remember where it came from. Because dragover moves the tile as the
            // cursor passes, a cancelled drag (Escape, or a drop outside the list)
            // would otherwise leave it wherever the pointer happened to be —
            // dragend alone cannot tell a cancel from a drop.
            draggingHome = tile.nextSibling;
            dropped = false;
            tile.classList.add('dashboard-tile-dragging');
            // Firefox will not start a drag unless dataTransfer carries something.
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', tile.dataset.slug || '');
        });

        live.addEventListener('dragover', function (e) {
            if (!dragging) {
                return;
            }
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            // Move the tile as the cursor passes, so the list itself is the drop
            // indicator — no placeholder element to insert, track, and remove.
            var after = tileAfterCursor(e.clientY);
            if (after === null) {
                live.appendChild(dragging);
            } else if (after !== dragging.nextSibling) {
                live.insertBefore(dragging, after);
            }
        });

        live.addEventListener('drop', function (e) {
            if (dragging) {
                e.preventDefault();
                dropped = true;
            }
        });

        live.addEventListener('dragend', function () {
            if (!dragging) {
                return;
            }
            if (!dropped) {
                // Cancelled — put it back where it started.
                live.insertBefore(dragging, draggingHome);
            }
            dragging.classList.remove('dashboard-tile-dragging');
            dragging = null;
            draggingHome = null;
            refreshEdges();
        });

        // Add / remove. The buttons stay real submit buttons for the no-JS path;
        // here we intercept them into a DOM move.
        form.addEventListener('click', function (e) {
            // Cancel is a link back to the dashboard, which discards by navigating
            // away — right for the full-page editor. Inside the overlay we are
            // already on the dashboard, so closing alone would leave every unsaved
            // edit sitting in the DOM, ready for a later Save to persist. Cancel
            // has to actually cancel, so restore the server-rendered state.
            var cancel = e.target.closest('[data-dashboard-editor-cancel]');
            if (cancel) {
                var dialog = form.closest('dialog');
                if (dialog) {
                    e.preventDefault();
                    live.innerHTML = pristine.live;
                    palette.innerHTML = pristine.palette;
                    tiles(live).forEach(function (tile) {
                        tile.draggable = true;
                    });
                    refreshEdges();
                    dialog.close();
                }
                return;
            }

            var all = e.target.closest('[data-dashboard-remove-all]');
            if (all && form.contains(all)) {
                e.preventDefault();
                tiles(live).forEach(function (tile) {
                    insertIntoPalette(tile);
                    setListed(tile, false);
                });
                refreshEdges();
                var firstAdd = palette.querySelector('[data-dashboard-add]');
                if (firstAdd) {
                    firstAdd.focus();
                }
                return;
            }

            // Move one spot. Same verb as the server's dashboardMoveWidget(): swap
            // with the neighbour, no-op at the edge.
            var move = e.target.closest('[data-dashboard-move]');
            if (move && form.contains(move)) {
                var moving = move.closest('[data-dashboard-tile]');
                if (!moving || moving.parentElement !== live) {
                    return;
                }
                e.preventDefault();
                if (move.dataset.dashboardMove === 'up') {
                    var prev = moving.previousElementSibling;
                    if (prev) {
                        live.insertBefore(moving, prev);
                    }
                } else {
                    var next = moving.nextElementSibling;
                    if (next) {
                        live.insertBefore(next, moving);
                    }
                }
                refreshEdges();
                // Keep the arrow under the cursor/focus usable. If the tile hit an
                // edge its own button just went disabled, so fall back to the tile.
                if (move.disabled) {
                    var alt = moving.querySelector('[data-dashboard-move]:not([disabled])');
                    if (alt) {
                        alt.focus();
                    }
                } else {
                    move.focus();
                }
                return;
            }

            var button = e.target.closest('[data-dashboard-add], [data-dashboard-remove]');
            if (!button || !form.contains(button)) {
                return;
            }
            var tile = button.closest('[data-dashboard-tile]');
            if (!tile) {
                return;
            }
            e.preventDefault();
            var toLive = button.hasAttribute('data-dashboard-add');

            // Work out where focus goes BEFORE the move, while the tile still has
            // the siblings we want to land on. Focus stays in the list being
            // curated: removing several widgets in a row must not drag the viewport
            // to the bottom of the palette after every single click.
            var stay = toLive
                ? neighbourControl(tile, '[data-dashboard-add]')
                : neighbourControl(tile, '[data-dashboard-remove]');

            if (toLive) {
                live.appendChild(tile);
            } else {
                insertIntoPalette(tile);
            }
            setListed(tile, toLive);
            refreshEdges();

            if (stay) {
                stay.focus();
            } else {
                // That list is empty now, so there is nothing left to click in it.
                var other = (toLive ? live : palette).querySelector(
                    toLive ? '[data-dashboard-remove]' : '[data-dashboard-add]'
                );
                if (other) {
                    other.focus();
                }
            }
        });

        refreshEdges();
    }

    function boot() {
        Array.prototype.forEach.call(
            document.querySelectorAll('[data-dashboard-editor]'),
            enhance
        );

        // The editor is also a real page (?edit=1), which is the no-JS path and
        // the fallback when <dialog> is unsupported. Where we can, keep the user
        // on the dashboard and show it over the top instead.
        var dialog = document.getElementById('dashboard-editor-dialog');
        var opener = document.querySelector('[data-dashboard-editor-open]');
        if (dialog && opener && typeof dialog.showModal === 'function') {
            opener.addEventListener('click', function (e) {
                e.preventDefault();
                dialog.showModal();
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
}());
