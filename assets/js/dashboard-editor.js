/**
 * Dashboard layout editor — drag to reorder, click to add/remove. (#264)
 *
 * WHY JS (per CLAUDE.md's "hard justification + graceful degradation" rule):
 * arranging cards on a canvas by direct manipulation cannot be expressed in
 * HTML/CSS, and the htmx alternative costs a server round-trip per drag. The
 * server-rendered form underneath is fully functional without this file — a
 * position <select> per tile plus an Apply button reorders, and the add/remove
 * submit buttons round-trip through index.php — so this is enhancement, not
 * implementation.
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
 * The position selects stay VISIBLE under JS rather than being hidden as
 * redundant: HTML5 drag-and-drop is mouse-only, so they are the keyboard path
 * to reordering. This file keeps them renumbered after every move and reorders
 * live on change, so the two controls cannot disagree.
 *
 * Touch is not supported — the HTML5 drag-and-drop API has no touch story at
 * all. Touch users get the position selects, which work fine. If that ever
 * matters, a touch layer or SortableJS drops in behind the same form contract.
 */
(function () {
    'use strict';

    // HTML5 drag-and-drop only. Without it the server-rendered selects and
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
         * Rebuild every live tile's position select to 1..n and select its own
         * index. Called after any move so the keyboard control and the DOM can
         * never disagree about what order things are in.
         */
        function renumber() {
            var items = tiles(live);
            items.forEach(function (tile, index) {
                var select = tile.querySelector('.dashboard-tile-pos');
                if (!select) {
                    return;
                }
                while (select.options.length > items.length) {
                    select.remove(select.options.length - 1);
                }
                while (select.options.length < items.length) {
                    var n = select.options.length + 1;
                    select.add(new Option(String(n), String(n)));
                }
                select.value = String(index + 1);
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
            renumber();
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
                    renumber();
                    dialog.close();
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
            (toLive ? live : palette).appendChild(tile);
            setListed(tile, toLive);
            renumber();
            // Keep focus somewhere sensible — the button the tile just moved to.
            var next = tile.querySelector(toLive ? '[data-dashboard-remove]' : '[data-dashboard-add]');
            if (next) {
                next.focus();
            }
        });

        // Reordering by keyboard: changing a position select moves the tile there
        // immediately, so Save's DOM order always reflects what the user sees.
        live.addEventListener('change', function (e) {
            var select = e.target.closest('.dashboard-tile-pos');
            if (!select) {
                return;
            }
            var tile = select.closest('[data-dashboard-tile]');
            var target = parseInt(select.value, 10);
            var items = tiles(live).filter(function (t) {
                return t !== tile;
            });
            if (!tile || isNaN(target)) {
                return;
            }
            var before = items[target - 1] || null;
            if (before) {
                live.insertBefore(tile, before);
            } else {
                live.appendChild(tile);
            }
            renumber();
            select.focus();
        });

        renumber();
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
