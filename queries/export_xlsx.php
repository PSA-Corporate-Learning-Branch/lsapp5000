<?php

/**
 * Export Saved Query Results as XLSX
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/audit_service.php';
require_once __DIR__ . '/../includes/XlsxWriter.php';
require_once __DIR__ . '/includes/query_helpers.php';

requireAuth(true);

$id = (int)($_GET['id'] ?? 0);
if (!$id) {
    http_response_code(404);
    exit;
}

$query = $db->prepare("SELECT * FROM saved_queries WHERE id = ?");
$query->execute([$id]);
$query = $query->fetch();

if (!$query) {
    http_response_code(404);
    exit;
}

// Collect parameter values
$paramDefs = json_decode($query['parameters_json'] ?? '[]', true) ?: [];
$paramValues = [];
foreach ($paramDefs as $def) {
    $paramValues[$def['name']] = $_GET['p_' . $def['name']] ?? $def['default'] ?? '';
}

$roDb = getReadOnlyDb();
$stmt = executeQuery($roDb, $query['sql_text'], $paramValues);

$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$filename = preg_replace('/[^a-zA-Z0-9_-]/', '_', $query['name']) . '_' . date('Y-m-d');

appAuditEvent('saved_queries', (string)$query['id'], 'export_xlsx', [
    'query_name' => $query['name'],
    'parameters' => array_keys($paramValues),
    'filename' => $filename . '.xlsx',
]);

$xlsx = new XlsxWriter();
$sheet = $xlsx->addSheet('Results');
$sheet->enableAutoFilter();

if (!empty($rows)) {
    $headers = array_keys($rows[0]);
    $sheet->forceIdentifierColumns($headers);
    $sheet->setHeaders($headers);
    foreach ($rows as $row) {
        $sheet->addRow(array_values($row));
    }
}

$xlsx->downloadAs($filename . '.xlsx');
