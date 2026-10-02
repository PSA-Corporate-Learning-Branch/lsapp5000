#!/usr/bin/env php
<?php

/**
 * Security Scanner
 *
 * Runs local security checks matching the GitHub Actions workflow.
 * Works on Windows, macOS, and Linux.
 *
 * Usage:
 *   composer security          # Run all checks
 *   php scripts/security-scan.php
 *   php scripts/security-scan.php --semgrep  # Include Semgrep (requires installation)
 */

$projectRoot = dirname(__DIR__);
$exitCode = 0;
$includeSemgrep = in_array('--semgrep', $argv) || in_array('-s', $argv);

echo "\n";
echo "========================================\n";
echo "  Security Scanner - OWASP Top 10\n";
echo "========================================\n\n";

// -----------------------------------------------------------------------------
// 1. Composer Audit - Check for vulnerable dependencies
// -----------------------------------------------------------------------------
echo "[1/5] Dependency Audit (composer audit)\n";
echo str_repeat('-', 40) . "\n";

$composerResult = runCommand('composer audit --format=plain 2>&1');
if ($composerResult['code'] !== 0) {
    echo $composerResult['output'];
    echo "\n!! Vulnerable dependencies found\n";
    $exitCode = 1;
} else {
    echo "OK - No known vulnerabilities in dependencies\n";
}
echo "\n";

// -----------------------------------------------------------------------------
// 2. Check for hardcoded secrets
// -----------------------------------------------------------------------------
echo "[2/5] Hardcoded Secrets Check\n";
echo str_repeat('-', 40) . "\n";

$secretPatterns = [
    'password\s*=\s*[\'"][a-zA-Z0-9!@#$%^&*]{8,}[\'"]',
    'secret\s*=\s*[\'"][a-zA-Z0-9!@#$%^&*]{8,}[\'"]',
    'api_key\s*=\s*[\'"][a-zA-Z0-9_-]{16,}[\'"]',
    'apikey\s*=\s*[\'"][a-zA-Z0-9_-]{16,}[\'"]',
];

$secretsFound = [];
$phpFiles = getPhpFiles($projectRoot);

foreach ($phpFiles as $file) {
    $content = file_get_contents($file);
    $relativePath = str_replace($projectRoot . DIRECTORY_SEPARATOR, '', $file);

    foreach ($secretPatterns as $pattern) {
        if (preg_match('/' . $pattern . '/i', $content, $matches)) {
            // Exclude false positives
            if (!preg_match('/placeholder|example|test|REDACTED|\$_/i', $matches[0])) {
                $secretsFound[] = "$relativePath: {$matches[0]}";
            }
        }
    }
}

if (!empty($secretsFound)) {
    echo "!! Potential hardcoded secrets found:\n";
    foreach (array_slice($secretsFound, 0, 10) as $finding) {
        echo "   - $finding\n";
    }
    if (count($secretsFound) > 10) {
        echo "   ... and " . (count($secretsFound) - 10) . " more\n";
    }
    $exitCode = 1;
} else {
    echo "OK - No obvious hardcoded secrets detected\n";
}
echo "\n";

// -----------------------------------------------------------------------------
// 3. Check for dangerous PHP functions
// -----------------------------------------------------------------------------
echo "[3/5] Dangerous PHP Functions (OWASP A03: Injection)\n";
echo str_repeat('-', 40) . "\n";

$dangerousFunctions = [
    'eval' => 'Code injection risk',
    'exec' => 'Command injection risk',
    'shell_exec' => 'Command injection risk',
    'system' => 'Command injection risk',
    'passthru' => 'Command injection risk',
    'proc_open' => 'Command injection risk',
    'popen' => 'Command injection risk',
    'assert' => 'Code injection risk (with string argument)',
];

// Directories and files where exec-family functions are expected (CLI tools, backend infra, super-admin pages)
$execAllowedPrefixes = [
    'tools/',
    'scripts/',
    'includes/scheduler.php',
    'includes/db_connection.php',
    'includes/secondary_db.php',
    'includes/course_repo_convert_service.php',
    // Portable Pandoc is launched with a shell-free argv array, fixed flags,
    // timeout and resource limits after an admin-only DOCX upload is validated.
    'includes/documentation_import_service.php',
    'sync/',
    'settings/',
];

$dangerousFound = [];

foreach ($phpFiles as $file) {
    $rawContent = file_get_contents($file);
    $relativePath = str_replace($projectRoot . DIRECTORY_SEPARATOR, '', $file);

    // Extract only PHP code, dropping inline HTML, comments, and docblocks, so a
    // function name mentioned in a comment or in markup doesn't trigger a false
    // positive. The tokenizer also keeps matches out of unrelated string content.
    $content = '';
    foreach (@token_get_all($rawContent) as $token) {
        if (is_array($token)) {
            if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML, T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG], true)) {
                continue;
            }
            $content .= $token[1];
        } else {
            $content .= $token;
        }
    }

    $isBackendScript = false;
    foreach ($execAllowedPrefixes as $prefix) {
        if (str_starts_with($relativePath, $prefix)) {
            $isBackendScript = true;
            break;
        }
    }

    foreach ($dangerousFunctions as $func => $risk) {
        if ($isBackendScript && in_array($func, ['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen'])) {
            continue;
        }
        // Negative lookbehind for -> excludes PDO method calls ($db->exec)
        // Negative lookbehind for \w excludes matches inside words/HTML text
        if (preg_match('/(?<!->)(?<!\w)' . $func . '\s*\(/i', $content)) {
            $dangerousFound[] = "$relativePath: $func() - $risk";
        }
    }
}

if (!empty($dangerousFound)) {
    echo "FAIL - Dangerous functions found (review for proper input validation):\n";
    foreach ($dangerousFound as $finding) {
        echo "   - $finding\n";
    }
    $exitCode = 1;
} else {
    echo "OK - No dangerous PHP functions detected\n";
}
echo "\n";

// -----------------------------------------------------------------------------
// 4. Check for SQL injection patterns
// -----------------------------------------------------------------------------
echo "[4/5] SQL Injection Patterns (OWASP A03: Injection)\n";
echo str_repeat('-', 40) . "\n";

$sqlInjectionPatterns = [
    '/\->query\s*\(\s*["\'].*\$/' => 'String interpolation in query()',
    '/\->exec\s*\(\s*["\'].*\$/' => 'String interpolation in exec()',
    '/"SELECT.*\$_/' => 'Direct use of superglobal in SQL',
    '/"INSERT.*\$_/' => 'Direct use of superglobal in SQL',
    '/"UPDATE.*\$_/' => 'Direct use of superglobal in SQL',
    '/"DELETE.*\$_/' => 'Direct use of superglobal in SQL',
];

$sqlInjectionFound = [];
$safeSqlInterpolationFiles = [
    'includes/import_verifier.php',
    'queries/includes/query_helpers.php',
    // course.php:661 — hardcoded SQL `"SELECT name, sort_order FROM
    // course_team_roles ORDER BY sort_order, name"`. The regex matches
    // because `.*` greedily extends past the closing quote to the `$r` in
    // the surrounding `foreach (... as $r) {`. No actual interpolation.
    'course.php',
    // includes/scheduling_config_service.php:121 — `$where` is set inline
    // by the function to either `'WHERE is_active = 1'` or `''` based on
    // a boolean parameter. No user input, no SQL injection surface.
    'includes/scheduling_config_service.php',
    // includes/curriculum_dashboard_service.php — the catalog-gaps coverage/drill-down
    // build queries from cmTaxonomyDimensions(), whose SQL fragments are hardcoded (no
    // user input). The drill-down's $term is matched against those fixed dimension keys
    // before any query runs, and $limit is a bound int. No SQL injection surface.
    'includes/curriculum_dashboard_service.php',
];

// Exclude test and maintenance directories to keep the scan focused on runtime app code.
$sqlCheckFiles = getPhpFiles($projectRoot, ['vendor', 'tests', 'scripts', 'tools', 'artifacts', 'storage']);

foreach ($sqlCheckFiles as $file) {
    $content = file_get_contents($file);
    $relativePath = str_replace($projectRoot . DIRECTORY_SEPARATOR, '', $file);

    if (in_array($relativePath, $safeSqlInterpolationFiles, true)) {
        continue;
    }

    foreach ($sqlInjectionPatterns as $pattern => $description) {
        if (preg_match($pattern, $content)) {
            $sqlInjectionFound[] = "$relativePath: $description";
        }
    }
}

if (!empty($sqlInjectionFound)) {
    echo "!! Potential SQL injection vulnerabilities:\n";
    foreach (array_unique($sqlInjectionFound) as $finding) {
        echo "   - $finding\n";
    }
    echo "\n   Recommendation: Use prepared statements with bound parameters\n";
    $exitCode = 1;
} else {
    echo "OK - No obvious SQL injection patterns detected\n";
}
echo "\n";

// -----------------------------------------------------------------------------
// 5. Check for XSS vulnerabilities
// -----------------------------------------------------------------------------
echo "[5/5] XSS Vulnerabilities (OWASP A03: Injection)\n";
echo str_repeat('-', 40) . "\n";

$xssPatterns = [
    '/echo\s+\$_(GET|POST|REQUEST|COOKIE)\s*\[/' => 'Direct echo of superglobal',
    '/print\s+\$_(GET|POST|REQUEST|COOKIE)\s*\[/' => 'Direct print of superglobal',
    '/<\?=\s*\$_(GET|POST|REQUEST|COOKIE)\s*\[/' => 'Direct output of superglobal',
];

$xssFound = [];

foreach ($phpFiles as $file) {
    $content = file_get_contents($file);
    $relativePath = str_replace($projectRoot . DIRECTORY_SEPARATOR, '', $file);

    foreach ($xssPatterns as $pattern => $description) {
        if (preg_match($pattern, $content)) {
            $xssFound[] = "$relativePath: $description";
        }
    }
}

if (!empty($xssFound)) {
    echo "!! Potential XSS vulnerabilities:\n";
    foreach (array_unique($xssFound) as $finding) {
        echo "   - $finding\n";
    }
    echo "\n   Recommendation: Use htmlspecialchars() for output\n";
    $exitCode = 1;
} else {
    echo "OK - No obvious XSS patterns detected\n";
}
echo "\n";

// -----------------------------------------------------------------------------
// Optional: Semgrep scan
// -----------------------------------------------------------------------------
if ($includeSemgrep) {
    echo "[+] Semgrep OWASP Scan\n";
    echo str_repeat('-', 40) . "\n";

    // Check if semgrep is installed
    $semgrepCheck = runCommand('semgrep --version 2>&1');
    if ($semgrepCheck['code'] !== 0) {
        echo "!! Semgrep not installed. Install with:\n";
        echo "   brew install semgrep    # macOS\n";
        echo "   pip install semgrep     # pip\n\n";
    } else {
        echo "Running Semgrep (this may take a moment)...\n\n";
        $semgrepCmd = 'semgrep --config p/owasp-top-ten --config p/php --config p/security-audit --exclude vendor .';
        passthru($semgrepCmd, $semgrepCode);
        if ($semgrepCode !== 0) {
            $exitCode = 1;
        }
    }
    echo "\n";
} else {
    echo "Tip: Run with --semgrep flag for full OWASP scan:\n";
    echo "     composer security -- --semgrep\n";
    echo "     php scripts/security-scan.php --semgrep\n\n";
}

// -----------------------------------------------------------------------------
// Summary
// -----------------------------------------------------------------------------
echo "========================================\n";
if ($exitCode === 0) {
    echo "  All checks passed!\n";
} else {
    echo "  Issues found - please review above\n";
}
echo "========================================\n\n";

exit($exitCode);

// -----------------------------------------------------------------------------
// Helper functions
// -----------------------------------------------------------------------------

function runCommand(string $command): array
{
    $output = [];
    $code = 0;
    exec($command, $output, $code);
    return [
        'output' => implode("\n", $output),
        'code' => $code,
    ];
}

// storage/ is gitignored runtime data (databases, logs, local demo scripts) and
// tracks no PHP; phpcs and PHPStan already skip it.
function getPhpFiles(string $directory, array $excludeDirs = ['vendor', 'tests', 'artifacts', 'storage']): array
{
    $files = [];

    // Prune dot-directories before descending into them. SKIP_DOTS only drops
    // `.` and `..`, so without this the walk enters `.git` (dead weight) and
    // `.claude/worktrees/<name>`, which holds a complete second checkout of
    // this repo. Every allowlisted finding then re-reports under a path the
    // prefix allowlists below cannot match — `.claude/worktrees/x/tools/foo.php`
    // does not start with `tools/` — and the pre-push gate fails on a clean
    // tree (#425). phpcs.xml already excludes `.claude/*` and PHPStan skips
    // dot-directories by default; this keeps the third walker consistent.
    $iterator = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            static function (SplFileInfo $current): bool {
                return !($current->isDir() && str_starts_with($current->getFilename(), '.'));
            }
        )
    );

    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $path = $file->getPathname();
            $excluded = false;
            foreach ($excludeDirs as $dir) {
                if (strpos($path, DIRECTORY_SEPARATOR . $dir . DIRECTORY_SEPARATOR) !== false) {
                    $excluded = true;
                    break;
                }
            }
            if (!$excluded) {
                $files[] = $path;
            }
        }
    }

    return $files;
}
