<?php

/**
 * Async contact lookup for the partner access request flow.
 *
 * Queries the demographic API by IDIR, then:
 *  - htmx request  → returns a fragment (person info card + Request Access button)
 *  - plain request → stores result in session, redirects back to the dashboard
 */

require_once __DIR__ . '/../includes/auth.php';
require_once hubIncludesDir() . '/demographic_client.php';

$hubBase = LEARNINGHUB_BASE_PATH;
$currentUser = hubGetAuthenticatedIdir();
$partnerId = (int)($_GET['partnerid'] ?? 0);

if (!$partnerId || !$currentUser) {
    header('Location: ' . $hubBase . '/');
    exit;
}

// Load the partner for display/hidden fields
$partner = hubGetPartner($partnerId);
if (!$partner) {
    header('Location: ' . $hubBase . '/');
    exit;
}

// Query the demographic API
$prefill = ['name' => '', 'email' => '', 'idir' => $currentUser, 'title' => ''];
$apiRecord = queryDemographicAPI($currentUser);
if ($apiRecord) {
    $prefill['name'] = extractDisplayName($apiRecord);
    $prefill['email'] = extractEmail($apiRecord);
    $prefill['title'] = $apiRecord['position_title'] ?? '';
}

// Store in session for the no-JS redirect path
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$_SESSION['hub_contact_prefill'] = $prefill;

$isHtmx = !empty($_SERVER['HTTP_HX_REQUEST']);

if (!$isHtmx) {
    // No-JS path: redirect back to dashboard (which will read from session)
    header('Location: ' . $hubBase . '/partners/dashboard.php?partnerid=' . $partnerId);
    exit;
}

// htmx path: return just the fragment
ob_start();
?>
<?php if ($prefill['name']) : ?>
<div class="card bg-body-tertiary-subtle mb-3">
    <div class="card-body">
        <dl class="row mb-0">
            <dt class="col-sm-3">Name</dt>
            <dd class="col-sm-9"><?= htmlspecialchars($prefill['name']) ?></dd>
            <dt class="col-sm-3">IDIR</dt>
            <dd class="col-sm-9"><code><?= htmlspecialchars($prefill['idir']) ?></code></dd>
            <?php if ($prefill['email']) : ?>
            <dt class="col-sm-3">Email</dt>
            <dd class="col-sm-9"><?= htmlspecialchars($prefill['email']) ?></dd>
            <?php endif; ?>
            <?php if ($prefill['title']) : ?>
            <dt class="col-sm-3">Position</dt>
            <dd class="col-sm-9"><?= htmlspecialchars($prefill['title']) ?></dd>
            <?php endif; ?>
        </dl>
    </div>
</div>
<p class="text-body-secondary small">Not you? Contact <a href="mailto:clip@gov.bc.ca">clip@gov.bc.ca</a></p>
<form action="<?= $hubBase ?>/partners/contact-request.php" method="POST">
    <?= hubCSRFField() ?>
    <input type="hidden" name="partner_id" value="<?= htmlspecialchars((string)(int)$partnerId) ?>">
    <input type="hidden" name="partner_slug" value="<?= htmlspecialchars($partner['slug'] ?? '') ?>">
    <input type="hidden" name="partner_name" value="<?= htmlspecialchars($partner['name']) ?>">
    <input type="hidden" name="name" value="<?= htmlspecialchars($prefill['name']) ?>">
    <input type="hidden" name="email" value="<?= htmlspecialchars($prefill['email']) ?>">
    <input type="hidden" name="idir" value="<?= htmlspecialchars($prefill['idir']) ?>">
    <input type="hidden" name="title" value="<?= htmlspecialchars($prefill['title']) ?>">
    <button type="submit" class="btn btn-primary"><i class="bi bi-send me-1"></i> Request Access</button>
</form>
<?php else : ?>
<div class="alert alert-warning">
    <p class="mb-0">We couldn't find your profile in the employee directory. Please contact <a href="mailto:clip@gov.bc.ca">clip@gov.bc.ca</a> to request access.</p>
</div>
<?php endif; ?>
<?php
echo ob_get_clean();
