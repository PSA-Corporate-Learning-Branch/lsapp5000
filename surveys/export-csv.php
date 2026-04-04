<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/surveys_db.php';

requireAuth(1);
requireCSRFToken();

$base = APP_BASE_PATH;
$sDb = getSurveysDb();

$id = (int)($_POST['id'] ?? 0);
$classCode = trim($_POST['class'] ?? '');
$startDate = trim($_POST['start'] ?? '');
$endDate = trim($_POST['end'] ?? '');

if (!$id) {
    header("Location: $base/surveys/");
    exit;
}

$survey = $sDb->prepare("SELECT * FROM surveys WHERE id = ?");
$survey->execute([$id]);
$survey = $survey->fetch();

if (!$survey) {
    header("Location: $base/surveys/");
    exit;
}

$questions = json_decode($survey['questions_json'] ?? '[]', true) ?: [];

// Build query with filters
$where = ['r.survey_id = ?'];
$params = [$id];

if ($classCode) {
    $where[] = 'r.class_code = ?';
    $params[] = $classCode;
}
if ($startDate) {
    $where[] = 'r.submitted_at >= ?';
    $params[] = $startDate;
}
if ($endDate) {
    $where[] = 'r.submitted_at <= ?';
    $params[] = $endDate . ' 23:59:59';
}

$stmt = $sDb->prepare("SELECT r.* FROM responses r WHERE " . implode(' AND ', $where) . " ORDER BY r.submitted_at");
$stmt->execute($params);
$responses = $stmt->fetchAll();

// CSV-safe: prevent formula injection
function csvSafe(string $value): string
{
    if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value)) {
        return "\t" . $value;
    }
    return $value;
}

$filename = preg_replace('/[^a-zA-Z0-9_-]/', '_', $survey['name'] ?: 'survey') . '_' . date('Y-m-d') . '.csv';

header('Content-Type: text/csv');
header('Content-Disposition: attachment; filename="' . $filename . '"');

$out = fopen('php://output', 'w');

// Skip metadata keys already represented as explicit columns
$skipKeys = ['courseCode', 'classCode'];

// Header row
$headers = ['Submitted', 'Class Code', 'Course Code'];
foreach ($questions as $key => $q) {
    if (in_array($key, $skipKeys)) {
        continue;
    }
    $headers[] = $q['label'] ?? $key;
}
fputcsv($out, $headers, ',', '"', '');

// Data rows
foreach ($responses as $row) {
    $data = json_decode($row['response_json'], true) ?: [];
    $line = [
        $row['submitted_at'],
        csvSafe($row['class_code'] ?? ''),
        csvSafe($row['course_code'] ?? ''),
    ];
    foreach ($questions as $key => $q) {
        if (in_array($key, $skipKeys)) {
            continue;
        }
        $val = $data[$key] ?? '';
        if (is_array($val)) {
            $val = implode(', ', $val);
        }
        $line[] = csvSafe((string)$val);
    }
    fputcsv($out, $line, ',', '"', '');
}

fclose($out);
exit;
