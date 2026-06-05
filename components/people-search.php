<?php

/**
 * People picker search endpoint (issue #108).
 *
 * Backs the htmx typeahead rendered by peoplePickerField() (includes/helpers.php).
 * Three actions, all htmx fragments:
 *   (default)  search  — return a list of matching people as choose buttons
 *   choose             — OOB-swap the picked people.id into the hidden field + chip,
 *                        clear the results, and clear the search box
 *   clear              — OOB-swap the selection back to empty
 *
 * GET params: field (the picker's POST field name), scope, allow_external,
 *   placeholder (so the search box can be faithfully re-emitted), <field>_q (the
 *   typed query, sent automatically by the search input), id (for choose).
 *
 * No-JS users never reach this endpoint — they pick from the <noscript> <select>
 * rendered by peoplePickerField() and submit the outer form, which the consuming
 * handler resolves via resolvePersonId(). So this endpoint only responds to htmx.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

requireAuth(0);

$isHtmx = !empty($_SERVER['HTTP_HX_REQUEST']);

$field = (string)($_GET['field'] ?? '');
$action = (string)($_GET['action'] ?? 'search');
$scope = (string)($_GET['scope'] ?? 'active');
$allowExternal = ($_GET['allow_external'] ?? '0') === '1';
$placeholder = (string)($_GET['placeholder'] ?? '');

if ($field === '') {
    http_response_code(400);
    exit;
}

$slug = preg_replace('/[^A-Za-z0-9_-]/', '-', $field);
$valueId = "pp-{$slug}-value";
$chipId = "pp-{$slug}-chip";
$resultsId = "pp-{$slug}-results";
$searchUrl = APP_BASE_PATH . '/components/people-search.php';
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);

// Non-htmx callers get nothing useful (the no-JS path uses the <select> instead).
if (!$isHtmx) {
    header('Location: ' . APP_BASE_PATH . '/');
    exit;
}

// ── clear: reset the selection ─────────────────────────────────────────────
if ($action === 'clear') {
    ob_start();
    echo '<input type="hidden" name="' . $e($field) . '" id="' . $valueId . '" value="" hx-swap-oob="true">';
    echo '<div id="' . $chipId . '" hx-swap-oob="innerHTML"></div>';
    htmxAnnounce('Selection cleared.');
    echo ob_get_clean();
    exit;
}

// ── choose: set the hidden people.id + render the chip ──────────────────────
if ($action === 'choose') {
    $personId = resolvePersonId($db, (string)($_GET['id'] ?? ''));
    if ($personId === null) {
        ob_start();
        echo '<div id="' . $resultsId . '" hx-swap-oob="innerHTML">'
            . '<div class="list-group-item text-danger small">That person could not be selected.</div></div>';
        htmxAnnounce('That person could not be selected.');
        echo ob_get_clean();
        exit;
    }
    $row = $db->prepare("SELECT id, idir, name, preferred_name, last_name FROM people WHERE id = ?");
    $row->execute([$personId]);
    $person = $row->fetch(PDO::FETCH_ASSOC) ?: [];
    $personName = displayName($person);

    ob_start();
    echo '<input type="hidden" name="' . $e($field) . '" id="' . $valueId . '" value="' . $e($personId) . '" hx-swap-oob="true">';
    echo '<div id="' . $chipId . '" hx-swap-oob="innerHTML">'
        . peoplePickerChip($field, $personId, $personName, $searchUrl, true) . '</div>';
    echo '<div id="' . $resultsId . '" hx-swap-oob="innerHTML"></div>';
    // Clear the stale query text so the search box no longer competes with the chip.
    echo peoplePickerSearchInput($field, $slug, $scope, $allowExternal, $searchUrl, $placeholder, true);
    htmxAnnounce($personName . ' selected.');
    echo ob_get_clean();
    exit;
}

// ── search (default): list matching people ─────────────────────────────────
$q = trim((string)($_GET[$field . '_q'] ?? $_GET['q'] ?? ''));
$results = $q === '' ? [] : searchAssignablePeople($db, $q, $scope, $allowExternal, 10);

ob_start();
if ($q === '') {
    // empty query → render nothing (clears the results container), no announce
} elseif (empty($results)) {
    echo '<div class="list-group-item small text-body-secondary">No matching people.</div>';
    htmxAnnounce('No matching people.');
} else {
    $chooseBase = $e($searchUrl) . '?action=choose&field=' . urlencode($field)
        . '&scope=' . urlencode($scope)
        . '&allow_external=' . ($allowExternal ? '1' : '0')
        . '&placeholder=' . urlencode($placeholder);
    foreach ($results as $p) {
        $meta = $p['title'] ? ' <span class="text-body-secondary small">— ' . $e($p['title']) . '</span>' : '';
        if ((int)$p['is_external'] === 1) {
            $meta .= ' <span class="badge text-bg-secondary-subtle">external</span>';
        }
        echo '<button type="button" class="list-group-item list-group-item-action py-1" role="option"'
            . ' hx-get="' . $chooseBase . '&id=' . (int)$p['id'] . '"'
            . ' hx-target="#pp-' . $e($slug) . '-wrap" hx-swap="none">'
            . $e($p['name']) . $meta . '</button>';
    }
    htmxAnnounce(count($results) . ' people found.');
}
echo ob_get_clean();
