<?php
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/Parsedown.php';

// Get filter parameters
$search = $_GET['search'] ?? '';
$sortOrder = $_GET['sort'] ?? 'name';

// Build search conditions
$conditions = [];
$params = [];

// Search filter - include partner contacts
if ($search) {
    $conditions[] = "(p.name LIKE :search OR p.description LIKE :search OR p.employee_facing_contact LIKE :search OR p.id IN (SELECT partner_id FROM partner_contacts WHERE name LIKE :search_contacts))";
    $params[':search'] = '%' . $search . '%';
    $params[':search_contacts'] = '%' . $search . '%';
}

// Build query
$whereClause = !empty($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '';

// Sorting
$orderBy = match ($sortOrder) {
    'recent' => 'id DESC',
    default => 'name ASC'
};

$query = "SELECT p.* FROM partners p $whereClause ORDER BY $orderBy";

$stmt = $db->prepare($query);
$stmt->execute($params);
$partners = $stmt->fetchAll();

// Get course counts and contacts for each partner
$partnerCourses = [];
$partnerContacts = [];
if (!empty($partners)) {
    $partnerIds = array_column($partners, 'id');
    $placeholders = str_repeat('?,', count($partnerIds) - 1) . '?';

    // Get course counts
    $courseCountQuery = "
        SELECT 
            LearningHubPartner as partner_id,
            COUNT(*) as course_count,
            COUNT(CASE WHEN Status = 'Active' THEN 1 END) as active_count
        FROM courses 
        WHERE LearningHubPartner IN ($placeholders)
        GROUP BY LearningHubPartner
    ";

    $courseStmt = $db->prepare($courseCountQuery);
    $courseStmt->execute($partnerIds);
    $courseCounts = $courseStmt->fetchAll();

    foreach ($courseCounts as $count) {
        $partnerCourses[$count['partner_id']] = $count;
    }

    // Get partner contacts
    $contactQuery = "
        SELECT *
        FROM partner_contacts
        WHERE partner_id IN ($placeholders)
        ORDER BY partner_id, name
    ";

    $contactStmt = $db->prepare($contactQuery);
    $contactStmt->execute($partnerIds);
    $contacts = $contactStmt->fetchAll();

    foreach ($contacts as $contact) {
        $partnerContacts[$contact['partner_id']][] = $contact;
    }
}

// Initialize Parsedown for description markdown
$parsedown = new Parsedown();

$page_title = 'Learning Partners';
include 'includes/header.php';
?>
    <div class="container-fluid">
        <div class="row">
            <!-- Sidebar Filters -->
            <div class="col-md-3 bg-body-tertiary-subtle border-end p-4" style="min-height: 100vh;">
                <h2 class="h5 mb-4">Filters</h2>
                
                <form method="get" action="">
                    <!-- Search -->
                    <div class="mb-4">
                        <label for="search" class="form-label">Search</label>
                        <input type="text" class="form-control" id="search" name="search" 
                               value="<?= htmlspecialchars($search) ?>" 
                               placeholder="Name, description, contact...">
                    </div>
                    
                    <!-- Sort Order -->
                    <div class="mb-4">
                        <label for="sort" class="form-label">Sort By</label>
                        <select class="form-select" id="sort" name="sort">
                            <option value="name" <?= $sortOrder === 'name' ? 'selected' : '' ?>>Name</option>
                            <option value="recent" <?= $sortOrder === 'recent' ? 'selected' : '' ?>>Recently Added</option>
                        </select>
                    </div>
                    
                    <div class="d-grid gap-2">
                        <button type="submit" class="btn btn-primary">Apply Filters</button>
                        <a href="partners.php" class="btn btn-outline-secondary">Clear All</a>
                    </div>
                </form>
            </div>
            
            <!-- Main Content -->
            <div class="col p-4">
                <!-- Header -->
                <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h1 class="mb-2">Learning Partners</h1>
                            <p class="text-body-secondary mb-0">External organizations providing learning opportunities</p>
                        </div>
                        <div class="text-body-emphasis">
                            <strong><?= count($partners) ?></strong> partner<?= count($partners) !== 1 ? 's' : '' ?> found
                        </div>
                    </div>
                </div>

                <?php if (count($partners) > 0) : ?>
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover mb-0">
                                    <thead class="table-dark-subtle">
                                        <tr>
                                            <th scope="col">Name</th>
                                            <th scope="col">Contact</th>
                                            <th scope="col" class="text-center">Courses</th>
                                            <th scope="col" class="text-center">Active</th>
                                            <th scope="col">Actions</th>
                                        </tr>
                                    </thead>
                            <tbody>
                                <?php foreach ($partners as $partner) : ?>
                                <tr>
                                    <td>
                                        <a href="partner_view.php?id=<?= $partner['id'] ?>" class="text-decoration-none">
                                            <strong><?= htmlspecialchars($partner['name']) ?></strong>
                                        </a>
                                        <?php if (isset($partnerContacts[$partner['id']]) && count($partnerContacts[$partner['id']]) > 0) : ?>
                                            <br>
                                            <small class="text-body-secondary">
                                                <?= count($partnerContacts[$partner['id']]) ?> contact<?= count($partnerContacts[$partner['id']]) !== 1 ? 's' : '' ?>
                                            </small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($partner['employee_facing_contact']) : ?>
                                            <?php if (filter_var($partner['employee_facing_contact'], FILTER_VALIDATE_EMAIL)) : ?>
                                                <a href="mailto:<?= htmlspecialchars($partner['employee_facing_contact']) ?>" class="text-decoration-none">
                                                    <?= htmlspecialchars($partner['employee_facing_contact']) ?>
                                                </a>
                                            <?php else : ?>
                                                <?= htmlspecialchars($partner['employee_facing_contact']) ?>
                                            <?php endif; ?>
                                        <?php else : ?>
                                            <span class="text-body-secondary">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if (isset($partnerCourses[$partner['id']])) : ?>
                                            <span class="badge bg-primary">
                                                <?= $partnerCourses[$partner['id']]['course_count'] ?>
                                            </span>
                                        <?php else : ?>
                                            <span class="badge bg-secondary-subtle text-body-emphasis">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if (isset($partnerCourses[$partner['id']])) : ?>
                                            <span class="badge bg-success">
                                                <?= $partnerCourses[$partner['id']]['active_count'] ?>
                                            </span>
                                        <?php else : ?>
                                            <span class="badge bg-secondary-subtle text-body-emphasis">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a href="partner_view.php?id=<?= $partner['id'] ?>" class="btn btn-outline-primary btn-sm me-1">
                                            View
                                        </a>
                                        <?php if ($partner['link']) : ?>
                                            <a href="<?= htmlspecialchars($partner['link']) ?>" target="_blank" class="btn btn-primary btn-sm">
                                                Hub
                                            </a>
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
                            <p class="h5 text-body-secondary mb-3">No partners found</p>
                            <p class="text-body-secondary mb-0">Try adjusting your search criteria.</p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>