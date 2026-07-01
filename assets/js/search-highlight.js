/**
 * search-highlight.js — highlight search terms on any page.
 *
 * Progressive enhancement: when a page is loaded with a `?hl=<terms>` query
 * parameter, every case-insensitive, substring occurrence of those terms inside
 * the main content area is wrapped in <mark>. This is what makes a search result
 * click land on the destination with the term lit up "wherever it appears" —
 * including inside longer words (e.g. "print" inside "prints"), which the native
 * URL text-fragment (#:~:text=) can't do because it only matches whole words.
 *
 * With no `hl` param this is a no-op, so it is safe to load on every page. It can
 * also be triggered by hand-adding `?hl=foo` to any URL.
 *
 * No dependencies. Scoped to #main-content (falls back to <main>) so the navbar,
 * its search box, and other chrome are never touched. Skips <script>/<style>,
 * form fields, existing <mark>s, and mermaid <pre> blocks (re-rendered client-side).
 */
(function () {
    'use strict';

    var params = new URLSearchParams(window.location.search);
    var term = (params.get('hl') || '').trim();
    if (!term) {
        return;
    }

    var root = document.getElementById('main-content') || document.querySelector('main');
    if (!root) {
        return;
    }

    var tokens = term.split(/\s+/).filter(Boolean);
    if (!tokens.length) {
        return;
    }

    // Longest tokens first so an overlapping shorter token can't pre-empt a longer match.
    tokens.sort(function (a, b) { return b.length - a.length; });
    var escaped = tokens.map(function (t) {
        return t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    });
    var pattern = new RegExp('(' + escaped.join('|') + ')', 'gi');

    // Tags whose text content we must never rewrite.
    var SKIP_TAGS = {
        SCRIPT: 1, STYLE: 1, NOSCRIPT: 1, TEXTAREA: 1,
        INPUT: 1, SELECT: 1, OPTION: 1, BUTTON: 1, MARK: 1
    };

    function inSkippedAncestor(node) {
        for (var el = node.parentNode; el && el !== root; el = el.parentNode) {
            if (el.nodeType !== 1) {
                continue;
            }
            if (SKIP_TAGS[el.tagName]) {
                return true;
            }
            if (el.tagName === 'PRE' && el.classList.contains('mermaid')) {
                return true;
            }
            if (el.isContentEditable) {
                return true;
            }
        }
        return false;
    }

    // Collect matching text nodes up front — the tree is mutated afterwards.
    var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
        acceptNode: function (node) {
            if (!node.nodeValue || !node.nodeValue.trim()) {
                return NodeFilter.FILTER_REJECT;
            }
            if (inSkippedAncestor(node)) {
                return NodeFilter.FILTER_REJECT;
            }
            pattern.lastIndex = 0;
            return pattern.test(node.nodeValue) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT;
        }
    });

    var targets = [];
    var current;
    while ((current = walker.nextNode())) {
        targets.push(current);
    }
    if (!targets.length) {
        return;
    }

    var firstMark = null;

    targets.forEach(function (node) {
        var text = node.nodeValue;
        var frag = document.createDocumentFragment();
        var lastIndex = 0;
        var match;
        pattern.lastIndex = 0;
        while ((match = pattern.exec(text))) {
            if (match.index > lastIndex) {
                frag.appendChild(document.createTextNode(text.slice(lastIndex, match.index)));
            }
            var mark = document.createElement('mark');
            mark.textContent = match[0];
            if (!firstMark) {
                firstMark = mark;
            }
            frag.appendChild(mark);
            lastIndex = match.index + match[0].length;
            if (match.index === pattern.lastIndex) {
                pattern.lastIndex++; // guard against any zero-length match
            }
        }
        if (lastIndex < text.length) {
            frag.appendChild(document.createTextNode(text.slice(lastIndex)));
        }
        node.parentNode.replaceChild(frag, node);
    });

    // Scroll to the first match — but only if a native text-fragment scroll hasn't
    // already moved us down the page (whole-word matches). requestAnimationFrame
    // lets the browser's own scroll settle first.
    if (firstMark) {
        window.requestAnimationFrame(function () {
            if (window.scrollY < 4 && typeof firstMark.scrollIntoView === 'function') {
                firstMark.scrollIntoView({ block: 'center' });
            }
        });
    }
})();
