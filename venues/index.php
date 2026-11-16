<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/venue_service.php';

requireAuth();

$base = APP_BASE_PATH;
$flash = getFlash();

$filters = [
    'search' => (string)($_GET['search'] ?? ''),
    'region' => (string)($_GET['region'] ?? ''),
    'city' => (string)($_GET['city'] ?? ''),
    'status' => (string)($_GET['status'] ?? ''),
    'sort' => (string)($_GET['sort'] ?? 'name'),
];
$search = $filters['search'];
$region = $filters['region'];
$city = $filters['city'];
$status = $filters['status'];
$sortOrder = $filters['sort'];

$venues = listVenues($db, $filters);
$filterOptions = venueFilterOptions($db);
$stats = venueStats($db);

$page_title = 'Venues';
include __DIR__ . '/../includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar Filters -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
                <h2 class="h5 mb-4">Filters</h2>

                <form method="get" action="<?= $base ?>/venues/">
                    <div class="mb-4">
                        <label for="search" class="form-label">Search</label>
                        <input type="text" class="form-control" id="search" name="search"
                               value="<?= htmlspecialchars($search) ?>"
                               placeholder="Name, address, city, contact...">
                    </div>

                    <div class="mb-4">
                        <label for="region" class="form-label">Region</label>
                        <select class="form-select" id="region" name="region">
                            <option value="">All Regions</option>
                            <?php foreach ($filterOptions['regions'] as $r) : ?>
                                <option value="<?= htmlspecialchars($r) ?>" <?= $region === $r ? 'selected' : '' ?>>
                                    <?= htmlspecialchars(venueRegionLabel($r)) ?><?= isset(VENUE_REGIONS[$r]) ? ' (' . htmlspecialchars($r) . ')' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-4">
                        <label for="city" class="form-label">City</label>
                        <select class="form-select" id="city" name="city">
                            <option value="">All Cities</option>
                            <?php foreach ($filterOptions['cities'] as $c) : ?>
                                <option value="<?= htmlspecialchars($c) ?>" <?= $city === $c ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($c) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-4">
                        <label for="status" class="form-label">Status</label>
                        <select class="form-select" id="status" name="status">
                            <option value="">All</option>
                            <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option>
                            <option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                        </select>
                    </div>

                    <div class="mb-4">
                        <label for="sort" class="form-label">Sort By</label>
                        <select class="form-select" id="sort" name="sort">
                            <option value="name" <?= $sortOrder === 'name' ? 'selected' : '' ?>>Name</option>
                            <option value="city" <?= $sortOrder === 'city' ? 'selected' : '' ?>>City</option>
                            <option value="region" <?= $sortOrder === 'region' ? 'selected' : '' ?>>Region</option>
                            <option value="classes" <?= $sortOrder === 'classes' ? 'selected' : '' ?>>Most Classes</option>
                        </select>
                    </div>

                    <div class="d-grid gap-2">
                        <button type="submit" class="btn btn-primary">Apply Filters</button>
                        <a href="<?= $base ?>/venues/" class="btn btn-secondary">Clear All</a>
                    </div>
                </form>
            </div>

            <!-- Main Content -->
            <div class="col-md-9 p-4">
                <?php if ($flash) : ?>
                    <div class="alert alert-<?= htmlspecialchars($flash['type']) ?> alert-dismissible" role="alert">
                        <?= htmlspecialchars($flash['message']) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3">
                        <div>
                            <h1 class="mb-2">Venues<?= docInfoIcon('docs/guides/venues.md', 'About venues') ?></h1>
                            <p class="text-body-secondary mb-0">Training locations across British Columbia</p>
                        </div>
                        <div class="d-flex flex-wrap align-items-center gap-3 text-body-emphasis">
                            <div class="text-center">
                                <strong class="d-block h4 mb-0"><?= count($venues) ?></strong>
                                <small class="text-body-secondary">shown</small>
                            </div>
                            <div class="text-center">
                                <strong class="d-block h4 mb-0"><?= $stats['active'] ?></strong>
                                <small class="text-body-secondary">active</small>
                            </div>
                            <div class="text-center">
                                <strong class="d-block h4 mb-0"><?= $stats['cities'] ?></strong>
                                <small class="text-body-secondary">cities</small>
                            </div>
                            <div class="text-center">
                                <strong class="d-block h4 mb-0"><?= $stats['with_upcoming'] ?></strong>
                                <small class="text-body-secondary">with upcoming</small>
                            </div>
                            <?php if (isAdmin()) : ?>
                                <a href="<?= $base ?>/venues/create.php" class="btn btn-sm btn-primary">
                                    <i class="bi bi-plus-lg" aria-hidden="true"></i> Add Venue
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <?php if (count($venues) > 0) : ?>
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover mb-0">
                                    <thead>
                                        <tr>
                                            <th scope="col">Venue</th>
                                            <th scope="col">City</th>
                                            <th scope="col">Region</th>
                                            <th scope="col">Contact</th>
                                            <th scope="col">Classes</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($venues as $venue) :
                                            $venueName = trim((string)($venue['venue_name'] ?? ''));
                                            if ($venueName === '') {
                                                $venueName = 'Venue #' . (int)$venue['venue_id'];
                                            }
                                            ?>
                                        <tr>
                                            <td>
                                                <a href="<?= $base ?>/venues/view.php?id=<?= (int)$venue['venue_id'] ?>" class="text-decoration-none">
                                                    <strong><?= htmlspecialchars($venueName) ?></strong>
                                                </a>
                                                <?php if ((int)$venue['active'] !== 1) : ?>
                                                    <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle ms-1">Inactive</span>
                                                <?php endif; ?>
                                                <?php if ($venue['address']) : ?>
                                                    <br><small class="text-body-secondary"><?= htmlspecialchars($venue['address'] ?? '') ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($venue['city']) : ?>
                                                    <a href="?city=<?= urlencode($venue['city']) ?>" class="text-decoration-none">
                                                        <?= htmlspecialchars($venue['city'] ?? '') ?>
                                                    </a>
                                                <?php else : ?>
                                                    <span class="text-body-secondary">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($venue['region']) : ?>
                                                    <a href="?region=<?= urlencode($venue['region']) ?>" class="text-decoration-none"
                                                       title="<?= htmlspecialchars(venueRegionLabel($venue['region'])) ?>">
                                                        <?= htmlspecialchars($venue['region'] ?? '') ?>
                                                    </a>
                                                <?php else : ?>
                                                    <span class="text-body-secondary">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($venue['contact_name']) : ?>
                                                    <?= htmlspecialchars($venue['contact_name'] ?? '') ?>
                                                    <?php if ($venue['business_phone']) : ?>
                                                        <br><small class="text-body-secondary"><?= htmlspecialchars($venue['business_phone'] ?? '') ?></small>
                                                    <?php endif; ?>
                                                    <?php if ($venue['email']) : ?>
                                                        <br><small><a href="mailto:<?= htmlspecialchars($venue['email'] ?? '') ?>"><?= htmlspecialchars($venue['email'] ?? '') ?></a></small>
                                                    <?php endif; ?>
                                                <?php else : ?>
                                                    <span class="text-body-secondary">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($venue['upcoming_count'] > 0) : ?>
                                                    <span class="badge bg-success-subtle text-success-emphasis"><?= $venue['upcoming_count'] ?> upcoming</span>
                                                <?php endif; ?>
                                                <?php if ($venue['class_count'] > 0) : ?>
                                                    <br><small class="text-body-secondary"><?= $venue['class_count'] ?> total</small>
                                                <?php else : ?>
                                                    <span class="text-body-secondary">—</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                <?php else : ?>
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-body text-center py-5">
                            <p class="h5 text-body-secondary mb-3">No venues found</p>
                            <p class="text-body-secondary mb-0">Try adjusting your search or filters.</p>
                            <?php if (isAdmin()) : ?>
                                <a href="<?= $base ?>/venues/create.php" class="btn btn-sm btn-primary mt-3">
                                    <i class="bi bi-plus-lg" aria-hidden="true"></i> Add Venue
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
