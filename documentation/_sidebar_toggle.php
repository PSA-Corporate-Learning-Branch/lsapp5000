<?php

/**
 * Sidebar toggle script (#356) — progressive enhancement shared by the docs-hub
 * sidebars (browse, viewer, editor, sections). Wires every .app-sidebar-toggle
 * button to collapse its target (.app-sidebar-collapsed), and collapses sidebars
 * by default on narrow screens.
 *
 * Deferred to DOMContentLoaded so it runs after the toggle button exists — the
 * button is rendered in the main column, AFTER the sidebar partial that pulls this
 * script in. With no JavaScript the sidebar simply stays open; nothing is lost.
 */

?>
<script>
    (function () {
        if (window.__docsSidebarWired) {
            return; // guard against a double include on one page
        }
        window.__docsSidebarWired = true;

        function wire() {
            if (window.matchMedia('(max-width: 767.98px)').matches) {
                document.querySelectorAll('.app-sidebar').forEach(function (el) {
                    el.classList.add('app-sidebar-collapsed');
                });
            }
            document.querySelectorAll('.app-sidebar-toggle').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var target = document.querySelector(btn.getAttribute('data-sidebar-target'));
                    if (!target) {
                        return;
                    }
                    var collapsed = target.classList.toggle('app-sidebar-collapsed');
                    btn.setAttribute('aria-expanded', String(!collapsed));
                });
            });
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', wire);
        } else {
            wire();
        }
    })();
</script>
