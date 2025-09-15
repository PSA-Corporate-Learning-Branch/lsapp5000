<?php
require_once 'db_connection.php';

// Get upcoming classes (today or future)
$query = "
    SELECT 
        cl.ClassID,
        cl.ItemCode,
        c.CourseID,
        c.CourseName,
        cl.StartDate,
        cl.EndDate,
        v.VenueName,
        v.City,
        cl.Enrolled,
        cl.Waitlisted,
        cl.MaxEnroll,
        cl.Status,
        cl.DeliveryMethod
    FROM classes cl
    JOIN courses c ON cl.CourseID = c.CourseID
    LEFT JOIN venues v ON cl.VenueID = v.VenueID
    WHERE cl.StartDate >= date('now')
    AND c.Status = 'Active'
    ORDER BY 
        CASE WHEN cl.StartDate IS NULL THEN 1 ELSE 0 END,
        cl.StartDate ASC, 
        c.CourseName
";

$stmt = $db->prepare($query);
$stmt->execute();
$classes = $stmt->fetchAll();

// Get facilitators for each class
$facilitators = [];
if (!empty($classes)) {
    $classIds = array_column($classes, 'ClassID');
    $placeholders = str_repeat('?,', count($classIds) - 1) . '?';
    
    $facilQuery = "
        SELECT 
            cl.ClassID,
            p.Name,
            p.Email,
            cp.Role
        FROM classes cl
        JOIN courses_people cp ON cl.CourseID = cp.CourseID
        JOIN people p ON cp.IDIR = p.IDIR
        WHERE cl.ClassID IN ($placeholders)
        AND cp.Role IN ('Facilitator', 'Instructor', 'Lead')
        ORDER BY cl.ClassID, cp.Role, p.Name
    ";
    
    $facilStmt = $db->prepare($facilQuery);
    $facilStmt->execute($classIds);
    $facilResults = $facilStmt->fetchAll();
    
    foreach ($facilResults as $facil) {
        $facilitators[$facil['ClassID']][] = $facil;
    }
}

$page_title = 'Upcoming Classes';
include 'includes/header.php'; 
?>
    
    <div class="container-fluid">
        <!-- Header -->
        <div class="bg-body-secondary-subtle p-4 mb-4 rounded">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h1 class="mb-2">Upcoming Classes</h1>
                    <p class="text-body-secondary mb-0">Current and upcoming scheduled classes</p>
                </div>
                <div class="text-body-emphasis">
                    <strong><?= count($classes) ?></strong> class<?= count($classes) !== 1 ? 'es' : '' ?> scheduled
                </div>
            </div>
        </div>

        <?php if (count($classes) > 0): ?>
            <div class="card bg-body-tertiary-subtle">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead class="table-dark-subtle">
                                <tr>
                                    <th scope="col">Item Code</th>
                                    <th scope="col" width="150">Start Date</th>
                                    <th scope="col">Course Name</th>
                                    <th scope="col">Location</th>
                                    <th scope="col">Facilitators</th>
                                    <th scope="col">Enrollment</th>
                                    <th scope="col">Waitlisted</th>
                                    <th scope="col">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($classes as $class): ?>
                                    <tr>
                                        <td>
                                            <code class="text-body-emphasis"><?= htmlspecialchars($class['ItemCode'] ?? 'N/A') ?></code>
                                        </td>
                                        <td>
                                            <?php 
                                            if ($class['StartDate']) {
                                                echo '<a href="class_detail.php?id=' . $class['ClassID'] . '" class="text-decoration-none">';
                                                echo '<strong>' . date('M j, Y', strtotime($class['StartDate'])) . '</strong>';
                                                echo '<br><small class="text-body-secondary">' . date('D', strtotime($class['StartDate'])) . '</small>';
                                                echo '</a>';
                                            } else {
                                                echo '<a href="class_detail.php?id=' . $class['ClassID'] . '" class="text-decoration-none">';
                                                echo '<span class="text-warning">TBD</span>';
                                                echo '</a>';
                                            }
                                            ?>
                                        </td>
                                        <td>
                                            <a href="course_view.php?id=<?= $class['CourseID'] ?>" class="text-decoration-none">
                                                <strong><?= htmlspecialchars($class['CourseName']) ?></strong>
                                            </a>
                                            <?php if ($class['DeliveryMethod']): ?>
                                                <br><small class="text-body-secondary"><?= htmlspecialchars($class['DeliveryMethod']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($class['VenueName']): ?>
                                                <strong><?= htmlspecialchars($class['VenueName']) ?></strong>
                                                <?php if ($class['City']): ?>
                                                    <br><small class="text-body-secondary"><?= htmlspecialchars($class['City']) ?></small>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span class="text-body-secondary">TBD</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php 
                                            $classId = $class['ClassID'];
                                            if (isset($facilitators[$classId]) && count($facilitators[$classId]) > 0) {
                                                $facilNames = [];
                                                foreach ($facilitators[$classId] as $facil) {
                                                    $facilNames[] = '<small>' . htmlspecialchars($facil['Name']) . '</small>';
                                                }
                                                echo implode('<br>', $facilNames);
                                            } else {
                                                echo '<span class="text-body-secondary">TBD</span>';
                                            }
                                            ?>
                                        </td>
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <div class="me-2">
                                                    <strong><?= $class['Enrolled'] ?? 0 ?></strong> / <?= $class['MaxEnroll'] ?? 'N/A' ?>
                                                </div>
                                                <?php if ($class['MaxEnroll'] && $class['Enrolled']): ?>
                                                    <?php 
                                                    $percentage = ($class['Enrolled'] / $class['MaxEnroll']) * 100;
                                                    $progressClass = $percentage >= 90 ? 'bg-danger' : ($percentage >= 75 ? 'bg-warning' : 'bg-success');
                                                    ?>
                                                    <div class="progress" style="width: 60px; height: 8px;">
                                                        <div class="progress-bar <?= $progressClass ?>" style="width: <?= min(100, $percentage) ?>%"></div>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <?php if ($class['Waitlisted'] > 0): ?>
                                                <span class="badge bg-warning text-dark"><?= $class['Waitlisted'] ?></span>
                                            <?php else: ?>
                                                <span class="text-body-secondary">0</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge bg-<?= $class['Status'] === 'Active' ? 'success' : ($class['Status'] === 'Cancelled' ? 'danger' : 'secondary') ?>">
                                                <?= htmlspecialchars($class['Status']) ?>
                                            </span>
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
                    <h5 class="text-body-secondary mb-3">No upcoming classes scheduled</h5>
                    <p class="text-body-secondary mb-0">There are currently no classes scheduled for future dates.</p>
                </div>
            </div>
        <?php endif; ?>
    </div>
<?php include 'includes/footer.php'; ?>