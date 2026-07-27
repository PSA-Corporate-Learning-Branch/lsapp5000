/**
 * table-sort.js — click-to-sort for any `<table data-sortable>`.
 *
 * Progressive enhancement: a `<table data-sortable>` renders fully usable without
 * JavaScript, in whatever order the server sent (its meaningful default). This
 * script turns each `<th data-sort-key>` in the table head into a clickable,
 * keyboard-operable control that reorders the first `<tbody>` in place — no
 * navigation, no dependencies. With JS off the headers stay plain text, so there
 * are never dead-looking buttons.
 *
 * Sort value per cell: the `data-sort-value` attribute if present, else the cell's
 * text. Values that both parse as numbers sort numerically; otherwise a
 * locale-aware, case-insensitive, natural-order string compare is used. Clicking a
 * header sorts ascending; clicking the same header again flips to descending.
 * `aria-sort` is kept in sync on the active header for assistive tech.
 */
(function () {
    'use strict';

    function cellValue(row, index) {
        var cell = row.children[index];
        if (!cell) {
            return '';
        }
        var explicit = cell.getAttribute('data-sort-value');
        return (explicit !== null ? explicit : cell.textContent || '').trim();
    }

    function compare(a, b) {
        var na = parseFloat(a);
        var nb = parseFloat(b);
        var aNum = a !== '' && !isNaN(na);
        var bNum = b !== '' && !isNaN(nb);
        if (aNum && bNum) {
            return na - nb;
        }
        // Empty values sort last so unlabelled rows don't crowd the top.
        if (a === '' && b !== '') {
            return 1;
        }
        if (b === '' && a !== '') {
            return -1;
        }
        return a.toLowerCase().localeCompare(b.toLowerCase(), undefined, {
            numeric: true,
            sensitivity: 'base'
        });
    }

    function wire(table) {
        var thead = table.tHead;
        var tbody = table.tBodies[0];
        if (!thead || !tbody) {
            return;
        }
        var headers = Array.prototype.slice.call(thead.querySelectorAll('th[data-sort-key]'));
        if (!headers.length) {
            return;
        }
        table.classList.add('doc-sortable');

        function sortBy(th) {
            var index = th.cellIndex;
            var dir = th.getAttribute('aria-sort') === 'ascending' ? 'descending' : 'ascending';

            headers.forEach(function (h) {
                h.removeAttribute('aria-sort');
                var c = h.querySelector('.doc-sort-caret');
                if (c) {
                    c.textContent = '';
                }
            });
            th.setAttribute('aria-sort', dir);
            var caret = th.querySelector('.doc-sort-caret');
            if (caret) {
                caret.textContent = dir === 'ascending' ? '▲' : '▼';
            }

            var rows = Array.prototype.slice.call(tbody.rows);
            rows.sort(function (r1, r2) {
                var res = compare(cellValue(r1, index), cellValue(r2, index));
                return dir === 'ascending' ? res : -res;
            });
            rows.forEach(function (r) {
                tbody.appendChild(r);
            });
        }

        headers.forEach(function (th) {
            th.setAttribute('role', 'button');
            th.setAttribute('tabindex', '0');
            var caret = document.createElement('span');
            caret.className = 'doc-sort-caret ms-1';
            caret.setAttribute('aria-hidden', 'true');
            th.appendChild(caret);

            th.addEventListener('click', function () {
                sortBy(th);
            });
            th.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ' ' || e.key === 'Spacebar') {
                    e.preventDefault();
                    sortBy(th);
                }
            });
        });
    }

    function init() {
        Array.prototype.forEach.call(
            document.querySelectorAll('table[data-sortable]'),
            wire
        );
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
