<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth();

$base = APP_BASE_PATH;

// Get filter parameters
$search = $_GET['search'] ?? '';
$region = $_GET['region'] ?? '';
$city = $_GET['city'] ?? '';
$status = $_GET['status'] ?? '';
$sortOrder = $_GET['sort'] ?? 'name';

// Build query
$conditions = [];
$params = [];

if ($search) {
    $conditions[] = "(v.venue_name LIKE :search OR v.address LIKE :search OR v.city LIKE :search OR v.contact_name LIKE :search)";
    $params[':search'] = '%' . $search . '%';
}
if ($region) {
    $conditions[] = "v.region = :region";
    $params[':region'] = $region;
}
if ($city) {
    $conditions[] = "v.city = :city";
    $params[':city'] = $city;
}
if ($status === 'active') {
    $conditions[] = "v.active = 1";
} elseif ($status === 'inactive') {
    $conditions[] = "v.active = 0";
}

$whereClause = !empty($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '';

$orderBy = match ($sortOrder) {
    'city' => 'v.city ASC, v.venue_name ASC',
    'region' => 'v.region ASC, v.city ASC, v.venue_name ASC',
    'classes' => 'class_count DESC, v.venue_name ASC',
    default => 'v.venue_name ASC',
};

$query = "
    SELECT v.*,
        COUNT(DISTINCT cl.class_id) as class_count,
        COUNT(DISTINCT CASE WHEN cl.start_date >= date('now') THEN cl.class_id END) as upcoming_count
    FROM venues v
    LEFT JOIN _classes cl ON v.venue_id = cl.venue_id
    $whereClause
    GROUP BY v.venue_id
    ORDER BY $orderBy
";

$stmt = $db->prepare($query);
$stmt->execute($params);
$venues = $stmt->fetchAll();

// Filter options
$regionOptions = $db->query("SELECT DISTINCT region FROM venues WHERE region IS NOT NULL AND region != '' ORDER BY region")->fetchAll(PDO::FETCH_COLUMN);
$cityOptions = $db->query("SELECT DISTINCT city FROM venues WHERE city IS NOT NULL AND city != '' ORDER BY city")->fetchAll(PDO::FETCH_COLUMN);

// Stats
$totalVenues = count($venues);
$activeVenues = $db->query("SELECT COUNT(*) FROM venues WHERE active = 1")->fetchColumn();
$venuesWithUpcoming = $db->query("SELECT COUNT(DISTINCT venue_id) FROM _classes WHERE start_date >= date('now') AND venue_id IS NOT NULL")->fetchColumn();
$uniqueCities = $db->query("SELECT COUNT(DISTINCT city) FROM venues WHERE city IS NOT NULL AND city != ''")->fetchColumn();

$page_title = 'Venues';
include 'includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar Filters -->
            <div class="col-md-3 bg-body-tertiary border-end p-4" style="min-height: 100vh;">
                <h2 class="h5 mb-4">Filters</h2>

                <form method="get">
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
                            <?php foreach ($regionOptions as $r) : ?>
                                <option value="<?= htmlspecialchars($r) ?>" <?= $region === $r ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($r) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-4">
                        <label for="city" class="form-label">City</label>
                        <select class="form-select" id="city" name="city">
                            <option value="">All Cities</option>
                            <?php foreach ($cityOptions as $c) : ?>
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
                        <a href="venues.php" class="btn btn-secondary">Clear All</a>
                    </div>
                </form>
            </div>

            <!-- Main Content -->
            <div class="col-md-9 p-4">
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h1 class="mb-2">Venues<?= docInfoIcon('docs/guides/courses-and-classes.md', 'About Courses and Classes') ?></h1>
                            <p class="text-body-secondary mb-0">Training locations across British Columbia</p>
                        </div>
                        <div class="d-flex gap-3 text-body-emphasis">
                            <div class="text-center">
                                <strong class="d-block h4 mb-0"><?= $totalVenues ?></strong>
                                <small class="text-body-secondary">shown</small>
                            </div>
                            <div class="text-center">
                                <strong class="d-block h4 mb-0"><?= $uniqueCities ?></strong>
                                <small class="text-body-secondary">cities</small>
                            </div>
                            <div class="text-center">
                                <strong class="d-block h4 mb-0"><?= $venuesWithUpcoming ?></strong>
                                <small class="text-body-secondary">with upcoming</small>
                            </div>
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
                                                <a href="<?= $base ?>/venue.php?id=<?= (int)$venue['venue_id'] ?>" class="text-decoration-none">
                                                    <strong><?= htmlspecialchars($venueName) ?></strong>
                                                </a>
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
                                                    <a href="?region=<?= urlencode($venue['region']) ?>" class="text-decoration-none">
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
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>
