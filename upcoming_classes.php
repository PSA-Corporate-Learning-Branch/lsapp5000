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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Upcoming Classes Dashboard</title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
    <script>
    function sortTable(columnIndex) {
        const table = document.querySelector('.upcoming-classes-table');
        const tbody = table.querySelector('tbody');
        const rows = Array.from(tbody.querySelectorAll('tr')).filter(row => !row.querySelector('.no-results'));
        
        // Get current sort direction
        const th = table.querySelectorAll('th')[columnIndex];
        const currentSort = th.dataset.sort || 'none';
        
        // Reset all other headers
        table.querySelectorAll('th').forEach(header => {
            if (header !== th) {
                header.dataset.sort = 'none';
                header.classList.remove('sort-asc', 'sort-desc');
            }
        });
        
        // Determine new sort direction
        let newSort = currentSort === 'asc' ? 'desc' : 'asc';
        th.dataset.sort = newSort;
        th.classList.remove('sort-asc', 'sort-desc');
        th.classList.add('sort-' + newSort);
        
        // Sort rows
        rows.sort((a, b) => {
            let aValue = a.cells[columnIndex].textContent.trim();
            let bValue = b.cells[columnIndex].textContent.trim();
            
            // Special handling for date columns
            if (columnIndex === 1) { // Start Date
                aValue = new Date(aValue).getTime() || 0;
                bValue = new Date(bValue).getTime() || 0;
            }
            // Special handling for numeric columns
            else if (columnIndex === 6 || columnIndex === 7) { // Enrolled, Waitlisted
                aValue = parseInt(aValue) || 0;
                bValue = parseInt(bValue) || 0;
            }
            
            // Compare values
            if (aValue < bValue) return newSort === 'asc' ? -1 : 1;
            if (aValue > bValue) return newSort === 'asc' ? 1 : -1;
            return 0;
        });
        
        // Reattach sorted rows
        rows.forEach(row => tbody.appendChild(row));
    }
    </script>
    
    <div class="container">
        <div class="breadcrumb">
            <a href="courses.php">← Back to Course List</a>
        </div>
        
        <h1>Current & Upcoming Classes Dashboard</h1>
        
        <div class="course-count">
            <strong><?= count($classes) ?></strong> current and upcoming classes scheduled
        </div>
        
        <?php if (count($classes) > 0): ?>
            <table class="upcoming-classes-table course-table">
                <thead>
                    <tr>
                        <th onclick="sortTable(0)" class="sortable">Item Code</th>
                        <th onclick="sortTable(1)" class="sortable">Start Date</th>
                        <th onclick="sortTable(2)" class="sortable">Course Name</th>
                        <th onclick="sortTable(3)" class="sortable">Venue</th>
                        <th onclick="sortTable(4)" class="sortable">City</th>
                        <th onclick="sortTable(5)" class="sortable">Facilitators</th>
                        <th onclick="sortTable(6)" class="sortable">Enrolled</th>
                        <th onclick="sortTable(7)" class="sortable">Waitlisted</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($classes as $class): ?>
                        <tr class="<?= $class['Status'] !== 'Active' ? 'inactive-class' : '' ?>">
                            <td><?= htmlspecialchars($class['ItemCode'] ?? 'N/A') ?></td>
                            <td>
                                <?php 
                                if ($class['StartDate']) {
                                    echo '<a href="class_detail.php?id=' . $class['ClassID'] . '">' . date('D M j', strtotime($class['StartDate'])) . '</a>';
                                } else {
                                    echo '<a href="class_detail.php?id=' . $class['ClassID'] . '">TBD</a>';
                                }
                                ?>
                            </td>
                            <td>
                                <a href="course_view.php?id=<?= $class['CourseID'] ?>">
                                    <?= htmlspecialchars($class['CourseName']) ?>
                                </a>
                            </td>
                            <td><?= htmlspecialchars($class['VenueName'] ?? 'TBD') ?></td>
                            <td><?= htmlspecialchars($class['City'] ?? 'TBD') ?></td>
                            <td>
                                <?php 
                                $classId = $class['ClassID'];
                                if (isset($facilitators[$classId]) && count($facilitators[$classId]) > 0) {
                                    $facilNames = [];
                                    foreach ($facilitators[$classId] as $facil) {
                                        $facilNames[] = htmlspecialchars($facil['Name']);
                                    }
                                    echo implode(', ', $facilNames);
                                } else {
                                    echo 'TBD';
                                }
                                ?>
                            </td>
                            <td>
                                <span class="enrollment-number">
                                    <?= $class['Enrolled'] ?? 0 ?> / <?= $class['MaxEnroll'] ?? 'N/A' ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($class['Waitlisted'] > 0): ?>
                                    <span class="waitlist-number"><?= $class['Waitlisted'] ?></span>
                                <?php else: ?>
                                    <span class="no-waitlist">0</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <div class="no-results">
                <h3>No current or upcoming classes scheduled</h3>
                <p>There are currently no classes in progress or scheduled for future dates.</p>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>