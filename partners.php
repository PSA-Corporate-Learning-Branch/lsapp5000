<?php
require_once 'db_connection.php';
require_once 'Parsedown.php';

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
$orderBy = match($sortOrder) {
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
                <h5 class="mb-4">Filters</h5>
                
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
            <div class="col-md-9 p-4">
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

                <?php if (count($partners) > 0): ?>
                    <?php foreach ($partners as $partner): ?>
                    <div class="card bg-body-tertiary-subtle border-0 mb-4">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-start">
                                <div class="flex-grow-1">
                                    <div class="d-flex align-items-center gap-3 mb-3">
                                        <h4 class="mb-0"><?= htmlspecialchars($partner['name']) ?></h4>
                                        
                                        <?php if (isset($partnerCourses[$partner['id']])): ?>
                                            <div class="d-flex gap-2">
                                                <span class="badge bg-primary">
                                                    <?= $partnerCourses[$partner['id']]['course_count'] ?> courses
                                                </span>
                                                <span class="badge bg-success">
                                                    <?= $partnerCourses[$partner['id']]['active_count'] ?> active
                                                </span>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    
                                    <?php if ($partner['description']): ?>
                                        <div class="mb-3">
                                            <div class="text-body-secondary">
                                                <?= $parsedown->text($partner['description']) ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                    
                                    <div class="row">
                                        <div class="col-md-6">
                                            <?php if ($partner['employee_facing_contact']): ?>
                                                <div class="mb-2">
                                                    <strong>Contact:</strong> 
                                                    <?php if (filter_var($partner['employee_facing_contact'], FILTER_VALIDATE_EMAIL)): ?>
                                                        <a href="mailto:<?= htmlspecialchars($partner['employee_facing_contact']) ?>" class="text-decoration-none">
                                                            <?= htmlspecialchars($partner['employee_facing_contact']) ?>
                                                        </a>
                                                    <?php else: ?>
                                                        <?= htmlspecialchars($partner['employee_facing_contact']) ?>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endif; ?>
                                            
                                            <?php if ($partner['slug']): ?>
                                                <div class="mb-2">
                                                    <strong>Slug:</strong> <code class="text-body-emphasis"><?= htmlspecialchars($partner['slug']) ?></code>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                        
                                        <div class="col-md-6">
                                            <?php if ($partner['link']): ?>
                                                <div class="mb-2">
                                                    <a href="<?= htmlspecialchars($partner['link']) ?>" target="_blank" class="btn btn-primary btn-sm">
                                                        Visit Learning Hub
                                                    </a>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    
                                    <!-- Associated Contacts -->
                                    <?php if (isset($partnerContacts[$partner['id']]) && count($partnerContacts[$partner['id']]) > 0): ?>
                                        <div class="mt-3 pt-3 border-top">
                                            <h6 class="text-body-emphasis mb-3">Contacts</h6>
                                            <div class="row">
                                                <?php foreach ($partnerContacts[$partner['id']] as $contact): ?>
                                                    <div class="col-md-6 mb-3">
                                                        <div class="card border">
                                                            <div class="card-body py-2 px-3">
                                                                <div class="d-flex justify-content-between align-items-start">
                                                                    <div>
                                                                        <strong class="d-block"><?= htmlspecialchars($contact['name']) ?></strong>
                                                                        <?php if ($contact['title'] && $contact['title'] !== 'Unknown'): ?>
                                                                            <small class="text-body-secondary d-block"><?= htmlspecialchars($contact['title']) ?></small>
                                                                        <?php endif; ?>
                                                                        <?php if ($contact['role'] && $contact['role'] !== 'Unknown'): ?>
                                                                            <span class="badge bg-secondary-subtle text-body-emphasis" style="font-size: 0.7em;">
                                                                                <?= htmlspecialchars($contact['role']) ?>
                                                                            </span>
                                                                        <?php endif; ?>
                                                                    </div>
                                                                </div>
                                                                <?php if ($contact['email'] && $contact['email'] !== 'unknown@gov.bc.ca'): ?>
                                                                    <div class="mt-1">
                                                                        <small>
                                                                            <a href="mailto:<?= htmlspecialchars($contact['email']) ?>" class="text-decoration-none">
                                                                                <?= htmlspecialchars($contact['email']) ?>
                                                                            </a>
                                                                        </small>
                                                                    </div>
                                                                <?php endif; ?>
                                                                <?php if ($contact['idir'] && $contact['idir'] !== 'unknown'): ?>
                                                                    <div class="mt-1">
                                                                        <small class="text-body-secondary">IDIR: <?= htmlspecialchars($contact['idir']) ?></small>
                                                                    </div>
                                                                <?php endif; ?>
                                                            </div>
                                                        </div>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                    
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="card bg-body-tertiary-subtle">
                        <div class="card-body text-center py-5">
                            <h5 class="text-body-secondary mb-3">No partners found</h5>
                            <p class="text-body-secondary mb-0">Try adjusting your search criteria.</p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php include 'includes/footer.php'; ?>