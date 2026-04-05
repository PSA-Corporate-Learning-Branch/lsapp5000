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
            $_SESSION['sq_flash'] = ['type' => 'warning', 'message' => 'Name and SQL are required.'];
            header('Location: ' . $base . '/queries/create.php');
            exit;
        }

        $error = validateSelectOnly($sqlText);
        if ($error) {
            $_SESSION['sq_flash'] = ['type' => 'danger', 'message' => $error];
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
            $_SESSION['sq_flash'] = ['type' => 'danger', 'message' => 'SQL error: ' . $e->getMessage()];
            $_SESSION['sq_form'] = $_POST;
            header('Location: ' . $base . '/queries/create.php');
            exit;
        }

        $stmt = $db->prepare("INSERT INTO saved_queries (name, description, sql_text, parameters_json, created_by) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$name, $description, $sqlText, json_encode($paramDefs), $user]);
        $newId = $db->lastInsertId();

        $_SESSION['sq_flash'] = ['type' => 'success', 'message' => "Query \"$name\" saved."];
        header('Location: ' . $base . '/queries/run.php?id=' . $newId);
        exit;

    case 'update':
        $id = (int)($_POST['id'] ?? 0);
        $name = sanitizeText(trim($_POST['name'] ?? ''));
        $description = sanitizeText(trim($_POST['description'] ?? ''));
        $sqlText = trim($_POST['sql_text'] ?? '');

        if (!$id || $name === '' || $sqlText === '') {
            $_SESSION['sq_flash'] = ['type' => 'warning', 'message' => 'Name and SQL are required.'];
            header('Location: ' . $base . '/queries/edit.php?id=' . $id);
            exit;
        }

        $error = validateSelectOnly($sqlText);
        if ($error) {
            $_SESSION['sq_flash'] = ['type' => 'danger', 'message' => $error];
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
            $_SESSION['sq_flash'] = ['type' => 'danger', 'message' => 'SQL error: ' . $e->getMessage()];
            $_SESSION['sq_form'] = $_POST;
            header('Location: ' . $base . '/queries/edit.php?id=' . $id);
            exit;
        }

        $stmt = $db->prepare("UPDATE saved_queries SET name = ?, description = ?, sql_text = ?, parameters_json = ?, updated_by = ?, updated_at = datetime('now', 'localtime') WHERE id = ?");
        $stmt->execute([$name, $description, $sqlText, json_encode($paramDefs), $user, $id]);

        $_SESSION['sq_flash'] = ['type' => 'success', 'message' => "Query updated."];
        header('Location: ' . $base . '/queries/run.php?id=' . $id);
        exit;

    case 'delete':
        $id = (int)($_POST['id'] ?? 0);
        if ($id) {
            $db->prepare("DELETE FROM saved_queries WHERE id = ?")->execute([$id]);
            $_SESSION['sq_flash'] = ['type' => 'info', 'message' => 'Query deleted.'];
        }
        header('Location: ' . $base . '/queries/');
        exit;

    default:
        header('Location: ' . $base . '/queries/');
        exit;
}
