/*
 * table-reorder.js — drag a column header to rearrange table columns.
 *
 * Why JavaScript: dragging is a strictly optional convenience layered over
 * the no-JS chevron links rendered in each movable header, which remain the
 * keyboard / touch / no-JS path and the WCAG 2.2 SC 2.5.7 single-pointer
 * alternative to dragging. Without this script nothing changes or breaks.
 *
 * Contract (server-rendered, declarative — any table in the app can opt in):
 *   <table data-reorder-url="page.php?current=filters">   opt in; URL carries
 *                                                         everything except
 *                                                         cols/cols_set
 *   <th data-col-key="method">                            movable column
 *
 * Dropping navigates to data-reorder-url + cols[]=<new order>&cols_set=1 —
 * the server re-renders and persists the order exactly as the chevron links
 * do. Uses native HTML5 drag and drop only (desktop pointers; touch users
 * have the chevrons). No dependencies.
 */
(function () {
    'use strict';

    var tables = document.querySelectorAll('table[data-reorder-url]');
    if (!tables.length) {
        return;
    }

    var style = document.createElement('style');
    style.textContent =
        'th[data-col-key][draggable="true"]{cursor:grab}' +
        '.table-reorder-dragging{opacity:.5}' +
        '.table-reorder-drop-before{box-shadow:inset 3px 0 0 var(--bs-primary)}' +
        '.table-reorder-drop-after{box-shadow:inset -3px 0 0 var(--bs-primary)}';
    document.head.appendChild(style);

    tables.forEach(init);

    function init(table) {
        var baseUrl = table.getAttribute('data-reorder-url');
        var headers = table.querySelectorAll('th[data-col-key]');
        if (!baseUrl || headers.length < 2) {
            return;
        }
        var dragKey = null;

        headers.forEach(function (th) {
            th.setAttribute('draggable', 'true');
            // Links drag natively; disable that so the header drag wins.
            // Clicking them (sort, chevrons) still works as before.
            th.querySelectorAll('a').forEach(function (a) {
                a.setAttribute('draggable', 'false');
            });

            th.addEventListener('dragstart', function (event) {
                dragKey = th.getAttribute('data-col-key');
                event.dataTransfer.effectAllowed = 'move';
                // Firefox refuses to start a drag with no data attached.
                event.dataTransfer.setData('text/plain', dragKey);
                th.classList.add('table-reorder-dragging');
            });

            th.addEventListener('dragend', function () {
                dragKey = null;
                th.classList.remove('table-reorder-dragging');
                clearMarks(table);
            });

            th.addEventListener('dragover', function (event) {
                var key = th.getAttribute('data-col-key');
                if (!dragKey || key === dragKey) {
                    return;
                }
                event.preventDefault();
                event.dataTransfer.dropEffect = 'move';
                clearMarks(table);
                th.classList.add(isAfter(event, th) ? 'table-reorder-drop-after' : 'table-reorder-drop-before');
            });

            th.addEventListener('drop', function (event) {
                var key = th.getAttribute('data-col-key');
                if (!dragKey || key === dragKey) {
                    return;
                }
                event.preventDefault();
                var order = newOrder(table, dragKey, key, isAfter(event, th));
                if (order.join() === currentOrder(table).join()) {
                    return; // dropped right back where it was
                }
                navigate(baseUrl, order);
            });
        });
    }

    function clearMarks(table) {
        table.querySelectorAll('.table-reorder-drop-before,.table-reorder-drop-after').forEach(function (el) {
            el.classList.remove('table-reorder-drop-before', 'table-reorder-drop-after');
        });
    }

    // Which half of the target header the pointer is over decides whether the
    // dragged column lands before or after it.
    function isAfter(event, th) {
        var rect = th.getBoundingClientRect();
        return (event.clientX - rect.left) > rect.width / 2;
    }

    function currentOrder(table) {
        return Array.prototype.map.call(table.querySelectorAll('th[data-col-key]'), function (th) {
            return th.getAttribute('data-col-key');
        });
    }

    function newOrder(table, dragKey, targetKey, after) {
        var order = [];
        currentOrder(table).forEach(function (key) {
            if (key === dragKey) {
                return;
            }
            if (key === targetKey && !after) {
                order.push(dragKey);
            }
            order.push(key);
            if (key === targetKey && after) {
                order.push(dragKey);
            }
        });
        return order;
    }

    function navigate(baseUrl, order) {
        var sep = baseUrl.indexOf('?') === -1 ? '?' : '&';
        var qs = order.map(function (key) {
            return 'cols[]=' + encodeURIComponent(key);
        }).join('&');
        window.location.href = baseUrl + sep + qs + '&cols_set=1';
    }
})();
