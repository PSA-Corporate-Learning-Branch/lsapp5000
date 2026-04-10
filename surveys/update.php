<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/surveys_db.php';
require_once __DIR__ . '/../includes/app_settings.php';

requireAuth(1);
requireCSRFToken();

$base = APP_BASE_PATH;
$sDb = getSurveysDb();

$id = (int)($_POST['id'] ?? 0);
$status = $_POST['status'] ?? '';
$formSecret = $_POST['form_secret'] ?? '';

if (!$id || !in_array($status, ['pending', 'active', 'inactive'])) {
    header("Location: $base/surveys/");
    exit;
}

// Verify survey exists
$survey = $sDb->prepare("SELECT * FROM surveys WHERE id = ?");
$survey->execute([$id]);
$survey = $survey->fetch();

if (!$survey) {
    header("Location: $base/surveys/");
    exit;
}

// Can't activate without a secret
if ($status === 'active' && !$survey['form_secret_encrypted'] && !$formSecret) {
    redirectWithFlash("$base/surveys/edit.php?id=$id", 'Cannot activate without a form secret.', 'danger');
}

// Update secret if provided
if ($formSecret) {
    if (strlen($formSecret) < 30) {
        redirectWithFlash("$base/surveys/edit.php?id=$id", 'Form secret must be at least 30 characters.', 'danger');
    }

    $encrypted = encryptValue($formSecret);
    $stmt = $sDb->prepare("UPDATE surveys SET form_secret_encrypted = ?, updated_at = datetime('now', 'localtime') WHERE id = ?");
    $stmt->execute([$encrypted, $id]);
}

// Update status
$stmt = $sDb->prepare("UPDATE surveys SET status = ?, updated_at = datetime('now', 'localtime') WHERE id = ?");
$stmt->execute([$status, $id]);

redirectWithFlash("$base/surveys/edit.php?id=$id", 'Survey updated.', 'success');
