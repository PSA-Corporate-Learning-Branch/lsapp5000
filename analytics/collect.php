<?php

/**
 * Analytics beacon collector (#424, Phase 3) — deliberately write-nothing.
 *
 * The drop-in script (a.js) requests this file as an image with the tracked
 * page in the query string (u=, r=, t=, s=). This endpoint does nothing but
 * return a 1×1 transparent GIF that must never be cached: the IIS access log
 * line for the request IS the record — cs-username carries the IDIR on the
 * SSO host, cs-uri-query carries the beacon parameters — and the ingester
 * (includes/analytics_service.php, analyticsBuildHit) decodes collector lines
 * into ordinary hits. So there is no database, no application code, no auth
 * of its own (IIS Windows auth applies on the intranet host exactly as it does
 * to every other file; on the NonSSO host it is anonymous by design), and no
 * PHP-side attack surface beyond emitting 42 bytes.
 *
 * Public by design: it may be served from the NonSSO host too (junction, like
 * ical/), so off-network learners' beacons still count anonymously.
 */

if (!headers_sent()) {
    header('Content-Type: image/gif');
    header('Content-Length: 42');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('X-Content-Type-Options: nosniff');
}
// 1×1 transparent GIF (42 bytes).
echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
