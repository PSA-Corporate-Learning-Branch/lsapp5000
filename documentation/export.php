<?php

/**
 * Stream a documentation page as a Word (.docx) download.
 *
 * Read-only: any authenticated user who can view the page can export it. The
 * heavy lifting (Pandoc conversion, image staging, round-trip marker) lives in
 * the export service; this endpoint validates, streams, and cleans up.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/documentation_export_service.php';

requireAuth();

$base = APP_BASE_PATH;
$path = trim($_GET['path'] ?? '');

if ($path === '') {
    redirectWithFlash($base . '/documentation/', 'No documentation page was specified.', 'warning');
}

$result = exportDocumentationDocx($db, $path);

if (!$result['ok']) {
    $viewer = $base . '/documentation/github-doc.php?path=' . urlencode($path);
    $message = match ($result['error'] ?? '') {
        'not_found' => 'That documentation page does not exist.',
        'pandoc_unavailable' => (string)($result['message'] ?? 'Word export is unavailable.'),
        'conversion_timeout' => 'The Word export timed out. Try again, or simplify the page first.',
        'conversion_failed' => 'Could not convert this page to Word.',
        default => 'Word export failed: ' . (string)($result['message'] ?? 'unknown error'),
    };
    $target = ($result['error'] ?? '') === 'not_found' ? ($base . '/documentation/') : $viewer;
    redirectWithFlash($target, $message, 'danger');
}

if (!empty($result['warnings'])) {
    app_log('warning', 'Documentation Word export completed with warnings', [
        'path' => $path,
        'warnings' => $result['warnings'],
    ]);
}

$docxPath = (string)$result['docx_path'];
$filename = (string)$result['filename'];
$bytes = (int)filesize($docxPath);

// Discard any buffered stray output (a BOM, a notice) so it can't corrupt the
// binary body, mirroring the image proxy's emit pattern.
while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . $bytes);
header('Cache-Control: private, no-store');
readfile($docxPath);

documentationImportRemoveTree((string)$result['directory']);
exit;
