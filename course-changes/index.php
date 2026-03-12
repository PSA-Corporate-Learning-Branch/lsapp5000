<?php
require_once __DIR__ . '/../includes/db_connection.php';

// Get change requests from the database
$stmt = $db->prepare("
    SELECT
        cc.*,
        c.CourseName
    FROM courses_changes cc
    LEFT JOIN courses c ON cc.courseid = c.CourseID
    WHERE cc.progress != 'Closed'
    ORDER BY
        cc.urgent DESC,
        cc.date_created DESC
");
$stmt->execute();
$changeRequests = $stmt->fetchAll();

$page_title = 'Change Request Dashboard';
include __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid mt-4">
    <div class="row">
        <div class="col">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <div>
                    <h1>Change Requests Dashboard</h1>
                    <p class="text-body-secondary mb-0">Incomplete change requests</p>
                </div>
                <div class="d-flex gap-2">
                    <a href="guidance.php" class="btn btn-outline-primary">Manage Guidance</a>
                    <a href="create.php" class="btn btn-primary">New Change Request</a>
                </div>
            </div>

            <?php if (!empty($changeRequests)) : ?>
                <div class="card">
                    <div class="card-body">
                        <!-- Search input will be added here by JavaScript -->
                        <div class="table-responsive">
                            <table class="table table-hover" id="requests-table">
                                <thead>
                                    <tr>
                                        <th>Request ID</th>
                                        <th>Course</th>
                                        <th>Category</th>
                                        <th>Scope</th>
                                        <th>Status</th>
                                        <th>Assigned To</th>
                                        <th>Date Created</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($changeRequests as $request) : ?>
                                    <tr>
                                        <td>
                                            <code><?= htmlspecialchars($request['changeid']) ?></code>
                                            <?php if ($request['urgent']) : ?>
                                                <span class="badge bg-danger ms-1">Urgent</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($request['CourseName']) : ?>
                                                <a href="../course_view.php?id=<?= htmlspecialchars($request['courseid']) ?>" class="text-decoration-none">
                                                    <?= htmlspecialchars($request['CourseName']) ?>
                                                </a>
                                            <?php else : ?>
                                                <span class="text-body-secondary">Unknown Course</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge bg-secondary-subtle text-body-emphasis">
                                                <?= htmlspecialchars($request['category'] ?: 'General') ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php
                                            $scopeClass = match ($request['scope']) {
                                                'Minor' => 'bg-success-subtle text-success-emphasis',
                                                'Moderate' => 'bg-warning-subtle text-warning-emphasis',
                                                'Major' => 'bg-danger-subtle text-danger-emphasis',
                                                default => 'bg-secondary-subtle text-body-emphasis'
                                            };
    ?>
                                            <span class="badge <?= $scopeClass ?>">
                                                <?= htmlspecialchars($request['scope'] ?: 'Unknown') ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php
                                            $statusClass = match ($request['progress']) {
                                                'In Progress' => 'bg-warning-subtle text-warning-emphasis',
                                                'In Review' => 'bg-info-subtle text-info-emphasis',
                                                'Ready to Publish' => 'bg-primary-subtle text-primary-emphasis',
                                                'Closed' => 'bg-success-subtle text-success-emphasis',
                                                default => 'bg-secondary-subtle text-body-emphasis'
                                            };
    ?>
                                            <span class="badge <?= $statusClass ?>">
                                                <?= htmlspecialchars($request['progress'] ?: 'Not Started') ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?= htmlspecialchars($request['assign_to'] ?: '—') ?>
                                        </td>
                                        <td>
                                            <?php if ($request['date_created']) : ?>
                                                <?= date('M j, Y', $request['date_created']) ?>
                                            <?php else : ?>
                                                <span class="text-body-secondary">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="btn-group" role="group">
                                                <a href="view.php?id=<?= htmlspecialchars($request['changeid']) ?>" class="btn btn-primary btn-sm">
                                                    View
                                                </a>
                                                <a href="edit.php?id=<?= htmlspecialchars($request['changeid']) ?>" class="btn btn-outline-primary btn-sm">
                                                    Edit
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            <?php else : ?>
                <div class="card">
                    <div class="card-body text-center py-5">
                        <p class="h5 text-body-secondary mb-3">No change requests found</p>
                        <p class="text-body-secondary mb-3">No incomplete change requests at this time.</p>
                        <a href="create.php" class="btn btn-primary">Create First Request</a>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Add search functionality
    const table = document.getElementById('requests-table');
    if (table) {
        const searchInput = document.createElement('input');
        searchInput.className = 'form-control mb-3';
        searchInput.placeholder = 'Search change requests...';
        searchInput.type = 'text';

        table.parentNode.insertBefore(searchInput, table);

        searchInput.addEventListener('input', function() {
            const searchTerm = this.value.toLowerCase();
            const rows = table.querySelectorAll('tbody tr');

            rows.forEach(row => {
                const text = row.textContent.toLowerCase();
                row.style.display = text.includes(searchTerm) ? '' : 'none';
            });
        });
    }
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>