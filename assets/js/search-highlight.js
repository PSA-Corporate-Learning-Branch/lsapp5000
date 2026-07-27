/**
 * search-highlight.js — highlight search terms on any page, with a dismiss control.
 *
 * Progressive enhancement: when a page is loaded with a `?hl=<terms>` query
 * parameter, every case-insensitive, substring occurrence of those terms inside
 * the main content area is wrapped in <mark>. This is what makes a search result
 * click land on the destination with the term lit up "wherever it appears" —
 * including inside longer words (e.g. "print" inside "prints"). It replaces the
 * old browser-native URL text-fragment (#:~:text=), which only lit the first
 * whole-word match and could not be turned off.
 *
 * When at least one match is highlighted, a small floating control appears so the
 * viewer can turn the highlighting off: clicking "Clear" (or pressing Escape)
 * unwraps every <mark> this script added and drops `hl` from the address bar so a
 * refresh or bookmark won't re-highlight.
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
    var marks = []; // every <mark> this script creates, so we can unwrap exactly these on Clear.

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
            mark.className = 'search-hl';
            mark.textContent = match[0];
            marks.push(mark);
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

    if (!marks.length) {
        return;
    }

    // Scroll to the first match — but only if the browser hasn't already scrolled
    // us down the page (e.g. following a #anchor in the URL). requestAnimationFrame
    // lets any such scroll settle first.
    if (firstMark) {
        window.requestAnimationFrame(function () {
            if (window.scrollY < 4 && typeof firstMark.scrollIntoView === 'function') {
                firstMark.scrollIntoView({ block: 'center' });
            }
        });
    }

    // --- Dismiss control -----------------------------------------------------
    // A small floating pill so the viewer can turn highlighting off.

    function clearHighlights() {
        marks.forEach(function (m) {
            if (m.parentNode) {
                m.parentNode.replaceChild(document.createTextNode(m.textContent), m);
            }
        });
        marks = [];
        // Merge the text nodes we just split so the DOM is left as we found it.
        if (root && typeof root.normalize === 'function') {
            root.normalize();
        }
        if (toast && toast.parentNode) {
            toast.parentNode.removeChild(toast);
        }
        document.removeEventListener('keydown', onKeydown);
        // Drop ?hl= so a refresh or bookmarked copy of this URL won't re-highlight.
        try {
            var url = new URL(window.location.href);
            url.searchParams.delete('hl');
            window.history.replaceState(null, '', url.pathname + url.search + url.hash);
        } catch (e) {
            /* Older browsers without the URL API: leave the address bar as-is. */
        }
    }

    function onKeydown(e) {
        if (e.key === 'Escape') {
            clearHighlights();
        }
    }

    var toast = document.createElement('div');
    toast.className = 'search-hl-toast position-fixed bottom-0 start-50 translate-middle-x mb-3';
    toast.style.zIndex = '1080';
    toast.setAttribute('role', 'status');

    var pill = document.createElement('div');
    pill.className = 'd-inline-flex align-items-center gap-2 bg-body border rounded-pill shadow px-3 py-2 small';

    var icon = document.createElement('i');
    icon.className = 'bi bi-highlighter';
    icon.setAttribute('aria-hidden', 'true');

    var label = document.createElement('span');
    label.appendChild(document.createTextNode('Highlighting '));
    var strong = document.createElement('strong');
    strong.textContent = '“' + term + '”';
    label.appendChild(strong);

    var clearBtn = document.createElement('button');
    clearBtn.type = 'button';
    clearBtn.className = 'btn btn-sm btn-outline-secondary rounded-pill py-0';
    clearBtn.textContent = 'Clear';
    clearBtn.setAttribute('aria-label', 'Clear search highlighting');
    clearBtn.addEventListener('click', clearHighlights);

    pill.appendChild(icon);
    pill.appendChild(label);
    pill.appendChild(clearBtn);
    toast.appendChild(pill);
    document.body.appendChild(toast);

    document.addEventListener('keydown', onKeydown);
})();
