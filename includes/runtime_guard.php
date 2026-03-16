<?php

/**
 * Runtime guard helpers for restricting script execution contexts.
 */

/**
 * Block direct web execution for scripts intended to run from CLI only.
 */
function enforceCliOnly(): void
{
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Forbidden: CLI access only.\n";
        exit;
    }
}

