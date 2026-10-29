<?php

/** Authentication-only experiment; deliberately disconnected from publishing/scheduling. */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();
require_once __DIR__ . '/../includes/learninghub_auth_probe.php';

$login = false;
$envFile = null;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--login') {
        $login = true;
    } elseif (str_starts_with($argument, '--env-file=')) {
        $envFile = substr($argument, strlen('--env-file='));
    } elseif ($argument === '--help') {
        echo "Usage: php tools/learninghub-auth-probe.php [--login [--env-file=/private/path/.env]]\n";
        echo "Default: inspect without credentials. --login attempts the two-step IDIR form login once.\n";
        echo "Secrets come from IDIR_USER/IDIR_PASS environment variables or the explicitly named file.\n";
        exit(0);
    } else {
        fwrite(STDERR, "Unknown option. Use --help.\n");
        exit(1);
    }
}

try {
    if (!extension_loaded('curl') || !extension_loaded('dom')) {
        throw new RuntimeException('PHP cURL and DOM extensions are required.');
    }
    if ($envFile !== null && !$login) {
        throw new RuntimeException('--env-file requires --login.');
    }
    $credentials = $login ? learningHubProbeCredentials($envFile) : null;
    $log = static function (string $message): void {
        echo $message . PHP_EOL;
    };
    exit(learningHubProbeRun(learningHubProbeTransport(), $log, $credentials));
} catch (RuntimeException $exception) {
    // All RuntimeException messages in the probe are fixed text plus a numeric cURL code.
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable $exception) {
    fwrite(STDERR, "Probe failed unexpectedly; details withheld to avoid exposing login data.\n");
    exit(1);
}
