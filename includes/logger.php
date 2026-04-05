<?php

/**
 * Structured Logger
 *
 * Writes log messages to stderr as structured text. In containers, stderr
 * is captured by the orchestrator (OpenShift/Docker) and available via
 * `oc logs` or `docker logs`. On traditional servers, PHP's error_log
 * directive routes stderr to the configured error log file.
 *
 * Usage:
 *   app_log('info', 'User logged in', ['idir' => 'jsmith']);
 *   app_log('error', 'API request failed', ['url' => $url, 'status' => 500]);
 *   app_log('warning', 'Rate limit exceeded');
 */

/**
 * Log a message to stderr with timestamp, level, and optional context.
 *
 * @param string $level   Log level: debug, info, warning, error
 * @param string $message Human-readable message
 * @param array  $context Optional key-value pairs for structured data
 */
function app_log(string $level, string $message, array $context = []): void
{
    $entry = date('Y-m-d H:i:s') . ' [' . strtoupper($level) . '] ' . $message;
    if (!empty($context)) {
        $entry .= ' ' . json_encode($context, JSON_UNESCAPED_SLASHES);
    }
    file_put_contents('php://stderr', $entry . "\n", FILE_APPEND);
}
