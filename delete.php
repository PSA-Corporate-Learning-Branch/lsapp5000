<?php

/**
 * Super-only hard-delete endpoint. Registry-driven and entity-agnostic: the
 * `type` param selects a delete_registry.php entry (or is rejected), and every
 * table/path/token comes from that trusted entry — never from the request.
 *
 *   GET  /delete.php?type=<entity>&id=<id>   → read-only plan + confirm page
 *   POST /delete.php  (type,id,confirm)      → validate typed token + execute
 *
 * The confirmation is server-validated: the super must type the record's token
 * (its id) into a form that posts back here. No JavaScript is involved, so it
 * works with JS disabled and the client is never trusted to enforce the check.
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/delete_service.php';

requireAuth(2); // whole endpoint is super-only

$type = (string)($_GET['type'] ?? $_POST['type'] ?? '');
// Trim at ingestion so the id is identical everywhere — the rendered token, the
// server-side compare, and the DELETE. Otherwise a whitespace-bearing id (e.g.
// ?id=%205) matches an integer-PK row via SQLite numeric affinity but its token
// could never be typed to match. PKs never carry meaningful surrounding space.
$id   = trim((string)($_GET['id'] ?? $_POST['id'] ?? ''));

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    requireCSRFToken();
    if (!isSuperUser()) {          // independent re-check alongside the page gate
        showAccessDenied();
        exit;
    }

    $result = executeDelete($db, $type, $id, (string)($_POST['confirm'] ?? ''));
    $entry  = deleteRegistryEntry($type);

    if ($result['type'] === 'success' && $entry !== null) {
        // Record is gone — return to its list.
        $target = APP_BASE_PATH . $entry['list_url'];
    } elseif ($entry !== null) {
        // Refused or failed — return to the record so they can try again.
        $target = APP_BASE_PATH . $entry['record_url'] . urlencode($id);
    } else {
        $target = APP_BASE_PATH . '/';
    }
    redirectWithFlash($target, $result['message'], $result['type']);
}

// GET: build the plan (read-only) and render the confirm page.
$plan = deletePlan($db, $type, $id);
if (empty($plan['ok'])) {
    redirectWithFlash(APP_BASE_PATH . '/', $plan['message'], $plan['type']);
}

$entry     = deleteRegistryEntry($type);
$recordUrl = APP_BASE_PATH . $entry['record_url'] . urlencode($id);

$page_title = 'Delete ' . $plan['label'];
include 'includes/header.php';
?>
<div class="container my-4" style="max-width: 640px;">
    <div class="card border-danger">
        <div class="card-header bg-danger-subtle text-danger-emphasis fw-semibold">
            Permanently delete <?= htmlspecialchars($plan['label']) ?>
        </div>
        <div class="card-body">
            <p class="mb-1"><strong><?= htmlspecialchars($plan['title']) ?></strong></p>
            <?php if (!empty($plan['subtitle'])) : ?>
                <p class="text-body-secondary small mb-3"><?= htmlspecialchars($plan['subtitle']) ?></p>
            <?php endif; ?>

            <?php
            $hasDependents = array_sum(array_map('intval', $plan['counts'])) > 0;
            if ($hasDependents) : ?>
                <p class="small mb-1">This will also permanently delete:</p>
                <ul class="small">
                    <?php foreach ($plan['counts'] as $label => $n) : ?>
                        <li><?= (int)$n ?> <?= htmlspecialchars($label) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php foreach ($plan['warnings'] as $w) : ?>
                <div class="alert alert-warning-subtle border border-warning-subtle py-2 small mb-2">
                    <?= htmlspecialchars($w) ?>
                </div>
            <?php endforeach; ?>

            <form method="post" action="<?= APP_BASE_PATH ?>/delete.php" class="mt-3">
                <?= csrfField() ?>
                <input type="hidden" name="type" value="<?= htmlspecialchars($type) ?>">
                <input type="hidden" name="id" value="<?= htmlspecialchars($id) ?>">
                <label for="confirm-token" class="form-label small mb-1">
                    Type <code><?= htmlspecialchars($plan['confirm_token']) ?></code> to confirm.
                </label>
                <input type="text" id="confirm-token" name="confirm" required autocomplete="off"
                       class="form-control form-control-sm mb-3"
                       aria-label="Type the record identifier to confirm deletion">
                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-sm btn-danger">Permanently delete</button>
                    <a class="btn btn-sm btn-outline-secondary" href="<?= htmlspecialchars($recordUrl) ?>">Cancel</a>
                </div>
            </form>
        </div>
    </div>
</div>
<?php include 'includes/footer.php'; ?>
