/**
 * LSApp front-end analytics beacon (#424, Phase 3).
 *
 * Drop-in for content hosted OUTSIDE the servers whose access logs we already
 * read (LearningHUB/Moodle, GitHub Pages, other gov hosts):
 *
 *   <script async referrerpolicy="no-referrer" src="https://<public host>/analytics/a.js" data-site="ITEM-1234"></script>
 *   <noscript><img referrerpolicy="no-referrer" src="https://<public host>/analytics/collect.php?s=ITEM-1234" alt=""></noscript>
 *
 * WHY JS (per CLAUDE.md's "hard justification + graceful degradation" rule):
 * this script IS the product — it is the only way to learn about a page view
 * on a host we do not control. It has no dependencies and reads
 * the configured course label and the referring hostname, when available.
 *
 * HOW: it requests collect.php as an image with the course label and optional
 * referring hostname. Both files must be served from the public host without
 * authentication. The private app uses IIS Basic Authentication with an IDIR
 * credential prompt; the beacon does not attempt to authenticate learners.
 * collect.php writes nothing; its IIS access-log line is the record.
 *
 * Without JavaScript, the noscript pixel still records an anonymous course view.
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
    // Never send the referring URL: remove its credentials, port, path, query
    // and fragment here, before the request can reach IIS access logs.
    var params = 's=' + encodeURIComponent(script.getAttribute('data-site') || '') + '&_=' + Date.now();
    try {
        if (document.referrer) {
            var referrer = new URL(document.referrer);
            var hostname = referrer.hostname.toLowerCase().replace(/\.$/, '');
            var hostnamePattern = /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/;
            if ((referrer.protocol === 'https:' || referrer.protocol === 'http:')
                && hostname.length <= 253 && hostnamePattern.test(hostname)) {
                params += '&rh=' + encodeURIComponent(hostname);
            }
        }
    } catch (error) {
        // Missing, inaccessible or malformed referrers must not lose the view.
    }
    var img = new Image(1, 1);
    img.referrerPolicy = 'no-referrer';
    img.src = base + 'collect.php?' + params;
})();
