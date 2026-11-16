<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/venue_service.php';
require_once __DIR__ . '/includes/_form.php';

requireAuth(1);

$base = APP_BASE_PATH;
$form = venueFormDefaults();
$formErrors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $result = createVenue($db, $_POST);
    if ($result['type'] === 'success') {
        redirectWithFlash($base . '/venues/view.php?id=' . $result['venue_id'], $result['message'], 'success');
    }

    $form = $result['data'] ?? $form;
    $formErrors = $result['errors'] ?? [$result['message']];
}

$regionChoices = venueRegionOptions(null);
$cityChoices = venueFilterOptions($db)['cities'];
$submitLabel = 'Add Venue';
$cancelUrl = $base . '/venues/';

$page_title = 'Add Venue';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-lg-8 offset-lg-2 col-xl-6 offset-xl-3 p-4">
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="<?= $base ?>/venues/">Venues</a></li>
                    <li class="breadcrumb-item active" aria-current="page">Add Venue</li>
                </ol>
            </nav>

            <h1 class="mb-4">Add Venue<?= docInfoIcon('docs/guides/venues.md', 'About venues') ?></h1>

            <?php renderVenueForm($form, $formErrors, $regionChoices, $cityChoices, $submitLabel, $cancelUrl); ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
