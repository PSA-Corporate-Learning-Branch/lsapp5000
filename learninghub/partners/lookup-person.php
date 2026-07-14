<?php

/**
 * Async person lookup for partner forms.
 *
 * Looks up an IDIR from partner_contacts (fast) or the demographic API,
 * then returns pre-filled contact form fields as an htmx fragment,
 * or stores in session and redirects for no-JS.
 *
 * Parameters:
 *   idir      — the IDIR to look up
 *   redirect  — URL to redirect back to (no-JS path)
 */

require_once __DIR__ . '/../includes/auth.php';
require_once hubIncludesDir() . '/db_connection.php';

$currentUser = hubGetAuthenticatedIdir();
if (!$currentUser) {
    http_response_code(403);
    echo 'Authentication required';
    exit;
}

$hubBase = LEARNINGHUB_BASE_PATH;
$idir = trim($_GET['idir'] ?? $_GET['contact_idir'] ?? '');
$redirect = $_GET['redirect'] ?? ($hubBase . '/partners/new-partner-form.php');

if (!$idir) {
    if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
        echo '';
    } else {
        header('Location: ' . $redirect);
    }
    exit;
}

$prefill = ['name' => '', 'email' => '', 'idir' => $idir, 'title' => ''];

// Try partner_contacts first (fast, no API call)
$stmt = $db->prepare("SELECT name, email, title FROM partner_contacts WHERE LOWER(idir) = LOWER(?) AND retired_at IS NULL LIMIT 1");
$stmt->execute([$idir]);
$existing = $stmt->fetch(PDO::FETCH_ASSOC);

if ($existing) {
    $prefill['name'] = $existing['name'] ?? '';
    $prefill['email'] = $existing['email'] ?? '';
    $prefill['title'] = $existing['title'] ?? '';
} else {
    // Try the people table
    $pStmt = $db->prepare("SELECT name, preferred_name, last_name, email, title FROM people WHERE LOWER(idir) = LOWER(?) LIMIT 1");
    $pStmt->execute([$idir]);
    $person = $pStmt->fetch(PDO::FETCH_ASSOC);

    if ($person) {
        $prefill['name'] = displayName($person);
        $prefill['email'] = $person['email'] ?? '';
        $prefill['title'] = $person['title'] ?? '';
    } else {
        // Fall back to demographic API for authenticated users
        require_once hubIncludesDir() . '/demographic_client.php';
        $apiRecord = queryDemographicAPI($idir);
        if ($apiRecord) {
            $prefill['name'] = extractDisplayName($apiRecord);
            $prefill['email'] = extractEmail($apiRecord);
            $prefill['title'] = $apiRecord['position_title'] ?? '';
        }
    }
}

// Store in session for the no-JS path
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$_SESSION['hub_person_prefill'] = $prefill;

$isHtmx = !empty($_SERVER['HTTP_HX_REQUEST']);

if (!$isHtmx) {
    header('Location: ' . $redirect);
    exit;
}

// htmx path: return form fields fragment
?>
<div class="row g-3 mb-3">
    <div class="col-md-6">
        <label for="contact_name" class="form-label">Name <span class="text-danger">*</span></label>
        <input type="text" class="form-control" id="contact_name" name="contact_name" required
               value="<?= htmlspecialchars($prefill['name']) ?>">
    </div>
    <div class="col-md-6">
        <label for="contact_email" class="form-label">Email <span class="text-danger">*</span></label>
        <input type="email" class="form-control" id="contact_email" name="contact_email" required
               value="<?= htmlspecialchars($prefill['email']) ?>">
    </div>
</div>
<div class="row g-3 mb-4">
    <div class="col-md-6">
        <label for="contact_idir" class="form-label">IDIR</label>
        <input type="text" class="form-control" id="contact_idir" name="contact_idir"
               value="<?= htmlspecialchars($prefill['idir']) ?>"
               hx-get="<?= $hubBase ?>/partners/lookup-person.php"
               hx-target="#contact-fields"
               hx-swap="innerHTML"
               hx-trigger="change"
               autocomplete="off">
        <div class="form-text">Change the IDIR to look up a different person.</div>
    </div>
    <div class="col-md-6">
        <label for="contact_title" class="form-label">Title</label>
        <input type="text" class="form-control" id="contact_title" name="contact_title"
               value="<?= htmlspecialchars($prefill['title']) ?>">
    </div>
</div>
