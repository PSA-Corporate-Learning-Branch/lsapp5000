<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth();

$base = APP_BASE_PATH;
$venueId = (int)($_GET['id'] ?? 0);

if (!$venueId) {
    header('Location: ' . $base . '/venues.php');
    exit;
}

$stmt = $db->prepare("SELECT * FROM venues WHERE venue_id = ?");
$stmt->execute([$venueId]);
$venue = $stmt->fetch();

if (!$venue) {
    header('Location: ' . $base . '/venues.php');
    exit;
}

// Get upcoming classes at this venue
$upcomingStmt = $db->prepare("
    SELECT cl.ClassID, cl.CourseID, c.course_name, cl.StartDate, cl.EndDate,
           cl.StartTime, cl.Status, cl.Enrolled, cl.MaxEnroll, cl.DeliveryMethod
    FROM classes cl
    JOIN courses c ON cl.CourseID = c.course_id
    WHERE cl.VenueID = ?
    AND cl.StartDate >= date('now')
    ORDER BY cl.StartDate ASC
");
$upcomingStmt->execute([$venueId]);
$upcomingClasses = $upcomingStmt->fetchAll();

// Get past classes at this venue (last 12 months)
$pastStmt = $db->prepare("
    SELECT cl.ClassID, cl.CourseID, c.course_name, cl.StartDate, cl.EndDate,
           cl.Status, cl.Enrolled, cl.MaxEnroll
    FROM classes cl
    JOIN courses c ON cl.CourseID = c.course_id
    WHERE cl.VenueID = ?
    AND cl.StartDate < date('now')
    AND cl.StartDate >= date('now', '-12 months')
    ORDER BY cl.StartDate DESC
");
$pastStmt->execute([$venueId]);
$pastClasses = $pastStmt->fetchAll();

// Total class count all time
$totalClasses = $db->prepare("SELECT COUNT(*) FROM classes WHERE VenueID = ?");
$totalClasses->execute([$venueId]);
$totalClassCount = (int)$totalClasses->fetchColumn();

$page_title = htmlspecialchars($venue['venue_name'] ?? 'Venue');
include 'includes/header.php';
?>

<div class="container-fluid mt-4">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= $base ?>/venues.php">Venues</a></li>
            <li class="breadcrumb-item active"><?= htmlspecialchars($venue['venue_name'] ?? '') ?></li>
        </ol>
    </nav>

    <div class="row">
        <div class="col-md-4">
            <!-- Venue Details Card -->
            <div class="card mb-4" data-pf-anchor="venue-details">
                <div class="card-body">
                    <div class="text-center mb-3">
                        <i class="bi bi-geo-alt-fill fs-1"></i>
                    </div>
                    <h1 class="h4 card-title text-center"><?= htmlspecialchars($venue['venue_name'] ?? '') ?><?= docInfoIcon('docs/guides/courses-and-classes.md', 'About Courses and Classes') ?></h1>

                    <hr>

                    <dl class="row mb-0">
                        <?php if ($venue['address']) : ?>
                        <dt class="col-sm-4">Address</dt>
                        <dd class="col-sm-8">
                            <?= htmlspecialchars($venue['address'] ?? '') ?>
                            <?php if ($venue['city'] || $venue['state_province'] || $venue['zip_postal']) : ?>
                                <br><?= htmlspecialchars($venue['city'] ?? '') ?><?= $venue['state_province'] ? ', ' . htmlspecialchars($venue['state_province']) : '' ?> <?= htmlspecialchars($venue['zip_postal'] ?? '') ?>
                            <?php endif; ?>
                        </dd>
                        <?php endif; ?>

                        <?php if ($venue['region']) : ?>
                        <dt class="col-sm-4">Region</dt>
                        <dd class="col-sm-8">
                            <a href="<?= $base ?>/venues.php?region=<?= urlencode($venue['region']) ?>"><?= htmlspecialchars($venue['region'] ?? '') ?></a>
                        </dd>
                        <?php endif; ?>

                        <?php if ($venue['contact_name']) : ?>
                        <dt class="col-sm-4">Contact</dt>
                        <dd class="col-sm-8">
                            <?= htmlspecialchars($venue['contact_name'] ?? '') ?>
                            <?php if ($venue['business_phone']) : ?>
                                <br><a href="tel:<?= htmlspecialchars($venue['business_phone'] ?? '') ?>"><?= htmlspecialchars($venue['business_phone'] ?? '') ?></a>
                            <?php endif; ?>
                            <?php if ($venue['email']) : ?>
                                <br><a href="mailto:<?= htmlspecialchars($venue['email'] ?? '') ?>"><?= htmlspecialchars($venue['email'] ?? '') ?></a>
                            <?php endif; ?>
                        </dd>
                        <?php endif; ?>

                        <?php if ($venue['cancellation_policy']) : ?>
                        <dt class="col-sm-4">Cancellation</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars($venue['cancellation_policy'] ?? '') ?></dd>
                        <?php endif; ?>

                        <?php if ($venue['union_status']) : ?>
                        <dt class="col-sm-4">Union</dt>
                        <dd class="col-sm-8"><?= htmlspecialchars($venue['union_status'] ?? '') ?></dd>
                        <?php endif; ?>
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
                            <span class="badge bg-info rounded-pill"><?= count($pastClasses) ?></span>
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
                    <h2 class="h5 mb-0"><i class="bi bi-calendar-plus"></i> Upcoming Classes (<?= count($upcomingClasses) ?>)</h2>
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
                                        <a href="<?= $base ?>/course.php?id=<?= urlencode($cl['CourseID']) ?>" class="text-decoration-none">
                                            <?= htmlspecialchars($cl['course_name'] ?? '') ?>
                                        </a>
                                    </td>
                                    <td>
                                        <?= $cl['StartDate'] ? date('M j, Y', strtotime($cl['StartDate'])) : 'TBD' ?>
                                        <?php if ($cl['StartTime']) : ?>
                                            <br><small class="text-body-secondary"><?= htmlspecialchars($cl['StartTime'] ?? '') ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($cl['DeliveryMethod'] ?? '—') ?></td>
                                    <td><?= $cl['Enrolled'] ?? 0 ?> / <?= $cl['MaxEnroll'] ?? 'N/A' ?></td>
                                    <td>
                                        <a href="<?= $base ?>/class.php?id=<?= urlencode($cl['ClassID']) ?>" class="btn btn-sm btn-outline-primary">View</a>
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
                    <h2 class="h5 mb-0"><i class="bi bi-clock-history"></i> Past Classes (<?= count($pastClasses) ?>, last 12 months)</h2>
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
                                        <a href="<?= $base ?>/course.php?id=<?= urlencode($cl['CourseID']) ?>" class="text-decoration-none">
                                            <?= htmlspecialchars($cl['course_name'] ?? '') ?>
                                        </a>
                                    </td>
                                    <td><?= $cl['StartDate'] ? date('M j, Y', strtotime($cl['StartDate'])) : 'TBD' ?></td>
                                    <td>
                                        <span class="badge bg-<?= ($cl['Status'] ?? '') === 'Active' ? 'success' : 'secondary' ?>-subtle text-<?= ($cl['Status'] ?? '') === 'Active' ? 'success' : 'secondary' ?>-emphasis">
                                            <?= htmlspecialchars($cl['Status'] ?? 'N/A') ?>
                                        </span>
                                    </td>
                                    <td><?= $cl['Enrolled'] ?? 0 ?> / <?= $cl['MaxEnroll'] ?? 'N/A' ?></td>
                                    <td>
                                        <a href="<?= $base ?>/class.php?id=<?= urlencode($cl['ClassID']) ?>" class="btn btn-sm btn-outline-primary">View</a>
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
            <div class="alert alert-info-subtle border-info-subtle">
                <i class="bi bi-info-circle"></i> No classes have been scheduled at this venue.
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
