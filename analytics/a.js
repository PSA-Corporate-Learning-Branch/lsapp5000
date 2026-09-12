/**
 * LSApp front-end analytics beacon (#424, Phase 3).
 *
 * Drop-in for content hosted OUTSIDE the servers whose access logs we already
 * read (LearningHUB/Moodle, GitHub Pages, other gov hosts):
 *
 *   <script async referrerpolicy="no-referrer" src="https://<lsapp host>/lsapp/analytics/a.js" data-site="ITEM-1234"></script>
 *   <noscript><img referrerpolicy="no-referrer" src="https://<lsapp host>/lsapp/analytics/collect.php?s=ITEM-1234" alt=""></noscript>
 *
 * WHY JS (per CLAUDE.md's "hard justification + graceful degradation" rule):
 * this script IS the product — it is the only way to learn about a page view
 * on a host we do not control. It has no dependencies and reads
 * only the configured course label.
 *
 * HOW: it requests collect.php as an <img> with the course label in the query string.
 * An image request is chosen over fetch/sendBeacon deliberately: it needs no
 * CORS, and Windows Integrated Auth silently authenticates image subresources
 * to intranet-zone hosts on domain-joined browsers — that is what puts the
 * IDIR on the log line. collect.php writes nothing; the IIS access log line
 * for the request is the record.
 *
 * GRACEFUL DEGRADATION: without JS the <noscript> pixel still records a hit
 * against the configured course label. Off-network,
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
    var base = script.src.replace(/a\.js(\?.*)?$/, '');
    if (base === script.src) {
        return;
    }
    // Only an administrator-registered course label; never read learner URLs,
    // page titles or referrers. Browser JS is needed for the fallback request.
    var params = 's=' + encodeURIComponent(script.getAttribute('data-site') || '') + '&_=' + Date.now();
    var img = new Image(1, 1);
    img.referrerPolicy = 'no-referrer';
    var fallback = script.getAttribute('data-fallback');
    if (fallback) {
        img.onerror = function () {
            var retry = new Image(1, 1);
            retry.referrerPolicy = 'no-referrer';
            retry.src = fallback + (fallback.indexOf('?') === -1 ? '?' : '&') + params;
        };
    }
    img.src = base + 'collect.php?' + params;
})();
