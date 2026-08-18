/**
 * LSApp front-end analytics beacon (#424, Phase 3).
 *
 * Drop-in for content hosted OUTSIDE the servers whose access logs we already
 * read (LearningHUB/Moodle, GitHub Pages, other gov hosts):
 *
 *   <script async src="https://<lsapp host>/lsapp/analytics/a.js" data-site="ITEM-1234"></script>
 *   <noscript><img src="https://<lsapp host>/lsapp/analytics/collect.php?s=ITEM-1234" alt=""></noscript>
 *
 * WHY JS (per CLAUDE.md's "hard justification + graceful degradation" rule):
 * this script IS the product — it is the only way to learn about a page view
 * on a host we do not control. It is ~15 lines, has no dependencies, and reads
 * nothing but the page URL, referrer and title.
 *
 * HOW: it requests collect.php as an <img> with the page in the query string.
 * An image request is chosen over fetch/sendBeacon deliberately: it needs no
 * CORS, and Windows Integrated Auth silently authenticates image subresources
 * to intranet-zone hosts on domain-joined browsers — that is what puts the
 * IDIR on the log line. collect.php writes nothing; the IIS access log line
 * for the request is the record.
 *
 * GRACEFUL DEGRADATION: without JS the <noscript> pixel still records a hit
 * (page = the collector's Referer, when the browser sends one). Off-network,
 * the request fails silently — no error, nothing counted, page unaffected.
 *
 * Optional: data-fallback="https://<public host>/lsapp/analytics/collect.php"
 * retries the beacon anonymously against a second (public) collector when the
 * first is unreachable (learner off the network).
 */
(function () {
    'use strict';
    var script = document.currentScript;
    if (!script) {
        var all = document.getElementsByTagName('script');
        script = all[all.length - 1];
    }
    if (!script || !script.src) {
        return;
    }
    function stripQuery(url) {
        if (!url) { return ''; }
        var cut = url.indexOf('?');
        if (cut > -1) { url = url.slice(0, cut); }
        cut = url.indexOf('#');
        return cut > -1 ? url.slice(0, cut) : url;
    }

    var base = script.src.replace(/a\.js(\?.*)?$/, '');
    if (base === script.src) {
        return;
    }
    var params = [
        // Origin + path only. The parser discards query strings anyway, but the
        // raw request still lands verbatim in the collector's IIS log beside
        // cs-username — outside the de-identification horizon and the retention
        // prune. Moodle and CHEFS URLs carry ids and email addresses.
        'u=' + encodeURIComponent(location.origin + location.pathname),
        'r=' + encodeURIComponent(stripQuery(document.referrer)),
        't=' + encodeURIComponent((document.title || '').slice(0, 200)),
        's=' + encodeURIComponent(script.getAttribute('data-site') || ''),
        '_=' + Date.now()
    ].join('&');
    var img = new Image(1, 1);
    var fallback = script.getAttribute('data-fallback');
    if (fallback) {
        img.onerror = function () {
            var retry = new Image(1, 1);
            retry.src = fallback + (fallback.indexOf('?') === -1 ? '?' : '&') + params;
        };
    }
    img.src = base + 'collect.php?' + params;
})();
