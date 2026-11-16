<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/venue_service.php';

requireAuth();

$base = APP_BASE_PATH;
$venueId = (int)($_GET['id'] ?? 0);

$venue = $venueId > 0 ? getVenue($db, $venueId) : null;
if ($venue === null) {
    redirectTo($base . '/venues/');
}

$flash = getFlash();
$classes = venueClassSummary($db, $venueId);
$upcomingClasses = $classes['upcoming'];
$pastClasses = $classes['past'];
$totalClassCount = $classes['total'];

$isActive = (int)$venue['active'] === 1;
$venueName = trim((string)($venue['venue_name'] ?? ''));
if ($venueName === '') {
    $venueName = 'Venue #' . $venueId;
}

$page_title = htmlspecialchars($venueName);
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-start gap-2">
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="<?= $base ?>/venues/">Venues</a></li>
                <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($venueName) ?></li>
            </ol>
        </nav>
        <!-- Upper-right actions (no-sidebar page — #60) -->
        <?php if (isAdmin()) : ?>
        <div class="d-flex flex-wrap gap-2" data-pf-anchor="venue-actions">
            <a href="<?= $base ?>/venues/edit.php?id=<?= $venueId ?>" class="btn btn-sm btn-outline-primary">
                <i class="bi bi-pencil" aria-hidden="true"></i> Edit Venue
            </a>
            <form method="post" action="<?= $base ?>/venues/set-active.php" class="d-inline">
                <?= csrfField() ?>
                <input type="hidden" name="id" value="<?= $venueId ?>">
                <?php if ($isActive) : ?>
                    <input type="hidden" name="active" value="0">
                    <button type="submit" class="btn btn-sm btn-outline-secondary">
                        <i class="bi bi-archive" aria-hidden="true"></i> Deactivate
                    </button>
                <?php else : ?>
                    <input type="hidden" name="active" value="1">
                    <button type="submit" class="btn btn-sm btn-outline-success">
                        <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Reactivate
                    </button>
                <?php endif; ?>
            </form>
            <?php if (isSuperUser()) : ?>
                <a href="<?= $base ?>/delete.php?type=venue&amp;id=<?= $venueId ?>"
                   class="btn btn-sm btn-outline-danger" title="Permanently delete this venue (super only)">
                    <i class="bi bi-trash me-1" aria-hidden="true"></i>Delete Venue&hellip;
                </a>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($flash) : ?>
        <div class="alert alert-<?= htmlspecialchars($flash['type']) ?> alert-dismissible" role="alert">
            <?= htmlspecialchars($flash['message']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if (!$isActive) : ?>
        <div class="alert alert-warning d-flex gap-2 align-items-start" data-pf-anchor="venue-inactive-notice">
            <i class="bi bi-archive" aria-hidden="true"></i>
            <div>
                <strong>This venue is inactive.</strong>
                It stays on past classes but cannot be assigned to new ones<?= isAdmin() ? ' until it is reactivated' : '' ?>.
            </div>
        </div>
    <?php endif; ?>

    <div class="row">
        <div class="col-md-4">
            <!-- Venue Details Card -->
            <div class="card mb-4" data-pf-anchor="venue-details">
                <div class="card-body">
                    <div class="text-center mb-3">
                        <i class="bi bi-geo-alt-fill fs-1" aria-hidden="true"></i>
                    </div>
                    <h1 class="h4 card-title text-center"><?= htmlspecialchars($venueName) ?><?= docInfoIcon('docs/guides/venues.md', 'About venues') ?></h1>
                    <p class="text-center mb-0">
                        <?php if ($isActive) : ?>
                            <span class="badge fs-6 bg-success-subtle text-success-emphasis border border-success-subtle" data-venue-status="active">
                                <i class="bi bi-check-circle" aria-hidden="true"></i> Active
                            </span>
                        <?php else : ?>
                            <span class="badge fs-6 bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle" data-venue-status="inactive">
                                <i class="bi bi-archive" aria-hidden="true"></i> Inactive
                            </span>
                        <?php endif; ?>
                    </p>

                    <hr>

                    <dl class="row mb-0">
                        <dt class="col-sm-4">Status</dt>
                        <dd class="col-sm-8">
                            <?= $isActive ? 'Active — available for new classes' : 'Inactive — not available for new classes' ?>
                        </dd>

                        <?php if ($venue['address'] || $venue['city']) : ?>
                        <dt class="col-sm-4">Address</dt>
                        <dd class="col-sm-8">
                            <?php if ($venue['address']) : ?>
                                <?= htmlspecialchars($venue['address']) ?><br>
                            <?php endif; ?>
                            <?= htmlspecialchars($venue['city'] ?? '') ?><?= $venue['state_province'] ? ', ' . htmlspecialchars($venue['state_province']) : '' ?> <?= htmlspecialchars($venue['zip_postal'] ?? '') ?>
                        </dd>
                        <?php endif; ?>

                        <?php if ($venue['region']) : ?>
                        <dt class="col-sm-4">Region</dt>
                        <dd class="col-sm-8">
                            <a href="<?= $base ?>/venues/?region=<?= urlencode($venue['region']) ?>"><?= htmlspecialchars(venueRegionLabel($venue['region'])) ?></a>
                            <?php if (isset(VENUE_REGIONS[$venue['region']])) : ?>
                                <span class="text-body-secondary">(<?= htmlspecialchars($venue['region']) ?>)</span>
                            <?php endif; ?>
                        </dd>
                        <?php endif; ?>

                        <?php if ($venue['contact_name'] || $venue['business_phone'] || $venue['email']) : ?>
                        <dt class="col-sm-4">Contact</dt>
                        <dd class="col-sm-8">
                            <?php if ($venue['contact_name']) : ?>
                                <?= htmlspecialchars($venue['contact_name']) ?>
                            <?php endif; ?>
                            <?php if ($venue['business_phone']) : ?>
                                <br><a href="tel:<?= htmlspecialchars($venue['business_phone']) ?>"><?= htmlspecialchars($venue['business_phone']) ?></a>
                            <?php endif; ?>
                            <?php if ($venue['email']) : ?>
                                <br><a href="mailto:<?= htmlspecialchars($venue['email']) ?>"><?= htmlspecialchars($venue['email']) ?></a>
                            <?php endif; ?>
                        </dd>
                        <?php endif; ?>

                        <?php if ($venue['cancellation_policy']) : ?>
                        <dt class="col-sm-4">Cancellation</dt>
                        <dd class="col-sm-8"><?= nl2br(htmlspecialchars($venue['cancellation_policy'])) ?></dd>
                        <?php endif; ?>

                        <dt class="col-sm-4">Unionized</dt>
                        <dd class="col-sm-8"><?= venueIsUnionized($venue) ? 'Yes' : 'No' ?></dd>
                    </dl>
                </div>
            </div>

            <!-- Stats -->
            <div class="card" data-pf-anchor="venue-stats">
                <div class="card-body">
                    <h2 class="h5 card-title">Statistics</h2>
                    <ul class="list-group list-group-flush">
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            Upcoming Classes
                            <span class="badge bg-success rounded-pill"><?= count($upcomingClasses) ?></span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            Past 12 Months
                            <span class="badge bg-info-subtle text-info-emphasis rounded-pill"><?= count($pastClasses) ?></span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            All Time
                            <span class="badge bg-secondary rounded-pill"><?= $totalClassCount ?></span>
                        </li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="col-md-8">
            <!-- Upcoming Classes -->
            <?php if (!empty($upcomingClasses)) : ?>
            <div class="card mb-4" data-pf-anchor="venue-upcoming-classes">
                <div class="card-header bg-success-subtle">
                    <h2 class="h5 mb-0"><i class="bi bi-calendar-plus" aria-hidden="true"></i> Upcoming Classes (<?= count($upcomingClasses) ?>)</h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th scope="col">Course</th>
                                    <th scope="col">Date</th>
                                    <th scope="col">Method</th>
                                    <th scope="col">Enrollment</th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($upcomingClasses as $cl) : ?>
                                <tr>
                                    <td>
                                        <a href="<?= $base ?>/course.php?id=<?= urlencode($cl['course_id']) ?>" class="text-decoration-none">
                                            <?= htmlspecialchars($cl['course_name'] ?? '') ?>
                                        </a>
                                    </td>
                                    <td>
                                        <?= $cl['start_date'] ? date('M j, Y', strtotime($cl['start_date'])) : 'TBD' ?>
                                        <?php if ($cl['start_time']) : ?>
                                            <br><small class="text-body-secondary"><?= htmlspecialchars($cl['start_time'] ?? '') ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($cl['delivery_method'] ?? '—') ?></td>
                                    <td><?= $cl['enrolled'] ?? 0 ?> / <?= $cl['max_enroll'] ?? 'N/A' ?></td>
                                    <td>
                                        <a href="<?= $base ?>/class.php?id=<?= urlencode($cl['class_id']) ?>" class="btn btn-sm btn-outline-primary">View</a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Past Classes -->
            <?php if (!empty($pastClasses)) : ?>
            <div class="card mb-4" data-pf-anchor="venue-past-classes">
                <div class="card-header">
                    <h2 class="h5 mb-0"><i class="bi bi-clock-history" aria-hidden="true"></i> Past Classes (<?= count($pastClasses) ?>, last 12 months)</h2>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead>
                                <tr>
                                    <th scope="col">Course</th>
                                    <th scope="col">Date</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Enrollment</th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($pastClasses as $cl) : ?>
                                <tr>
                                    <td>
                                        <a href="<?= $base ?>/course.php?id=<?= urlencode($cl['course_id']) ?>" class="text-decoration-none">
                                            <?= htmlspecialchars($cl['course_name'] ?? '') ?>
                                        </a>
                                    </td>
                                    <td><?= $cl['start_date'] ? date('M j, Y', strtotime($cl['start_date'])) : 'TBD' ?></td>
                                    <td>
                                        <span class="badge bg-<?= ($cl['status'] ?? '') === 'Active' ? 'success' : 'secondary' ?>-subtle text-<?= ($cl['status'] ?? '') === 'Active' ? 'success' : 'secondary' ?>-emphasis">
                                            <?= htmlspecialchars($cl['status'] ?? 'N/A') ?>
                                        </span>
                                    </td>
                                    <td><?= $cl['enrolled'] ?? 0 ?> / <?= $cl['max_enroll'] ?? 'N/A' ?></td>
                                    <td>
                                        <a href="<?= $base ?>/class.php?id=<?= urlencode($cl['class_id']) ?>" class="btn btn-sm btn-outline-primary">View</a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if (empty($upcomingClasses) && empty($pastClasses)) : ?>
            <div class="alert alert-info">
                <i class="bi bi-info-circle" aria-hidden="true"></i>
                No classes in the last 12 months or upcoming at this venue<?= $totalClassCount > 0 ? ' (' . $totalClassCount . ' older)' : '' ?>.
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
