<?php

/** Authentication-only experiment; deliberately disconnected from publishing/scheduling. */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();
require_once __DIR__ . '/../includes/learninghub_auth_probe.php';
require_once __DIR__ . '/../includes/learninghub_wordpress_probe.php';

$login = false;
$wordpress = false;
$envFile = null;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--login') {
        $login = true;
    } elseif ($argument === '--wordpress') {
        $login = true;
        $wordpress = true;
    } elseif (str_starts_with($argument, '--env-file=')) {
        $envFile = substr($argument, strlen('--env-file='));
    } elseif ($argument === '--help') {
        echo "Usage: php tools/learninghub-auth-probe.php [--login | --wordpress] [--env-file=/private/path/.env]\n";
        echo "Default: inspect without credentials. --login attempts the two-step IDIR form login once.\n";
        echo "--wordpress also verifies WordPress login and sync-page access, without running a sync.\n";
        echo "Credentials: IDIR_USER/IDIR_PASS, plus LH_USER/LH_PASS for --wordpress, in the environment or named file.\n";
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
        throw new RuntimeException('--env-file requires --login or --wordpress.');
    }
    $credentials = $login ? learningHubProbeCredentials($envFile, $wordpress) : null;
    $log = static function (string $message): void {
        echo $message . PHP_EOL;
    };
    $request = learningHubProbeTransport();
    $result = learningHubProbeRun($request, $log, $credentials);
    if ($result === 0 && $wordpress && $credentials !== null) {
        $result = learningHubWordPressProbeRun($request, $log, $credentials);
    } elseif ($result === 0) {
        $log('This proves gateway access only; use --wordpress to check WordPress account and sync-page access.');
    }
    exit($result);
} catch (RuntimeException $exception) {
    // All RuntimeException messages in the probe are fixed text plus a numeric cURL code.
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable $exception) {
    fwrite(STDERR, "Probe failed unexpectedly; details withheld to avoid exposing login data.\n");
    exit(1);
}
