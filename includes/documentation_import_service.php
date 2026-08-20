<?php

/**
 * Word-document import service for the GitHub-backed documentation mini-CMS.
 *
 * Uploaded DOCX files are validated as real OpenXML packages, converted by a
 * configured portable Pandoc executable in a private UUID work directory, and
 * held for an owner-bound preview before any GitHub writes occur.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/documentation_service.php';

/**
 * @param array<string,mixed> $file
 * @return array{ok:bool,error?:string,message?:string,size?:int,mime?:string}
 */
function validateDocumentationDocxUpload(array $file): array
{
    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) {
        $message = match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The uploaded file is too large.',
            UPLOAD_ERR_PARTIAL => 'The upload did not complete.',
            UPLOAD_ERR_NO_FILE => 'Choose a Word document to upload.',
            default => 'The upload failed (code ' . $error . ').',
        };
        return ['ok' => false, 'error' => 'upload_failed', 'message' => $message];
    }

    $name = basename((string)($file['name'] ?? ''));
    if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'docx') {
        return [
            'ok' => false,
            'error' => 'invalid_extension',
            'message' => 'Only modern Word .docx files are supported.',
        ];
    }

    $reportedSize = (int)($file['size'] ?? 0);
    if ($reportedSize > DOCUMENTATION_IMPORT_MAX_BYTES) {
        return [
            'ok' => false,
            'error' => 'too_large',
            'message' => 'The Word document exceeds the 10 MB upload limit.',
        ];
    }

    $tmpName = (string)($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_file($tmpName) || !is_readable($tmpName)) {
        return ['ok' => false, 'error' => 'unreadable', 'message' => 'The uploaded file is not readable.'];
    }

    $actualSize = (int)filesize($tmpName);
    if ($actualSize <= 0) {
        return ['ok' => false, 'error' => 'empty', 'message' => 'The uploaded file is empty.'];
    }
    if ($actualSize > DOCUMENTATION_IMPORT_MAX_BYTES) {
        return [
            'ok' => false,
            'error' => 'too_large',
            'message' => 'The Word document exceeds the 10 MB upload limit.',
        ];
    }

    $zip = new ZipArchive();
    $opened = @$zip->open($tmpName);
    if ($opened !== true) {
        return [
            'ok' => false,
            'error' => 'invalid_docx',
            'message' => 'The file is not a readable Word DOCX package.',
        ];
    }

    $hasContentTypes = $zip->locateName('[Content_Types].xml', ZipArchive::FL_NOCASE) !== false;
    $hasDocument = $zip->locateName('word/document.xml', ZipArchive::FL_NOCASE) !== false;
    $uncompressedBytes = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if (is_array($stat)) {
            $uncompressedBytes += (int)$stat['size'];
        }
        if ($uncompressedBytes > DOCUMENTATION_IMPORT_MAX_UNCOMPRESSED_BYTES) {
            break;
        }
    }
    $zip->close();

    if (!$hasContentTypes || !$hasDocument) {
        return [
            'ok' => false,
            'error' => 'invalid_docx',
            'message' => 'The file does not contain a Word document.',
        ];
    }
    if ($uncompressedBytes > DOCUMENTATION_IMPORT_MAX_UNCOMPRESSED_BYTES) {
        return [
            'ok' => false,
            'error' => 'too_large_expanded',
            'message' => 'The Word document expands beyond the conversion safety limit.',
        ];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = strtolower(trim((string)$finfo->file($tmpName)));

    return ['ok' => true, 'size' => $actualSize, 'mime' => $mime];
}

/**
 * Execute a process without invoking a command shell.
 *
 * @param list<string> $command
 * @return array{code:int,stdout:string,stderr:string,timed_out:bool}
 */
function documentationImportRunProcess(array $command, int $timeoutSeconds): array
{
    $descriptors = [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $pipes = [];
    $processWarning = '';
    set_error_handler(
        static function (int $severity, string $message) use (&$processWarning): bool {
            $processWarning = $message;
            return true;
        }
    );
    try {
        $process = proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
    } finally {
        restore_error_handler();
    }
    if (!is_resource($process)) {
        return [
            'code' => -1,
            'stdout' => '',
            'stderr' => $processWarning !== '' ? $processWarning : 'Could not start process.',
            'timed_out' => false,
        ];
    }

    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $start = microtime(true);
    $timedOut = false;
    $status = proc_get_status($process);

    while ($status['running']) {
        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);

        if ((microtime(true) - $start) >= $timeoutSeconds) {
            $timedOut = true;
            proc_terminate($process);
            usleep(100000);
            $status = proc_get_status($process);
            if ($status['running']) {
                proc_terminate($process, 9);
            }
            break;
        }

        usleep(10000);
        $status = proc_get_status($process);
    }

    $stdout .= (string)stream_get_contents($pipes[1]);
    $stderr .= (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $knownExitCode = (int)$status['exitcode'];
    $closedExitCode = proc_close($process);
    $exitCode = $knownExitCode >= 0 ? $knownExitCode : $closedExitCode;

    return [
        'code' => $timedOut ? -1 : $exitCode,
        'stdout' => $stdout,
        'stderr' => $stderr,
        'timed_out' => $timedOut,
    ];
}

/**
 * @param callable(list<string>,int):array{code:int,stdout:string,stderr:string,timed_out:bool}|null $runner
 * @return array{ok:bool,error?:string,message?:string,version?:string,output?:string}
 */
function documentationPandocHealthCheck(?string $binary = null, ?callable $runner = null): array
{
    $binary = $binary ?? PANDOC_BINARY_PATH;
    if ($runner === null) {
        $isAbsolute = str_starts_with($binary, '/')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $binary) === 1
            || str_starts_with($binary, '\\\\');
        if ($isAbsolute && !is_file($binary)) {
            return [
                'ok' => false,
                'error' => 'unavailable',
                'message' => 'The configured Pandoc binary does not exist: ' . $binary,
            ];
        }
        if ($isAbsolute && DIRECTORY_SEPARATOR !== '\\' && !is_executable($binary)) {
            return [
                'ok' => false,
                'error' => 'unavailable',
                'message' => 'The configured Pandoc binary is not executable: ' . $binary,
            ];
        }
    }
    $runner = $runner ?? 'documentationImportRunProcess';
    $result = $runner([$binary, '--version'], 8);

    if (!empty($result['timed_out'])) {
        return ['ok' => false, 'error' => 'timeout', 'message' => 'Pandoc health check timed out.'];
    }
    if ((int)$result['code'] !== 0) {
        $detail = trim((string)($result['stderr'] ?: $result['stdout']));
        return [
            'ok' => false,
            'error' => 'unavailable',
            'message' => $detail !== '' ? $detail : 'Pandoc could not be started.',
        ];
    }

    $output = trim((string)$result['stdout']);
    if (!preg_match('/\bpandoc(?:\.exe)?\s+([0-9]+(?:\.[0-9]+)+)/i', $output, $matches)) {
        return [
            'ok' => false,
            'error' => 'unexpected_output',
            'message' => 'The configured executable did not return a Pandoc version.',
        ];
    }

    return ['ok' => true, 'version' => $matches[1], 'output' => $output];
}

/**
 * Convert pasted HTML (e.g. copied from a web page) to GitHub-Flavored Markdown
 * via Pandoc. Pandoc drops scripts, styles, and messy attributes, so the output
 * is clean Markdown; images stay as their original URLs (not fetched). Reuses
 * the shell-free runner and the configured binary.
 *
 * @param callable(list<string>,int):array{code:int,stdout:string,stderr:string,timed_out:bool}|null $runner
 * @return array{ok:bool,error?:string,message?:string,markdown?:string}
 */
function convertDocumentationHtmlToMarkdown(
    string $html,
    ?callable $runner = null,
    ?string $binary = null
): array {
    $binary = $binary ?? PANDOC_BINARY_PATH;
    $runner = $runner ?? 'documentationImportRunProcess';

    $html = trim($html);
    if ($html === '') {
        return ['ok' => true, 'markdown' => ''];
    }
    if (strlen($html) > DOCUMENTATION_HTML_PASTE_MAX_BYTES) {
        return ['ok' => false, 'error' => 'too_large', 'message' => 'The pasted HTML is too large to convert.'];
    }

    // Strip presentational cruft (divs, spans, classes, inline styles, scripts,
    // column groups) first. Web HTML is full of wrappers Pandoc can only
    // represent as raw HTML, which the doc renderer (Parsedown safe mode) then
    // escapes into visible tags. Cleaning to semantic HTML lets Pandoc produce
    // real Markdown — including proper pipe tables.
    $html = documentationSanitizePastedHtml($html);
    if (trim($html) === '') {
        return ['ok' => true, 'markdown' => ''];
    }

    $health = documentationPandocHealthCheck($binary, $runner);
    if (!$health['ok']) {
        return [
            'ok' => false,
            'error' => 'pandoc_unavailable',
            'message' => 'HTML paste conversion is unavailable: ' . ($health['message'] ?? 'Pandoc is not configured.'),
        ];
    }

    $tmpIn = tempnam(sys_get_temp_dir(), 'lsapp-html-');
    if ($tmpIn === false || file_put_contents($tmpIn, $html) === false) {
        if (is_string($tmpIn)) {
            @unlink($tmpIn);
        }
        return ['ok' => false, 'error' => 'storage_failed', 'message' => 'Could not stage the HTML for conversion.'];
    }

    // --sandbox limits Pandoc's IO to the input file we passed; it never fetches
    // remote resources, so pasted image URLs are preserved as-is. Markdown is
    // written to stdout and captured by the runner.
    // -raw_html drops any HTML Pandoc still can't express as Markdown after the
    // clean-up, so nothing leaks through as escaped tags on the saved page.
    $command = [
        $binary,
        '--sandbox',
        '--from=html',
        '--to=gfm-raw_html',
        '--wrap=none',
        $tmpIn,
        '+RTS',
        '-M256M',
        '-RTS',
    ];
    $process = $runner($command, DOCUMENTATION_HTML_PASTE_TIMEOUT_SECONDS);
    @unlink($tmpIn);

    if (!empty($process['timed_out'])) {
        return ['ok' => false, 'error' => 'conversion_timeout', 'message' => 'HTML conversion timed out.'];
    }
    if ((int)$process['code'] !== 0) {
        $detail = trim((string)($process['stderr'] ?: $process['stdout']));
        return [
            'ok' => false,
            'error' => 'conversion_failed',
            'message' => $detail !== '' ? $detail : 'Pandoc could not convert the pasted HTML.',
        ];
    }

    return ['ok' => true, 'markdown' => normalizeDocumentationImportMarkdown((string)$process['stdout'])];
}

/**
 * Reduce pasted HTML to semantic markup Pandoc can turn into clean Markdown:
 * unwrap layout containers (div/span/etc.) keeping their text, drop scripts and
 * form controls, strip every attribute except link/image targets, and neutralise
 * unsafe URLs. Unknown/custom tags unwrap by default (allowlist of kept tags).
 */
function documentationSanitizePastedHtml(string $html): string
{
    $html = trim($html);
    if ($html === '') {
        return '';
    }

    $doc = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    // The XML encoding hint keeps multibyte text intact; the body wrapper gives
    // a single subtree to serialise back from.
    $loaded = $doc->loadHTML(
        '<?xml encoding="UTF-8"?><html><body>' . $html . '</body></html>',
        LIBXML_NONET
    );
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) {
        return '';
    }

    $body = $doc->getElementsByTagName('body')->item(0);
    if (!$body instanceof DOMElement) {
        return '';
    }

    documentationSanitizeHtmlChildren($body);

    $out = '';
    foreach (iterator_to_array($body->childNodes) as $child) {
        $fragment = $doc->saveHTML($child);
        if (is_string($fragment)) {
            $out .= $fragment;
        }
    }
    return trim($out);
}

/**
 * Recursively clean an element's children in place (depth-first).
 */
function documentationSanitizeHtmlChildren(DOMElement $parent): void
{
    static $keep = null;
    static $remove = null;
    static $block = null;
    static $attributes = null;
    if ($keep === null) {
        $keep = array_fill_keys([
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'br', 'hr', 'a', 'img',
            'strong', 'b', 'em', 'i', 'u', 's', 'del', 'ins', 'code', 'pre',
            'blockquote', 'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tfoot',
            'tr', 'th', 'td', 'caption', 'dl', 'dt', 'dd', 'sub', 'sup', 'mark',
            'small', 'abbr', 'cite', 'q', 'kbd', 'samp', 'var',
        ], true);
        $remove = array_fill_keys([
            'script', 'style', 'head', 'title', 'meta', 'link', 'noscript',
            'iframe', 'object', 'embed', 'svg', 'canvas', 'video', 'audio',
            'source', 'track', 'input', 'select', 'textarea', 'option',
            'colgroup', 'col', 'base', 'applet',
        ], true);
        // Unwrapped block containers of inline content become paragraphs so
        // stacked containers (e.g. metric cards) don't run together.
        $block = array_fill_keys([
            'div', 'section', 'article', 'header', 'footer', 'nav', 'aside',
            'main', 'figure', 'figcaption', 'form', 'fieldset', 'address',
            'details', 'summary', 'center', 'hgroup', 'dialog',
        ], true);
        $attributes = ['a' => ['href' => true], 'img' => ['src' => true, 'alt' => true]];
    }

    foreach (iterator_to_array($parent->childNodes) as $node) {
        if ($node instanceof DOMComment) {
            $parent->removeChild($node);
            continue;
        }
        if (!($node instanceof DOMElement)) {
            continue; // keep text nodes verbatim
        }

        $tag = strtolower($node->tagName);
        if (isset($remove[$tag])) {
            $parent->removeChild($node);
            continue;
        }

        documentationSanitizeHtmlChildren($node);

        if (!isset($keep[$tag])) {
            if (isset($block[$tag]) && !documentationSanitizeHasBlockChild($node)) {
                if (documentationSanitizeIsEmptyNode($node)) {
                    // Emptied container (e.g. a decorative bar with no text) → drop.
                    $parent->removeChild($node);
                } else {
                    // Block container of inline content → a paragraph, so it stays
                    // visually separated from its siblings after conversion.
                    $paragraph = $node->ownerDocument->createElement('p');
                    while ($node->firstChild !== null) {
                        $paragraph->appendChild($node->firstChild);
                    }
                    $parent->replaceChild($paragraph, $node);
                }
            } else {
                // Inline wrapper, or a block that holds other blocks: promote the
                // cleaned children in place and drop the tag.
                while ($node->firstChild !== null) {
                    $parent->insertBefore($node->firstChild, $node);
                }
                $parent->removeChild($node);
            }
            continue;
        }

        $allowed = $attributes[$tag] ?? [];
        foreach (iterator_to_array($node->attributes) as $attribute) {
            $name = strtolower($attribute->name);
            if (!isset($allowed[$name])) {
                $node->removeAttribute($attribute->name);
                continue;
            }
            $allowData = ($name === 'src');
            if (documentationSanitizeIsUnsafeUrl($attribute->value, $allowData)) {
                $node->removeAttribute($attribute->name);
            }
        }
    }
}

function documentationSanitizeIsUnsafeUrl(string $url, bool $allowData): bool
{
    if (preg_match('~^\s*(?:javascript|vbscript)\s*:~i', $url) === 1) {
        return true;
    }
    if (!$allowData && preg_match('~^\s*data\s*:~i', $url) === 1) {
        return true;
    }
    return false;
}

/**
 * True if a node has a direct child that is block-level — meaning it can't be
 * safely wrapped in a <p> (which may only contain inline content).
 */
function documentationSanitizeHasBlockChild(DOMElement $node): bool
{
    static $blockChild = null;
    if ($blockChild === null) {
        $blockChild = array_fill_keys([
            'p', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption',
            'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'h1', 'h2', 'h3', 'h4', 'h5',
            'h6', 'blockquote', 'pre', 'hr', 'figure',
        ], true);
    }
    foreach ($node->childNodes as $child) {
        if ($child instanceof DOMElement && isset($blockChild[strtolower($child->tagName)])) {
            return true;
        }
    }
    return false;
}

/**
 * True if a node carries no meaningful content — no element children (an <img>
 * or <br> counts as content) and no non-whitespace text.
 */
function documentationSanitizeIsEmptyNode(DOMElement $node): bool
{
    foreach ($node->childNodes as $child) {
        if ($child instanceof DOMElement) {
            return false;
        }
    }
    return trim($node->textContent) === '';
}

function documentationImportRoot(?string $override = null): string
{
    $root = $override ?? (UPLOADS_DIR . 'docs-conversion');
    return rtrim($root, '/\\');
}

/**
 * @param array<string,mixed> $file
 * @param callable(list<string>,int):array{code:int,stdout:string,stderr:string,timed_out:bool}|null $runner
 * @return array<string,mixed>
 */
function createDocumentationImport(
    array $file,
    string $owner,
    ?string $rootOverride = null,
    ?string $binary = null,
    ?callable $runner = null
): array {
    $validation = validateDocumentationDocxUpload($file);
    if (!$validation['ok']) {
        return $validation;
    }

    $owner = trim($owner);
    if ($owner === '') {
        return ['ok' => false, 'error' => 'invalid_owner', 'message' => 'An authenticated owner is required.'];
    }

    $root = documentationImportRoot($rootOverride);
    if (!is_dir($root) && !mkdir($root, 0700, true) && !is_dir($root)) {
        return [
            'ok' => false,
            'error' => 'storage_failed',
            'message' => 'Could not create the document conversion directory.',
        ];
    }
    pruneDocumentationImports($root);

    $id = bin2hex(random_bytes(16));
    $directory = $root . DIRECTORY_SEPARATOR . $id;
    if (!mkdir($directory, 0700, true)) {
        return [
            'ok' => false,
            'error' => 'storage_failed',
            'message' => 'Could not create an isolated conversion directory.',
        ];
    }

    $source = $directory . DIRECTORY_SEPARATOR . 'source.docx';
    $tmpName = (string)$file['tmp_name'];
    if (!@move_uploaded_file($tmpName, $source) && !@copy($tmpName, $source)) {
        documentationImportRemoveTree($directory);
        return [
            'ok' => false,
            'error' => 'storage_failed',
            'message' => 'Could not store the uploaded Word document.',
        ];
    }

    $converted = convertDocumentationDocx(
        $source,
        $directory,
        $binary ?? PANDOC_BINARY_PATH,
        $runner
    );
    if (!$converted['ok']) {
        documentationImportRemoveTree($directory);
        return $converted;
    }

    // Round-trip anchor: if this .docx was exported from a hub page it carries
    // an LSAppDocPath marker naming its source page. Read it before the source
    // is unlinked so a re-upload can offer to update that page in place.
    $sourcePath = null;
    require_once __DIR__ . '/documentation_export_service.php';
    $marker = documentationExportReadPathMarker($source);
    if (is_string($marker) && $marker !== '') {
        $sourcePath = $marker;
    }

    if (is_file($source) && !@unlink($source)) {
        documentationImportRemoveTree($directory);
        return [
            'ok' => false,
            'error' => 'storage_failed',
            'message' => 'Could not remove the source Word document after conversion.',
        ];
    }

    $sourceName = basename((string)($file['name'] ?? 'document.docx'));
    $fallbackTitle = trim((string)pathinfo($sourceName, PATHINFO_FILENAME));
    $title = extractDocumentationTitle((string)$converted['markdown'], $fallbackTitle);
    $metadata = [
        'id' => $id,
        'owner' => $owner,
        'source_name' => $sourceName,
        'created_at' => time(),
        'title' => $title,
        'source_path' => $sourcePath,
        'media' => array_map(
            static fn (array $item): array => [
                'relative_path' => $item['relative_path'],
                'mime' => $item['mime'],
                'size' => $item['size'],
                'sha256' => $item['sha256'],
            ],
            $converted['media']
        ),
    ];
    $metadataJson = json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (
        $metadataJson === false
        || file_put_contents($directory . DIRECTORY_SEPARATOR . 'metadata.json', $metadataJson) === false
    ) {
        documentationImportRemoveTree($directory);
        return ['ok' => false, 'error' => 'storage_failed', 'message' => 'Could not save import metadata.'];
    }

    return [
        'ok' => true,
        'id' => $id,
        'title' => $title,
        'source_name' => $sourceName,
        'source_path' => $sourcePath,
        'markdown' => $converted['markdown'],
        'media' => $converted['media'],
    ];
}

/**
 * @param callable(list<string>,int):array{code:int,stdout:string,stderr:string,timed_out:bool}|null $runner
 * @return array<string,mixed>
 */
function convertDocumentationDocx(
    string $source,
    string $workDirectory,
    string $binary,
    ?callable $runner = null
): array {
    $mediaDirectory = $workDirectory . DIRECTORY_SEPARATOR . 'media';
    $outputPath = $workDirectory . DIRECTORY_SEPARATOR . 'output.md';
    if (!is_dir($mediaDirectory) && !mkdir($mediaDirectory, 0700, true) && !is_dir($mediaDirectory)) {
        return ['ok' => false, 'error' => 'storage_failed', 'message' => 'Could not create the media directory.'];
    }

    $command = [
        $binary,
        '--sandbox',
        '--from=docx',
        '--to=gfm',
        '--wrap=none',
        '--track-changes=accept',
        '--extract-media=' . $mediaDirectory,
        '--output=' . $outputPath,
        $source,
        '+RTS',
        '-M512M',
        '-RTS',
    ];
    $runner = $runner ?? 'documentationImportRunProcess';
    $process = $runner($command, DOCUMENTATION_IMPORT_TIMEOUT_SECONDS);

    if (!empty($process['timed_out'])) {
        return [
            'ok' => false,
            'error' => 'conversion_timeout',
            'message' => 'Pandoc exceeded the conversion time limit.',
        ];
    }
    if ((int)$process['code'] !== 0) {
        $detail = trim((string)($process['stderr'] ?: $process['stdout']));
        return [
            'ok' => false,
            'error' => 'conversion_failed',
            'message' => $detail !== '' ? $detail : 'Pandoc could not convert the Word document.',
        ];
    }
    if (!is_file($outputPath) || !is_readable($outputPath)) {
        return [
            'ok' => false,
            'error' => 'conversion_failed',
            'message' => 'Pandoc completed without producing Markdown.',
        ];
    }

    $rawMarkdown = file_get_contents($outputPath);
    if ($rawMarkdown === false) {
        return ['ok' => false, 'error' => 'conversion_failed', 'message' => 'Could not read converted Markdown.'];
    }
    $markdown = documentationImportStripWorkPaths($rawMarkdown, $workDirectory);
    $markdown = normalizeDocumentationImportMarkdown($markdown);
    if (file_put_contents($outputPath, $markdown) === false) {
        return ['ok' => false, 'error' => 'storage_failed', 'message' => 'Could not save converted Markdown.'];
    }

    $media = collectDocumentationImportMedia($workDirectory, $mediaDirectory);
    if (!$media['ok']) {
        return $media;
    }

    return ['ok' => true, 'markdown' => $markdown, 'media' => $media['media']];
}

/**
 * Strip the conversion work directory out of pandoc's output.
 *
 * `--extract-media=DIR` makes pandoc rewrite every image reference as
 * `DIR/media/<file>`, reusing DIR *exactly as it was given* — and we give it
 * an absolute path. Everything downstream (media collection, the preview
 * rewrite, the commit rewrite) keys off paths relative to the work directory,
 * so the leftover prefix survived into GitHub as
 * `E:\WebSites\...\docs-conversion\<id>\media\<file>`: a link that resolves on
 * the conversion host and nowhere else (#434).
 *
 * The work directory is `<uploads>/docs-conversion/<32 hex chars>`, unique per
 * import, so removing it cannot collide with document text. Both separator
 * spellings are handled because pandoc joins its own segments with `/` even
 * when DIR arrived with Windows separators.
 */
function documentationImportStripWorkPaths(string $markdown, string $workDirectory): string
{
    $base = rtrim($workDirectory, '/\\');
    if ($base === '') {
        return $markdown;
    }

    $prefixes = [];
    foreach ([str_replace('\\', '/', $base), str_replace('/', '\\', $base)] as $spelling) {
        foreach (['/', '\\'] as $separator) {
            $prefix = $spelling . $separator;
            $prefixes[$prefix] = true;
            $prefixes[str_replace(' ', '%20', $prefix)] = true;
        }
    }

    return str_replace(array_keys($prefixes), '', $markdown);
}

function normalizeDocumentationImportMarkdown(string $markdown): string
{
    $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
    $markdown = preg_replace_callback(
        '/<img\b([^>]*)\/?>/i',
        static function (array $matches): string {
            $attributes = $matches[1];
            $src = documentationImportHtmlAttribute($attributes, 'src');
            if ($src === '') {
                return '';
            }
            $alt = documentationImportHtmlAttribute($attributes, 'alt');
            $alt = str_replace(["\n", "\r", '[', ']'], ['', '', '\\[', '\\]'], $alt);
            return '![' . $alt . '](' . str_replace(')', '%29', $src) . ')';
        },
        $markdown
    ) ?? $markdown;
    $markdown = preg_replace("/[ \t]+\n/", "\n", $markdown) ?? $markdown;
    $markdown = preg_replace("/\n{3,}/", "\n\n", $markdown) ?? $markdown;
    return rtrim($markdown) . "\n";
}

function documentationImportHtmlAttribute(string $attributes, string $name): string
{
    $quotedName = preg_quote($name, '/');
    if (!preg_match('/\b' . $quotedName . '\s*=\s*(["\'])(.*?)\1/is', $attributes, $matches)) {
        return '';
    }
    return html_entity_decode($matches[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * @return array<string,mixed>
 */
function collectDocumentationImportMedia(string $workDirectory, string $mediaDirectory): array
{
    if (!is_dir($mediaDirectory)) {
        return ['ok' => true, 'media' => []];
    }

    $allowedMimes = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];
    $media = [];
    $totalBytes = 0;
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($mediaDirectory, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $item) {
        if (!$item->isFile()) {
            continue;
        }
        if (count($media) >= DOCUMENTATION_IMPORT_MAX_MEDIA_FILES) {
            return [
                'ok' => false,
                'error' => 'too_many_media',
                'message' => 'The document contains more than '
                    . DOCUMENTATION_IMPORT_MAX_MEDIA_FILES . ' media files.',
            ];
        }

        $absolute = $item->getPathname();
        $size = (int)$item->getSize();
        $totalBytes += $size;
        if ($totalBytes > DOCUMENTATION_IMPORT_MAX_MEDIA_BYTES) {
            return [
                'ok' => false,
                'error' => 'media_too_large',
                'message' => 'Extracted document media exceeds the safety limit.',
            ];
        }

        $mime = strtolower(trim((string)$finfo->file($absolute)));
        if (!isset($allowedMimes[$mime])) {
            return [
                'ok' => false,
                'error' => 'unsupported_media',
                'message' => 'The document contains unsupported embedded media (' . ($mime ?: 'unknown') . ').',
            ];
        }
        $sha = hash_file('sha256', $absolute);
        if ($sha === false) {
            return ['ok' => false, 'error' => 'media_read_failed', 'message' => 'Could not hash extracted media.'];
        }

        $relative = substr($absolute, strlen(rtrim($workDirectory, '/\\')) + 1);
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', $relative);
        $media[] = [
            'relative_path' => $relative,
            'absolute_path' => $absolute,
            'mime' => $mime,
            'size' => $size,
            'sha256' => $sha,
        ];
    }

    usort(
        $media,
        static fn (array $a, array $b): int => strcmp($a['relative_path'], $b['relative_path'])
    );

    return ['ok' => true, 'media' => $media];
}

/**
 * @return array<string,mixed>
 */
function loadDocumentationImport(string $id, string $owner, ?string $rootOverride = null): array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
        return ['ok' => false, 'error' => 'not_found', 'message' => 'Import not found.'];
    }

    $root = documentationImportRoot($rootOverride);
    $directory = $root . DIRECTORY_SEPARATOR . $id;
    $metadataPath = $directory . DIRECTORY_SEPARATOR . 'metadata.json';
    $markdownPath = $directory . DIRECTORY_SEPARATOR . 'output.md';
    if (!is_file($metadataPath) || !is_file($markdownPath)) {
        return ['ok' => false, 'error' => 'not_found', 'message' => 'Import not found.'];
    }

    $metadataRaw = file_get_contents($metadataPath);
    $metadata = $metadataRaw !== false ? json_decode($metadataRaw, true) : null;
    if (!is_array($metadata) || ($metadata['id'] ?? '') !== $id) {
        return ['ok' => false, 'error' => 'not_found', 'message' => 'Import metadata is invalid.'];
    }
    if (strcasecmp(trim((string)($metadata['owner'] ?? '')), trim($owner)) !== 0) {
        return ['ok' => false, 'error' => 'forbidden', 'message' => 'This import belongs to another user.'];
    }
    if ((int)($metadata['created_at'] ?? 0) < time() - DOCUMENTATION_IMPORT_MAX_AGE_SECONDS) {
        documentationImportRemoveTree($directory);
        return ['ok' => false, 'error' => 'expired', 'message' => 'This import preview has expired.'];
    }

    $markdown = file_get_contents($markdownPath);
    if ($markdown === false) {
        return ['ok' => false, 'error' => 'not_found', 'message' => 'Converted Markdown is unavailable.'];
    }

    $media = [];
    foreach (($metadata['media'] ?? []) as $item) {
        if (!is_array($item)) {
            return ['ok' => false, 'error' => 'not_found', 'message' => 'Import media metadata is invalid.'];
        }
        $relative = (string)($item['relative_path'] ?? '');
        $absolute = documentationImportResolveMediaPath($directory, $relative);
        if ($absolute === null) {
            return ['ok' => false, 'error' => 'not_found', 'message' => 'Import media is unavailable.'];
        }
        $media[] = array_merge($item, ['absolute_path' => $absolute]);
    }

    $sourcePath = $metadata['source_path'] ?? null;
    $sourcePath = (is_string($sourcePath) && $sourcePath !== '') ? $sourcePath : null;

    return [
        'ok' => true,
        'id' => $id,
        'directory' => $directory,
        'source_name' => (string)($metadata['source_name'] ?? 'document.docx'),
        'created_at' => (int)$metadata['created_at'],
        'title' => (string)($metadata['title'] ?? ''),
        'source_path' => $sourcePath,
        'markdown' => $markdown,
        'media' => $media,
    ];
}

function documentationImportResolveMediaPath(string $directory, string $relative): ?string
{
    if (
        $relative === ''
        || str_contains($relative, "\0")
        || str_contains($relative, '\\')
        || !str_starts_with($relative, 'media/')
    ) {
        return null;
    }
    foreach (explode('/', $relative) as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            return null;
        }
    }

    $candidate = $directory . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $realDirectory = realpath($directory);
    $realCandidate = realpath($candidate);
    if (
        $realDirectory === false
        || $realCandidate === false
        || !str_starts_with($realCandidate, $realDirectory . DIRECTORY_SEPARATOR)
        || !is_file($realCandidate)
    ) {
        return null;
    }
    return $realCandidate;
}

/**
 * @param array<int,array<string,mixed>> $media
 * @return array<string,mixed>
 */
function rewriteDocumentationImportMedia(
    string $markdown,
    array $media,
    string $targetFolder,
    string $pageStem
): array {
    $targetFolder = trim($targetFolder, '/');
    $folderValidation = validateDocumentationPath($targetFolder . '/placeholder.md');
    if (!$folderValidation['ok']) {
        return ['ok' => false, 'error' => 'invalid_path', 'message' => $folderValidation['error']];
    }

    $pageStem = preg_replace('/[^A-Za-z0-9._-]+/', '-', $pageStem) ?? '';
    $pageStem = trim($pageStem, '.-_');
    if ($pageStem === '') {
        return ['ok' => false, 'error' => 'invalid_path', 'message' => 'A page filename is required.'];
    }

    $extensionByMime = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];
    $filesByPath = [];
    foreach ($media as $item) {
        $relative = (string)($item['relative_path'] ?? '');
        $mime = (string)($item['mime'] ?? '');
        $sha = (string)($item['sha256'] ?? '');
        $absolute = (string)($item['absolute_path'] ?? '');
        if (
            $relative === ''
            || $sha === ''
            || $absolute === ''
            || !is_file($absolute)
            || !isset($extensionByMime[$mime])
        ) {
            return ['ok' => false, 'error' => 'invalid_media', 'message' => 'Import media is invalid.'];
        }

        $filename = $pageStem . '-' . substr($sha, 0, 12) . '.' . $extensionByMime[$mime];
        $relativeTarget = 'media/' . $filename;
        $markdown = str_replace(
            [$relative, str_replace(' ', '%20', $relative)],
            $relativeTarget,
            $markdown
        );
        $repoPath = $targetFolder . '/' . $relativeTarget;
        if (!isset($filesByPath[$repoPath])) {
            $filesByPath[$repoPath] = [
                'source_path' => $absolute,
                'repo_path' => $repoPath,
                'relative_path' => $relativeTarget,
                'mime' => $mime,
                'size' => (int)($item['size'] ?? filesize($absolute)),
                'sha256' => $sha,
            ];
        }
    }

    return ['ok' => true, 'markdown' => $markdown, 'files' => array_values($filesByPath)];
}

function applyDocumentationImportTitle(string $markdown, string $title): string
{
    $title = trim(preg_replace('/[\r\n]+/', ' ', $title) ?? '');
    if ($title === '') {
        return $markdown;
    }
    if (preg_match('/\A\s*#\s+[^\n]*(?:\n|$)/', $markdown)) {
        return preg_replace(
            '/\A\s*#\s+[^\n]*(?:\n|$)/',
            '# ' . $title . "\n",
            $markdown,
            1
        ) ?? $markdown;
    }
    return '# ' . $title . "\n\n" . ltrim($markdown);
}

/**
 * Rewrite extracted-media references to the owner-gated preview endpoint.
 *
 * @param array<int,array<string,mixed>> $media
 */
function documentationImportPreviewMarkdown(
    string $markdown,
    string $id,
    array $media,
    string $basePath
): string {
    foreach ($media as $item) {
        $relative = (string)($item['relative_path'] ?? '');
        if ($relative === '') {
            continue;
        }
        $url = rtrim($basePath, '/')
            . '/documentation/import-media.php?id=' . rawurlencode($id)
            . '&file=' . rawurlencode($relative);
        $markdown = str_replace(
            [$relative, str_replace(' ', '%20', $relative)],
            $url,
            $markdown
        );
    }
    return $markdown;
}

/**
 * Commit a converted import to GitHub after the owner has reviewed it.
 *
 * When $updatePath is given (round-trip re-upload of an exported page) the
 * import updates that existing page in place — writing with its current sha,
 * skipping media that already exists, and notifying the page owner — instead
 * of creating a new page. The path is unchanged, so ownership, bookmarks, and
 * function links all persist.
 *
 * @param array<string,mixed> $user
 * @return array<string,mixed>
 */
function commitDocumentationImport(
    PDO $db,
    string $id,
    string $folder,
    string $filename,
    string $title,
    array $user,
    ?string $rootOverride = null,
    ?string $updatePath = null
): array {
    $owner = trim((string)($user['idir'] ?? ''));
    $import = loadDocumentationImport($id, $owner, $rootOverride);
    if (!$import['ok']) {
        return $import;
    }

    // Update mode: the round-trip marker (or an explicit choice) pins the target
    // page, so its own folder/filename win over the create-form fields.
    $isUpdate = is_string($updatePath) && trim($updatePath) !== '';
    if ($isUpdate) {
        $path = trim((string)$updatePath, '/');
        $folder = trim(dirname($path), '/');
        if ($folder === '.') {
            $folder = '';
        }
        $filename = basename($path);
    } else {
        $folder = trim($folder, '/');
        $filename = trim(basename($filename));
        if ($filename !== '' && !str_ends_with(strtolower($filename), '.md')) {
            $filename .= '.md';
        }
        if ($filename === '') {
            $filename = slugifyDocumentationFilename($title !== '' ? $title : $import['title']);
        }
        $path = $folder . '/' . $filename;
    }

    $preflight = preflightDocumentationWrite($db, $path, $user);
    if (!$preflight['ok']) {
        return $preflight;
    }

    $pageStem = (string)pathinfo($filename, PATHINFO_FILENAME);
    $rewritten = rewriteDocumentationImportMedia(
        (string)$import['markdown'],
        $import['media'],
        $folder,
        $pageStem
    );
    if (!$rewritten['ok']) {
        return $rewritten;
    }

    $writeCount = count($rewritten['files']) + 1;
    $rate = checkDocumentationRateLimit($db, $owner);
    if ($rate['remaining'] < $writeCount) {
        return [
            'ok' => false,
            'error' => 'rate_limited',
            'message' => 'This import needs ' . $writeCount
                . ' GitHub writes, but only ' . $rate['remaining'] . ' remain this hour.',
        ];
    }

    $repo = getDocumentationWriteRepo();
    $mediaToUpload = [];
    foreach ($rewritten['files'] as $mediaFile) {
        $existing = githubGetFileFresh(
            DOC_WRITE_REPO_OWNER,
            $repo,
            $mediaFile['repo_path'],
            DOC_WRITE_BRANCH
        );
        if ($existing['ok']) {
            if (!$isUpdate) {
                return [
                    'ok' => false,
                    'error' => 'media_collision',
                    'message' => 'An image already exists at ' . $mediaFile['repo_path'] . '.',
                ];
            }
            // Update: media filenames are content-hashed, so an existing name is
            // already the same bytes — skip the re-upload.
            continue;
        }
        if (($existing['error'] ?? '') !== 'not_found') {
            return $existing;
        }
        $mediaToUpload[] = $mediaFile;
    }

    $existingPage = githubGetFileFresh(DOC_WRITE_REPO_OWNER, $repo, $path, DOC_WRITE_BRANCH);
    $expectedSha = null;
    if ($isUpdate) {
        if (!$existingPage['ok']) {
            if (($existingPage['error'] ?? '') === 'not_found') {
                return [
                    'ok' => false,
                    'error' => 'update_target_missing',
                    'message' => 'The page this document came from no longer exists: ' . $path,
                ];
            }
            return $existingPage;
        }
        $expectedSha = (string)$existingPage['data']['sha'];
    } else {
        if ($existingPage['ok']) {
            return ['ok' => false, 'error' => 'already_exists', 'message' => 'A page already exists at that path.'];
        }
        if (($existingPage['error'] ?? '') !== 'not_found') {
            return $existingPage;
        }
    }

    $author = githubResolveCommitAuthor($db, $owner);
    $committedMedia = [];
    foreach ($mediaToUpload as $mediaFile) {
        $bytes = file_get_contents($mediaFile['source_path']);
        if ($bytes === false) {
            return [
                'ok' => false,
                'error' => 'media_read_failed',
                'message' => 'Could not read extracted media before upload.',
                'committed_media' => $committedMedia,
            ];
        }
        $message = composeDocumentationCommitMessage('upload', $mediaFile['repo_path'], $user);
        $written = githubWriteFile(
            DOC_WRITE_REPO_OWNER,
            $repo,
            $mediaFile['repo_path'],
            $bytes,
            $message,
            null,
            DOC_WRITE_BRANCH,
            $author
        );
        if (!$written['ok']) {
            return [
                'ok' => false,
                'error' => 'partial_import',
                'message' => 'A media upload failed after ' . count($committedMedia) . ' files were committed.',
                'cause' => $written,
                'committed_media' => $committedMedia,
            ];
        }
        $committedMedia[] = $mediaFile['repo_path'];
        incrementDocumentationRateLimit($db, $owner);
    }

    $markdown = applyDocumentationImportTitle((string)$rewritten['markdown'], $title);
    $message = composeDocumentationCommitMessage($isUpdate ? 'update' : 'create', $path, $user);
    $created = githubWriteFile(
        DOC_WRITE_REPO_OWNER,
        $repo,
        $path,
        $markdown,
        $message,
        $expectedSha,
        DOC_WRITE_BRANCH,
        $author
    );
    if (!$created['ok']) {
        return [
            'ok' => false,
            'error' => 'partial_import',
            'message' => $isUpdate
                ? 'Images were committed, but the page could not be updated.'
                : 'Images were committed, but the Markdown page could not be created.',
            'cause' => $created,
            'committed_media' => $committedMedia,
        ];
    }

    refreshDocumentationRow($db, $path, $markdown, (string)$created['data']['sha']);
    incrementDocumentationRateLimit($db, $owner);

    // An update is an edit of an owned page — notify the owner as the editor
    // save path does (no-op when unowned or self-edit).
    if ($isUpdate) {
        notifyDocumentationOwnerOfUpdate($db, $path, $owner);
    }

    documentationImportRemoveTree((string)$import['directory']);

    return [
        'ok' => true,
        'path' => $path,
        'mode' => $isUpdate ? 'update' : 'create',
        'sha' => (string)$created['data']['sha'],
        'commit_sha' => (string)$created['data']['commit_sha'],
        'media_paths' => $committedMedia,
    ];
}

function pruneDocumentationImports(?string $rootOverride = null): void
{
    $root = documentationImportRoot($rootOverride);
    if (!is_dir($root)) {
        return;
    }
    $cutoff = time() - DOCUMENTATION_IMPORT_MAX_AGE_SECONDS;
    foreach (scandir($root) ?: [] as $entry) {
        if (!preg_match('/^[a-f0-9]{32}$/', $entry)) {
            continue;
        }
        $directory = $root . DIRECTORY_SEPARATOR . $entry;
        $metadataPath = $directory . DIRECTORY_SEPARATOR . 'metadata.json';
        $createdAt = is_file($metadataPath) ? (int)filemtime($metadataPath) : (int)filemtime($directory);
        if ($createdAt < $cutoff) {
            documentationImportRemoveTree($directory);
        }
    }
}

function documentationImportRemoveTree(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($directory);
}
