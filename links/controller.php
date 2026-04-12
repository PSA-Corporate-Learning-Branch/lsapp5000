<?php

/**
 * Link Manager POST handler.
 *
 * Handles all CRUD actions for link categories and links,
 * used by both the admin page and inline footer forms.
 * Redirects back to the referring page after processing.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth(1);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . APP_BASE_PATH . '/links/');
    exit;
}

requireCSRFToken();

$action = $_POST['action'] ?? '';
$returnUrl = $_POST['return_url'] ?? '';

// Validate return URL starts with our base path
if (!$returnUrl || !str_starts_with($returnUrl, APP_BASE_PATH)) {
    $returnUrl = APP_BASE_PATH . '/links/';
}

$message = '';
$messageType = '';

switch ($action) {
    case 'create_category':
        $name = sanitizeText($_POST['name'] ?? '');
        $parentId = (int)($_POST['parent_id'] ?? 0) ?: null;
        $sortOrder = (int)($_POST['sort_order'] ?? 0);

        if ($name) {
            $stmt = $db->prepare("INSERT INTO link_categories (name, parent_id, sort_order) VALUES (?, ?, ?)");
            $stmt->execute([$name, $parentId, $sortOrder]);
            $message = 'Category created.';
            $messageType = 'success';
        }
        break;

    case 'update_category':
        $id = (int)($_POST['id'] ?? 0);
        $name = sanitizeText($_POST['name'] ?? '');
        $parentId = (int)($_POST['parent_id'] ?? 0) ?: null;
        $sortOrder = (int)($_POST['sort_order'] ?? 0);

        // Prevent setting parent to self
        if ($id && $name && $parentId !== $id) {
            $stmt = $db->prepare("UPDATE link_categories SET name = ?, parent_id = ?, sort_order = ? WHERE id = ?");
            $stmt->execute([$name, $parentId, $sortOrder, $id]);
            $message = 'Category updated.';
            $messageType = 'success';
        }
        break;

    case 'delete_category':
        $id = (int)($_POST['id'] ?? 0);
        if ($id) {
            $db->prepare("DELETE FROM link_categories WHERE id = ?")->execute([$id]);
            $message = 'Category deleted.';
            $messageType = 'success';
        }
        break;

    case 'create_link':
        $categoryId = (int)($_POST['category_id'] ?? 0);
        $title = sanitizeText($_POST['title'] ?? '');
        $url = validateUrl($_POST['url'] ?? '');
        $description = sanitizeText($_POST['description'] ?? '') ?: null;
        $sortOrder = (int)($_POST['sort_order'] ?? 0);

        if ($categoryId && $title && $url) {
            $stmt = $db->prepare("INSERT INTO links (category_id, title, url, description, sort_order) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$categoryId, $title, $url, $description, $sortOrder]);
            $message = 'Link created.';
            $messageType = 'success';
        }
        break;

    case 'update_link':
        $id = (int)($_POST['id'] ?? 0);
        $categoryId = (int)($_POST['category_id'] ?? 0);
        $title = sanitizeText($_POST['title'] ?? '');
        $url = validateUrl($_POST['url'] ?? '');
        $description = sanitizeText($_POST['description'] ?? '') ?: null;
        $sortOrder = (int)($_POST['sort_order'] ?? 0);

        if ($id && $categoryId && $title && $url) {
            $stmt = $db->prepare("UPDATE links SET category_id = ?, title = ?, url = ?, description = ?, sort_order = ? WHERE id = ?");
            $stmt->execute([$categoryId, $title, $url, $description, $sortOrder, $id]);
            $message = 'Link updated.';
            $messageType = 'success';
        }
        break;

    case 'delete_link':
        $id = (int)($_POST['id'] ?? 0);
        if ($id) {
            $db->prepare("DELETE FROM links WHERE id = ?")->execute([$id]);
            $message = 'Link deleted.';
            $messageType = 'success';
        }
        break;

    case 'move_link_up':
    case 'move_link_down':
        $id = (int)($_POST['id'] ?? 0);
        if ($id) {
            $current = $db->prepare("SELECT id, category_id FROM links WHERE id = ?");
            $current->execute([$id]);
            $link = $current->fetch(PDO::FETCH_ASSOC);
            if ($link) {
                // Get all siblings in order, find position, swap with neighbor
                $siblings = $db->prepare("SELECT id FROM links WHERE category_id = ? ORDER BY sort_order, id");
                $siblings->execute([$link['category_id']]);
                $ids = $siblings->fetchAll(PDO::FETCH_COLUMN);
                $pos = array_search($link['id'], $ids);
                $swapPos = $action === 'move_link_up' ? $pos - 1 : $pos + 1;
                if ($pos !== false && isset($ids[$swapPos])) {
                    // Re-number all siblings sequentially, with the two swapped
                    $ids[$pos] = $ids[$swapPos];
                    $ids[$swapPos] = $link['id'];
                    $upd = $db->prepare("UPDATE links SET sort_order = ? WHERE id = ?");
                    foreach ($ids as $i => $sibId) {
                        $upd->execute([$i, $sibId]);
                    }
                }
            }
        }
        break;

    case 'move_category_up':
    case 'move_category_down':
        $id = (int)($_POST['id'] ?? 0);
        if ($id) {
            $current = $db->prepare("SELECT id, parent_id FROM link_categories WHERE id = ?");
            $current->execute([$id]);
            $cat = $current->fetch(PDO::FETCH_ASSOC);
            if ($cat) {
                // Get all siblings in order, find position, swap with neighbor
                $parentCond = $cat['parent_id'] ? "parent_id = ?" : "parent_id IS NULL";
                $parentParams = $cat['parent_id'] ? [$cat['parent_id']] : [];
                $siblings = $db->prepare("SELECT id FROM link_categories WHERE $parentCond ORDER BY sort_order, id");
                $siblings->execute($parentParams);
                $ids = $siblings->fetchAll(PDO::FETCH_COLUMN);
                $pos = array_search($cat['id'], $ids);
                $swapPos = $action === 'move_category_up' ? $pos - 1 : $pos + 1;
                if ($pos !== false && isset($ids[$swapPos])) {
                    $ids[$pos] = $ids[$swapPos];
                    $ids[$swapPos] = $cat['id'];
                    $upd = $db->prepare("UPDATE link_categories SET sort_order = ? WHERE id = ?");
                    foreach ($ids as $i => $sibId) {
                        $upd->execute([$i, $sibId]);
                    }
                }
            }
        }
        break;
}

// Append flash message to return URL
if ($message) {
    $sep = str_contains($returnUrl, '?') ? '&' : '?';
    $returnUrl .= $sep . 'msg=' . urlencode($message) . '&mt=' . $messageType;
}

header('Location: ' . $returnUrl);
exit;
