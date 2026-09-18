<?php

/**
 * Analytics beacon collector (#424, Phase 3) — deliberately write-nothing.
 *
 * The drop-in script (a.js) requests this file as an image with a registered
 * course label (s=), an optional referring hostname (rh=), and a cache-busting
 * timestamp (_=). It never sends a page or referrer URL. This endpoint does nothing but
 * return a 1×1 transparent GIF that must never be cached: the IIS access log
 * line for the request IS the record. cs-uri-query carries the beacon
 * parameters, and the ingester decodes them into ordinary course hits.
 *
 * Serve this file and a.js from the public host with anonymous access. The
 * private app uses IIS Basic Authentication with IDIR credentials; this public
 * endpoint must allow anonymous requests. It has no database or app
 * dependencies and records no learner identity. Keep the analytics UI private.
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
