<?php

/**
 * Structured Logger
 *
 * Writes log messages via PHP's error_log(), which routes to whatever the
 * SAPI has configured: stderr in containers (captured by OpenShift/Docker),
 * the configured error log file under IIS/FastCGI or Apache, and syslog
 * where that's set up. Using error_log() avoids writing directly to
 * php://stderr, which is not a reliable file descriptor under IIS FastCGI.
 *
 * Usage:
 *   app_log('info', 'User logged in', ['idir' => 'jsmith']);
 *   app_log('error', 'API request failed', ['url' => $url, 'status' => 500]);
 *   app_log('warning', 'Rate limit exceeded');
 */

/**
 * Log a message via error_log() with level and optional structured context.
 *
 * @param string $level   Log level: debug, info, warning, error
 * @param string $message Human-readable message
 * @param array  $context Optional key-value pairs for structured data
 */
function app_log(string $level, string $message, array $context = []): void
{
    $entry = '[' . strtoupper($level) . '] ' . $message;
    if (!empty($context)) {
        $entry .= ' ' . json_encode($context, JSON_UNESCAPED_SLASHES);
    }
    error_log($entry);
}
