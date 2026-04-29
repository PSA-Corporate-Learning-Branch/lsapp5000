<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * One-off: rewrite markdown links in docs/ that point at literal absolute
 * filesystem paths like /Users/ahaggett/LSApp/lsapp5000/foo/bar.md:1 — the
 * server treats those as host-rooted URLs and they 404.
 *
 * Rewrites:
 *   - .md files under docs/ -> relative-from-current-file (so the doc
 *     hub's link rewriter routes them via github-doc.php?path=...).
 *   - Anything else -> GitHub blob URL with optional #L<N> line anchor.
 *
 * Usage:
 *   php tools/fix_doc_absolute_links.php
 *   php tools/fix_doc_absolute_links.php --dry-run
 */

$dryRun = in_array('--dry-run', $argv ?? [], true);

$repoRoot = realpath(__DIR__ . '/..');
$docsRoot = $repoRoot . '/docs';
$absPrefix = '/Users/ahaggett/LSApp/lsapp5000/';
$githubBase = 'https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/';

function relPath(string $fromDir, string $toFile): string
{
    $from = explode('/', trim($fromDir, '/'));
    $to = explode('/', trim($toFile, '/'));
    while ($from && $to && $from[0] === $to[0]) {
        array_shift($from);
        array_shift($to);
    }
    $up = str_repeat('../', count($from));
    return ($up === '' ? './' : $up) . implode('/', $to);
}

$pattern = '#\[([^\]]*)\]\(/Users/ahaggett/LSApp/lsapp5000/([^)\s]+?)(?::(\d+))?\)#';

$files = [];
$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($docsRoot));
foreach ($rii as $f) {
    if ($f->isFile() && $f->getExtension() === 'md') {
        $files[] = $f->getPathname();
    }
}

$totalChanges = 0;
$totalFiles = 0;

foreach ($files as $file) {
    $original = file_get_contents($file);
    $relSource = ltrim(substr($file, strlen($repoRoot)), '/'); // e.g. docs/development/codebase-guide.md
    $sourceDir = dirname($relSource); // e.g. docs/development

    $changes = 0;
    $updated = preg_replace_callback($pattern, function ($m) use ($sourceDir, $githubBase, &$changes) {
        $text = $m[1];
        $repoPath = ltrim($m[2], '/');
        $line = $m[3] ?? '';
        $changes++;

        $isMdInDocs = str_starts_with($repoPath, 'docs/') && str_ends_with($repoPath, '.md');
        if ($isMdInDocs) {
            // Drop line number — meaningless in rendered markdown.
            return '[' . $text . '](' . relPath($sourceDir, $repoPath) . ')';
        }

        $url = $githubBase . $repoPath;
        if ($line !== '') {
            $url .= '#L' . $line;
        }
        return '[' . $text . '](' . $url . ')';
    }, $original);

    if ($changes > 0) {
        $totalChanges += $changes;
        $totalFiles++;
        $tag = $dryRun ? '[dry-run] ' : '';
        echo $tag . "$relSource: $changes link(s)\n";
        if (!$dryRun) {
            file_put_contents($file, $updated);
        }
    }
}

echo "\n";
echo ($dryRun ? '[dry-run] ' : '') . "Files updated: $totalFiles\n";
echo ($dryRun ? '[dry-run] ' : '') . "Links fixed:   $totalChanges\n";
