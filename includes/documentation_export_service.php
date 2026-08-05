<?php

/**
 * Word-document export for the GitHub-backed documentation mini-CMS.
 *
 * Converts a page's stored Markdown to a downloadable .docx via the same
 * portable Pandoc executable and shell-free process runner the import side
 * uses (reversed: gfm -> docx). Relative images are fetched and staged so
 * Pandoc can embed them, and an invisible LSAppDocPath custom property is
 * written into the package so a re-uploaded copy can be matched back to the
 * page it came from (round-trip editing).
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/documentation_service.php';
require_once __DIR__ . '/documentation_import_service.php';

function documentationExportRoot(?string $override = null): string
{
    $root = $override ?? (UPLOADS_DIR . 'docs-export');
    return rtrim($root, '/\\');
}

/**
 * Convert a stored documentation page to a Word document.
 *
 * @param callable(list<string>,int):array{code:int,stdout:string,stderr:string,timed_out:bool}|null $runner
 * @param callable(string):(array{bytes:string,mime:string}|null)|null $imageFetcher
 * @return array<string,mixed>
 */
function exportDocumentationDocx(
    PDO $db,
    string $path,
    ?callable $runner = null,
    ?string $binary = null,
    ?callable $imageFetcher = null,
    ?string $rootOverride = null
): array {
    $binary = $binary ?? PANDOC_BINARY_PATH;
    $runner = $runner ?? 'documentationImportRunProcess';
    $imageFetcher = $imageFetcher ?? 'documentationExportFetchImageBytes';

    $path = trim($path);
    $stmt = $db->prepare('SELECT title, content FROM github_docs WHERE path = :path');
    $stmt->execute([':path' => $path]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return ['ok' => false, 'error' => 'not_found', 'message' => 'That documentation page does not exist.'];
    }
    $markdown = (string)($row['content'] ?? '');
    $title = trim((string)($row['title'] ?? ''));
    if ($title === '') {
        $title = (string)pathinfo($path, PATHINFO_FILENAME);
    }

    // Surface a missing/broken Pandoc as a clean message rather than a raw
    // conversion failure the user can do nothing with.
    $health = documentationPandocHealthCheck($binary, $runner);
    if (!$health['ok']) {
        return [
            'ok' => false,
            'error' => 'pandoc_unavailable',
            'message' => 'Word export is unavailable: ' . ($health['message'] ?? 'Pandoc is not configured.'),
        ];
    }

    $root = documentationExportRoot($rootOverride);
    if (!is_dir($root) && !mkdir($root, 0700, true) && !is_dir($root)) {
        return ['ok' => false, 'error' => 'storage_failed', 'message' => 'Could not create the export directory.'];
    }
    documentationExportPrune($root);

    $id = bin2hex(random_bytes(16));
    $directory = $root . DIRECTORY_SEPARATOR . $id;
    if (!mkdir($directory, 0700, true)) {
        return ['ok' => false, 'error' => 'storage_failed', 'message' => 'Could not create an export work directory.'];
    }

    $staged = documentationExportStageImages($markdown, dirname($path), $directory, $imageFetcher);
    $markdown = $staged['markdown'];
    $warnings = $staged['warnings'];

    $inputPath = $directory . DIRECTORY_SEPARATOR . 'input.md';
    $outputPath = $directory . DIRECTORY_SEPARATOR . 'output.docx';
    if (file_put_contents($inputPath, $markdown) === false) {
        documentationImportRemoveTree($directory);
        return ['ok' => false, 'error' => 'storage_failed', 'message' => 'Could not stage Markdown for conversion.'];
    }

    // No --sandbox: Pandoc must read the images we staged onto the resource
    // path, and the input is our own database Markdown, not an untrusted
    // upload. The run is still shell-free, time-bounded and memory-capped.
    $command = [
        $binary,
        '--from=gfm',
        '--to=docx',
        '--resource-path=' . $directory,
        '--output=' . $outputPath,
        $inputPath,
        '+RTS',
        '-M512M',
        '-RTS',
    ];
    $process = $runner($command, DOCUMENTATION_IMPORT_TIMEOUT_SECONDS);

    if (!empty($process['timed_out'])) {
        documentationImportRemoveTree($directory);
        return ['ok' => false, 'error' => 'conversion_timeout', 'message' => 'Pandoc exceeded the export time limit.'];
    }
    if ((int)$process['code'] !== 0) {
        $detail = trim((string)($process['stderr'] ?: $process['stdout']));
        documentationImportRemoveTree($directory);
        return [
            'ok' => false,
            'error' => 'conversion_failed',
            'message' => $detail !== '' ? $detail : 'Pandoc could not produce a Word document.',
        ];
    }
    if (!is_file($outputPath) || (int)filesize($outputPath) <= 0) {
        documentationImportRemoveTree($directory);
        return ['ok' => false, 'error' => 'conversion_failed', 'message' => 'Pandoc completed without producing a document.'];
    }

    documentationExportInjectPathMarker($outputPath, $path);

    $slug = slugifyDocumentationFilename($title);
    $slug = $slug !== '' ? (string)preg_replace('/\.md$/', '', $slug) : 'document';
    $filename = $slug . '.docx';

    return [
        'ok' => true,
        'directory' => $directory,
        'docx_path' => $outputPath,
        'filename' => $filename,
        'title' => $title,
        'warnings' => $warnings,
    ];
}

/**
 * Fetch and stage a page's relative images so Pandoc can embed them, rewriting
 * each reference to the flat staged filename. Remote (http/https/data) images
 * are left untouched; images that cannot be fetched are left as authored and
 * reported as warnings so nothing is silently dropped.
 *
 * @param callable(string):(array{bytes:string,mime:string}|null) $fetcher
 * @return array{markdown:string,warnings:list<string>,count:int}
 */
function documentationExportStageImages(
    string $markdown,
    string $pageDir,
    string $workDirectory,
    callable $fetcher
): array {
    $warnings = [];
    $stagedByRepoPath = [];
    $counter = 0;
    $totalBytes = 0;
    $extByMime = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    $rewritten = preg_replace_callback(
        '/!\[([^\]]*)\]\(\s*([^)\s]+)(\s+"[^"]*")?\s*\)/',
        function (array $m) use (
            &$warnings,
            &$stagedByRepoPath,
            &$counter,
            &$totalBytes,
            $extByMime,
            $pageDir,
            $workDirectory,
            $fetcher
        ): string {
            $alt = $m[1];
            $src = trim($m[2]);
            $title = $m[3] ?? '';

            if (preg_match('~^(?:https?:|data:|mailto:|#)~i', $src) === 1) {
                return $m[0];
            }

            $repoPath = documentationResolveRelativePath($pageDir, $src);
            if ($repoPath === '') {
                return $m[0];
            }
            if (isset($stagedByRepoPath[$repoPath])) {
                return '![' . $alt . '](' . $stagedByRepoPath[$repoPath] . $title . ')';
            }
            if ($counter >= DOCUMENTATION_IMPORT_MAX_MEDIA_FILES) {
                $warnings[] = 'Too many images to export; ' . $repoPath . ' was left as a link.';
                return $m[0];
            }

            $image = $fetcher($repoPath);
            if ($image === null) {
                $warnings[] = 'Could not fetch image for export: ' . $repoPath;
                return $m[0];
            }
            $mime = strtolower($image['mime']);
            if (!isset($extByMime[$mime])) {
                $warnings[] = 'Unsupported image type (' . ($mime ?: 'unknown') . ') for ' . $repoPath;
                return $m[0];
            }
            $bytes = $image['bytes'];
            $totalBytes += strlen($bytes);
            if ($totalBytes > DOCUMENTATION_IMPORT_MAX_MEDIA_BYTES) {
                $warnings[] = 'Export image budget exceeded; ' . $repoPath . ' was left as a link.';
                return $m[0];
            }

            $name = 'img' . ($counter + 1) . '.' . $extByMime[$mime];
            if (file_put_contents($workDirectory . DIRECTORY_SEPARATOR . $name, $bytes) === false) {
                $warnings[] = 'Could not stage image for export: ' . $repoPath;
                return $m[0];
            }
            $counter++;
            $stagedByRepoPath[$repoPath] = $name;
            return '![' . $alt . '](' . $name . $title . ')';
        },
        $markdown
    );

    return [
        'markdown' => is_string($rewritten) ? $rewritten : $markdown,
        'warnings' => $warnings,
        'count' => $counter,
    ];
}

/**
 * Default image fetcher: read a repo image via the GitHub API, reusing the
 * 24-hour cache the image proxy (github-image.php) populates so repeat
 * exports and already-viewed pages don't re-hit the API.
 *
 * @return array{bytes:string,mime:string}|null
 */
function documentationExportFetchImageBytes(string $repoPath): ?array
{
    if (!function_exists('githubApiRequest')) {
        require_once __DIR__ . '/github_client.php';
    }

    $repoPath = trim($repoPath, '/');
    if ($repoPath === '' || !str_starts_with($repoPath, 'docs/')) {
        return null;
    }
    $ext = strtolower(pathinfo($repoPath, PATHINFO_EXTENSION));
    $mimeByExt = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
    ];
    if (!isset($mimeByExt[$ext])) {
        return null;
    }

    $cacheDir = STORAGE_DIR . 'cache' . DIRECTORY_SEPARATOR . 'github' . DIRECTORY_SEPARATOR;
    $cacheFile = $cacheDir . preg_replace('/[^a-zA-Z0-9._-]/', '_', 'img-' . $repoPath);
    if (is_file($cacheFile) && (time() - (int)filemtime($cacheFile)) < 86400) {
        $cached = @file_get_contents($cacheFile);
        if ($cached !== false && $cached !== '') {
            return ['bytes' => $cached, 'mime' => $mimeByExt[$ext]];
        }
    }

    $owner = 'PSA-Corporate-Learning-Branch';
    $repo = 'lsapp5000';
    $data = githubApiRequest('/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/contents/' . $repoPath);
    if (!is_array($data) || !isset($data['content'])) {
        return null;
    }
    $bytes = base64_decode((string)$data['content'], true);
    if ($bytes === false || $bytes === '') {
        return null;
    }

    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0755, true);
    }
    @file_put_contents($cacheFile, $bytes);

    return ['bytes' => $bytes, 'mime' => $mimeByExt[$ext]];
}

/**
 * Write an invisible LSAppDocPath custom document property into a .docx so a
 * re-uploaded copy can be matched back to its source page. Word preserves
 * custom properties across edit-and-save, so the marker survives the round
 * trip. Idempotent: replaces the property/relationship if already present.
 */
function documentationExportInjectPathMarker(string $docxPath, string $docPath): bool
{
    $zip = new ZipArchive();
    if ($zip->open($docxPath) !== true) {
        return false;
    }

    $encodedPath = htmlspecialchars($docPath, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $custom = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/custom-properties"'
        . ' xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
        . '<property fmtid="{D5CDD505-2E9C-101B-9397-08002B2CF9AE}" pid="2" name="LSAppDocPath">'
        . '<vt:lpwstr>' . $encodedPath . '</vt:lpwstr>'
        . '</property></Properties>';
    if ($zip->addFromString('docProps/custom.xml', $custom) === false) {
        $zip->close();
        return false;
    }

    $types = $zip->getFromName('[Content_Types].xml');
    if (!is_string($types)) {
        $zip->close();
        return false;
    }
    if (!str_contains($types, '/docProps/custom.xml')) {
        $override = '<Override PartName="/docProps/custom.xml"'
            . ' ContentType="application/vnd.openxmlformats-officedocument.custom-properties+xml"/>';
        $types = str_replace('</Types>', $override . '</Types>', $types);
        $zip->addFromString('[Content_Types].xml', $types);
    }

    $rels = $zip->getFromName('_rels/.rels');
    if (!is_string($rels)) {
        $zip->close();
        return false;
    }
    if (!str_contains($rels, 'custom-properties')) {
        $relId = documentationExportUniqueRelationshipId($rels);
        $relationship = '<Relationship Id="' . $relId . '"'
            . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/custom-properties"'
            . ' Target="docProps/custom.xml"/>';
        $rels = str_replace('</Relationships>', $relationship . '</Relationships>', $rels);
        $zip->addFromString('_rels/.rels', $rels);
    }

    return $zip->close();
}

/**
 * Read the LSAppDocPath round-trip marker back out of a .docx, if present.
 */
function documentationExportReadPathMarker(string $docxPath): ?string
{
    $zip = new ZipArchive();
    if ($zip->open($docxPath) !== true) {
        return null;
    }
    $custom = $zip->getFromName('docProps/custom.xml');
    $zip->close();
    if (!is_string($custom) || $custom === '') {
        return null;
    }
    if (preg_match('/name="LSAppDocPath"[^>]*>\s*<vt:lpwstr>(.*?)<\/vt:lpwstr>/s', $custom, $m) === 1) {
        return html_entity_decode(trim($m[1]), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
    return null;
}

function documentationExportUniqueRelationshipId(string $rels): string
{
    $max = 0;
    if (preg_match_all('/Id="rId(\d+)"/', $rels, $matches) !== false) {
        foreach ($matches[1] as $number) {
            $max = max($max, (int)$number);
        }
    }
    return 'rId' . ($max + 1);
}

function documentationExportPrune(?string $rootOverride = null): void
{
    $root = documentationExportRoot($rootOverride);
    if (!is_dir($root)) {
        return;
    }
    $cutoff = time() - DOCUMENTATION_IMPORT_MAX_AGE_SECONDS;
    foreach (scandir($root) ?: [] as $entry) {
        if (!preg_match('/^[a-f0-9]{32}$/', $entry)) {
            continue;
        }
        $directory = $root . DIRECTORY_SEPARATOR . $entry;
        if ((int)filemtime($directory) < $cutoff) {
            documentationImportRemoveTree($directory);
        }
    }
}
