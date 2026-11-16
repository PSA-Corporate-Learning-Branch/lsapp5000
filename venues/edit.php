<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/venue_service.php';
require_once __DIR__ . '/includes/_form.php';

requireAuth(1);

$base = APP_BASE_PATH;
$venueId = (int)($_GET['id'] ?? 0);

$venue = $venueId > 0 ? getVenue($db, $venueId) : null;
if ($venue === null) {
    redirectWithFlash($base . '/venues/', 'Venue not found.', 'warning');
}

$viewUrl = $base . '/venues/view.php?id=' . $venueId;
$form = $venue;
$formErrors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $result = updateVenue($db, $venueId, $_POST);
    if ($result['type'] !== 'danger') {
        redirectWithFlash($viewUrl, $result['message'], $result['type']);
    }

    $form = $result['data'] ?? $form;
    $formErrors = $result['errors'] ?? [$result['message']];
}

// Offer the venue's *stored* region even if it is a legacy code, so a failed
// submit that changed the region can still put it back.
$regionChoices = venueRegionOptions((string)($venue['region'] ?? ''));
$cityChoices = venueFilterOptions($db)['cities'];
$submitLabel = 'Save Changes';
$cancelUrl = $viewUrl;

$venueName = trim((string)($venue['venue_name'] ?? '')) ?: 'Venue #' . $venueId;
$page_title = 'Edit ' . htmlspecialchars($venueName);
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-lg-8 offset-lg-2 col-xl-6 offset-xl-3 p-4">
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="<?= $base ?>/venues/">Venues</a></li>
                    <li class="breadcrumb-item"><a href="<?= htmlspecialchars($viewUrl) ?>"><?= htmlspecialchars($venueName) ?></a></li>
                    <li class="breadcrumb-item active" aria-current="page">Edit</li>
                </ol>
            </nav>

            <h1 class="mb-4">Edit Venue</h1>

            <?php renderVenueForm($form, $formErrors, $regionChoices, $cityChoices, $submitLabel, $cancelUrl); ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
