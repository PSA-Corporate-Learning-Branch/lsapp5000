<?php
require_once 'db_connection.php';

// Get filter parameters
$search = $_GET['search'] ?? '';
$status = $_GET['status'] ?? ['Active'];
$sortOrder = $_GET['sort'] ?? 'name';

// Ensure arrays for multi-select filters
if (!is_array($status)) $status = [];

// Build search conditions
$conditions = [];
$params = [];

// Search filter
if ($search) {
    $conditions[] = "(Name LIKE :search OR Email LIKE :search OR IDIR LIKE :search OR Title LIKE :search OR Role LIKE :search)";
    $params[':search'] = '%' . $search . '%';
}

// Status filter
if (!empty($status)) {
    $statusPlaceholders = [];
    foreach ($status as $index => $statusValue) {
        $placeholder = ':status' . $index;
        $statusPlaceholders[] = $placeholder;
        $params[$placeholder] = $statusValue;
    }
    $conditions[] = "Status IN (" . implode(',', $statusPlaceholders) . ")";
}

// Build query
$whereClause = !empty($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '';

// Sorting
$orderBy = match($sortOrder) {
    'role' => 'CASE WHEN Role IS NOT NULL THEN Role ELSE "ZZZ" END ASC, Name ASC',
    'title' => 'CASE WHEN Title IS NOT NULL THEN Title ELSE "ZZZ" END ASC, Name ASC',
    default => 'Name ASC'
};

$query = "SELECT * FROM people $whereClause ORDER BY $orderBy";

$stmt = $db->prepare($query);
$stmt->execute($params);
$people = $stmt->fetchAll();


$page_title = 'People';
include 'includes/header.php'; 
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar Filters -->
            <div class="col-md-3 bg-body-tertiary-subtle border-end p-4" style="min-height: 100vh;">
                <h5 class="mb-4">Filters</h5>
                
                <form method="get" action="">
                    <!-- Search -->
                    <div class="mb-4">
                        <label for="search" class="form-label">Search</label>
                        <input type="text" class="form-control" id="search" name="search" 
                               value="<?= htmlspecialchars($search) ?>" 
                               placeholder="Name, email, IDIR, title, role...">
                    </div>
                    
                    <!-- Status Filter -->
                    <div class="mb-4">
                        <label class="form-label">Status</label>
                        <?php
                        $statusOptions = $db->query("SELECT DISTINCT Status FROM people WHERE Status IS NOT NULL ORDER BY Status")->fetchAll(PDO::FETCH_COLUMN);
                        foreach ($statusOptions as $statusOption):
                        ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="status[]" 
                                   value="<?= htmlspecialchars($statusOption) ?>" id="status_<?= htmlspecialchars($statusOption) ?>"
                                   <?= in_array($statusOption, $status) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="status_<?= htmlspecialchars($statusOption) ?>">
                                <?= htmlspecialchars($statusOption) ?>
                            </label>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    
                    <!-- Sort Order -->
                    <div class="mb-4">
                        <label for="sort" class="form-label">Sort By</label>
                        <select class="form-select" id="sort" name="sort">
                            <option value="name" <?= $sortOrder === 'name' ? 'selected' : '' ?>>Name</option>
                            <option value="role" <?= $sortOrder === 'role' ? 'selected' : '' ?>>Role</option>
                            <option value="title" <?= $sortOrder === 'title' ? 'selected' : '' ?>>Title</option>
                        </select>
                    </div>
                    
                    <div class="d-grid gap-2">
                        <button type="submit" class="btn btn-primary">Apply Filters</button>
                        <a href="people.php" class="btn btn-outline-secondary">Clear All</a>
                    </div>
                </form>
            </div>
            
            <!-- Main Content -->
            <div class="col-md-9 p-4">
                <!-- Header -->
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h1 class="mb-2">People</h1>
                            <p class="text-body-secondary mb-0">Staff and instructors in the learning system</p>
                        </div>
                        <div class="text-body-emphasis">
                            <strong><?= count($people) ?></strong> people found
                        </div>
                    </div>
                </div>

                <?php if (count($people) > 0): ?>
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover mb-0">
                                    <thead class="table-dark-subtle">
                                        <tr>
                                            <th scope="col">Name</th>
                                            <th scope="col">Email</th>
                                            <th scope="col">IDIR</th>
                                            <th scope="col">Title</th>
                                            <th scope="col">Role</th>
                                            <th scope="col">Phone</th>
                                            <th scope="col">Status</th>
                                            <th scope="col">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($people as $person): ?>
                                            <tr>
                                                <td>
                                                    <a href="person_view.php?id=<?= urlencode($person['IDIR']) ?>" class="text-decoration-none">
                                                        <strong><?= htmlspecialchars($person['Name']) ?></strong>
                                                    </a>
                                                </td>
                                                <td>
                                                    <?php if ($person['Email']): ?>
                                                        <a href="mailto:<?= htmlspecialchars($person['Email']) ?>" class="text-decoration-none">
                                                            <?= htmlspecialchars($person['Email']) ?>
                                                        </a>
                                                    <?php else: ?>
                                                        <span class="text-body-secondary">—</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php if ($person['IDIR']): ?>
                                                        <code class="text-body-emphasis"><?= htmlspecialchars($person['IDIR']) ?></code>
                                                    <?php else: ?>
                                                        <span class="text-body-secondary">—</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php if ($person['Title']): ?>
                                                        <?= htmlspecialchars($person['Title']) ?>
                                                    <?php else: ?>
                                                        <span class="text-body-secondary">—</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php if ($person['Role']): ?>
                                                        <?= htmlspecialchars($person['Role']) ?>
                                                    <?php else: ?>
                                                        <span class="text-body-secondary">—</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php if ($person['Phone']): ?>
                                                        <?= htmlspecialchars($person['Phone']) ?>
                                                    <?php else: ?>
                                                        <span class="text-body-secondary">—</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <span class="badge bg-<?= $person['Status'] === 'Active' ? 'success' : 'secondary' ?>">
                                                        <?= htmlspecialchars($person['Status']) ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <a href="person_view.php?id=<?= urlencode($person['IDIR']) ?>" class="btn btn-sm btn-outline-primary">
                                                        <i class="bi bi-person-badge"></i> View Profile
                                                    </a>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-body text-center py-5">
                            <h5 class="text-body-secondary mb-3">No people found</h5>
                            <p class="text-body-secondary mb-0">Try adjusting your search criteria or filters.</p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>