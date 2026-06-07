<?php

/**
 * iCal feed directory — no listing.
 *
 * The real endpoint is feed.php?t=<token>. Hitting the bare directory must not
 * enumerate anything or hint at the URL scheme.
 */

http_response_code(403);
header('Content-Type: text/plain; charset=utf-8');
echo 'Forbidden.';
