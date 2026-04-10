<?php

/**
 * Saved Queries Controller
 *
 * Handles create, update, and delete actions for saved queries.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/includes/query_helpers.php';

requireAuth(true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . APP_BASE_PATH . '/queries/');
    exit;
}

requireCSRFToken();

$base = APP_BASE_PATH;
$action = $_POST['action'] ?? '';
$user = getAuthenticatedUser();

switch ($action) {
    case 'create':
        $name = sanitizeText(trim($_POST['name'] ?? ''));
        $description = sanitizeText(trim($_POST['description'] ?? ''));
        $sqlText = trim($_POST['sql_text'] ?? '');

        if ($name === '' || $sqlText === '') {
            setFlash('Name and SQL are required.', 'warning');
            header('Location: ' . $base . '/queries/create.php');
            exit;
        }

        $error = validateSelectOnly($sqlText);
        if ($error) {
            setFlash($error, 'danger');
            $_SESSION['sq_form'] = $_POST;
            header('Location: ' . $base . '/queries/create.php');
            exit;
        }

        // Build parameter definitions from form
        $paramNames = extractParameters($sqlText);
        $paramDefs = [];
        foreach ($paramNames as $pName) {
            $paramDefs[] = [
                'name' => $pName,
                'label' => sanitizeText(trim($_POST['param_label_' . $pName] ?? ucfirst(str_replace('_', ' ', $pName)))),
                'type' => in_array($_POST['param_type_' . $pName] ?? 'text', ['text', 'select', 'date'], true) ? $_POST['param_type_' . $pName] : 'text',
                'default' => trim($_POST['param_default_' . $pName] ?? ''),
                'options' => trim($_POST['param_options_' . $pName] ?? ''),
            ];
        }

        // Test-run the query to catch syntax errors
        try {
            $roDb = getReadOnlyDb();
            $testParams = [];
            foreach ($paramNames as $pName) {
                $testParams[$pName] = $_POST['param_default_' . $pName] ?? '';
            }
            executeQuery($roDb, $sqlText, $testParams, 1);
        } catch (PDOException $e) {
            setFlash('SQL error: ' . $e->getMessage(), 'danger');
            $_SESSION['sq_form'] = $_POST;
            header('Location: ' . $base . '/queries/create.php');
            exit;
        }

        $stmt = $db->prepare("INSERT INTO saved_queries (name, description, sql_text, parameters_json, created_by) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$name, $description, $sqlText, json_encode($paramDefs), $user]);
        $newId = $db->lastInsertId();

        redirectWithFlash($base . '/queries/run.php?id=' . $newId, "Query \"$name\" saved.", 'success');
        // no break — redirectWithFlash() never returns

    case 'update':
        $id = (int)($_POST['id'] ?? 0);
        $name = sanitizeText(trim($_POST['name'] ?? ''));
        $description = sanitizeText(trim($_POST['description'] ?? ''));
        $sqlText = trim($_POST['sql_text'] ?? '');

        if (!$id || $name === '' || $sqlText === '') {
            setFlash('Name and SQL are required.', 'warning');
            header('Location: ' . $base . '/queries/edit.php?id=' . $id);
            exit;
        }

        $error = validateSelectOnly($sqlText);
        if ($error) {
            setFlash($error, 'danger');
            $_SESSION['sq_form'] = $_POST;
            header('Location: ' . $base . '/queries/edit.php?id=' . $id);
            exit;
        }

        $paramNames = extractParameters($sqlText);
        $paramDefs = [];
        foreach ($paramNames as $pName) {
            $paramDefs[] = [
                'name' => $pName,
                'label' => sanitizeText(trim($_POST['param_label_' . $pName] ?? ucfirst(str_replace('_', ' ', $pName)))),
                'type' => in_array($_POST['param_type_' . $pName] ?? 'text', ['text', 'select', 'date'], true) ? $_POST['param_type_' . $pName] : 'text',
                'default' => trim($_POST['param_default_' . $pName] ?? ''),
                'options' => trim($_POST['param_options_' . $pName] ?? ''),
            ];
        }

        // Test-run
        try {
            $roDb = getReadOnlyDb();
            $testParams = [];
            foreach ($paramNames as $pName) {
                $testParams[$pName] = $_POST['param_default_' . $pName] ?? '';
            }
            executeQuery($roDb, $sqlText, $testParams, 1);
        } catch (PDOException $e) {
            setFlash('SQL error: ' . $e->getMessage(), 'danger');
            $_SESSION['sq_form'] = $_POST;
            header('Location: ' . $base . '/queries/edit.php?id=' . $id);
            exit;
        }

        $stmt = $db->prepare("UPDATE saved_queries SET name = ?, description = ?, sql_text = ?, parameters_json = ?, updated_by = ?, updated_at = datetime('now', 'localtime') WHERE id = ?");
        $stmt->execute([$name, $description, $sqlText, json_encode($paramDefs), $user, $id]);

        redirectWithFlash($base . '/queries/run.php?id=' . $id, 'Query updated.', 'success');
        // no break — redirectWithFlash() never returns

    case 'delete':
        $id = (int)($_POST['id'] ?? 0);
        if ($id) {
            $db->prepare("DELETE FROM saved_queries WHERE id = ?")->execute([$id]);
            setFlash('Query deleted.', 'info');
        }
        header('Location: ' . $base . '/queries/');
        exit;

    default:
        header('Location: ' . $base . '/queries/');
        exit;
}
