<?php

/**
 * Content Inventory — CSV Export
 *
 * Exports filtered file data as CSV. Accepts the same filter parameters as files.php.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/audit_service.php';

requireAuth(false);

$liDb = getContentInventoryDb();

// ----- Filter parameters (same as files.php) -----
$minSize = isset($_GET['min_size']) ? max(0, (int)$_GET['min_size']) : 0;
$extension = trim($_GET['extension'] ?? '');
$folder = trim($_GET['folder'] ?? '');
$filter = trim($_GET['filter'] ?? '');
$search = trim($_GET['search'] ?? '');
$source = trim($_GET['source'] ?? '');
$dir = trim($_GET['dir'] ?? '');
$duplicatesOnly = ($_GET['duplicates'] ?? '') === '1';

$conditions = [];
$params = [];

if ($minSize > 0) {
    $conditions[] = 'size_bytes >= :min_size';
    $params[':min_size'] = $minSize;
}
if ($extension !== '') {
    $conditions[] = 'extension = :extension';
    $params[':extension'] = $extension;
}
if ($folder !== '') {
    $conditions[] = 'root_folder = :folder';
    $params[':folder'] = $folder;
}
if ($filter === 'junk') {
    $conditions[] = 'is_junk = 1';
} elseif ($filter === 'dead_tech') {
    $conditions[] = 'is_dead_tech = 1';
}
if ($search !== '') {
    $conditions[] = 'name LIKE :search';
    $params[':search'] = '%' . $search . '%';
}
if ($source !== '') {
    $conditions[] = 'source = :source';
    $params[':source'] = $source;
}
if ($dir !== '') {
    $conditions[] = 'directory LIKE :dir';
    $params[':dir'] = $dir . '%';
}
if ($duplicatesOnly) {
    // Mirror files.php — only files with at least one other live (non-trashed) copy.
    $conditions[] = "EXISTS (SELECT 1 FROM files d WHERE d.name = files.name AND d.size_bytes = files.size_bytes AND d.source = files.source AND d.id <> files.id AND (d.queue_status IS NULL OR d.queue_status != 'completed'))";
}

$whereClause = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

$stmt = $liDb->prepare("SELECT full_path, directory, name, extension, size_bytes, created_at, modified_at, accessed_at, root_folder, is_junk, is_dead_tech, source FROM files $whereClause ORDER BY size_bytes DESC");
$stmt->execute($params);

// Build filename
$parts = ['content-inventory'];
if ($source) {
    $parts[] = $source;
}
if ($folder) {
    $parts[] = $folder;
}
if ($filter) {
    $parts[] = $filter;
}
$filename = implode('-', $parts) . '-' . date('Y-m-d') . '.csv';

appAuditEvent('content_inventory', null, 'export_csv', [
    'filename' => $filename,
    'filters' => [
        'min_size' => $minSize,
        'extension' => $extension,
        'folder' => $folder,
        'filter' => $filter,
        'search' => $search,
        'source' => $source,
        'dir' => $dir,
        'duplicates' => $duplicatesOnly ? '1' : '',
    ],
]);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');

$out = fopen('php://output', 'w');
// UTF-8 BOM for Excel
fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

fputcsv($out, ['Full Path', 'Directory', 'Name', 'Extension', 'Size (bytes)', 'Created', 'Modified', 'Accessed', 'Root Folder', 'Junk', 'Dead Tech', 'Source'], ',', '"', '');

while ($row = $stmt->fetch()) {
    fputcsv($out, csvSafeRow([
        $row['full_path'],
        $row['directory'],
        $row['name'],
        $row['extension'],
        $row['size_bytes'],
        $row['created_at'],
        $row['modified_at'],
        $row['accessed_at'],
        $row['root_folder'],
        $row['is_junk'] ? 'Yes' : '',
        $row['is_dead_tech'] ? 'Yes' : '',
        $row['source'] ?? 'learning',
    ]), ',', '"', '');
}

fclose($out);
