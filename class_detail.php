<?php
require_once 'db_connection.php';

$classId = $_GET['id'] ?? 0;

if (!$classId) {
    header('Location: upcoming_classes.php');
    exit;
}

// Get class details
$classStmt = $db->prepare("
    SELECT 
        cl.*,
        c.CourseName,
        c.CourseShort,
        c.CourseDescription,
        c.Prerequisites,
        c.ClassDays,
        c.StartTime as CourseStartTime,
        c.EndTime as CourseEndTime,
        v.VenueName,
        v.ContactName,
        v.BusinessPhone,
        v.Address,
        v.City,
        v.StateProvince,
        v.ZIPPostal,
        v.email as VenueEmail
    FROM classes cl
    JOIN courses c ON cl.CourseID = c.CourseID
    LEFT JOIN venues v ON cl.VenueID = v.VenueID
    WHERE cl.ClassID = :id
");
$classStmt->execute([':id' => $classId]);
$class = $classStmt->fetch();

if (!$class) {
    header('Location: upcoming_classes.php');
    exit;
}

// Get facilitators for this class
$facilStmt = $db->prepare("
    SELECT 
        p.Name,
        p.Email,
        p.Phone,
        p.Title,
        cp.Role
    FROM courses_people cp
    JOIN people p ON cp.IDIR = p.IDIR
    WHERE cp.CourseID = :courseId
    AND cp.Role IN ('Facilitator', 'Instructor', 'Lead')
    ORDER BY cp.Role, p.Name
");
$facilStmt->execute([':courseId' => $class['CourseID']]);
$facilitators = $facilStmt->fetchAll();

// Get class changes/notes
$changesStmt = $db->prepare("
    SELECT *
    FROM classes_changes
    WHERE ClassID = :classId
    ORDER BY DateRequested DESC
");
$changesStmt->execute([':classId' => $classId]);
$changes = $changesStmt->fetchAll();

$notesStmt = $db->prepare("
    SELECT *
    FROM classes_notes
    WHERE ClassID = :classId
    ORDER BY Date DESC
");
$notesStmt->execute([':classId' => $classId]);
$notes = $notesStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Class Details - <?= htmlspecialchars($class['CourseName']) ?></title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
    <div class="container">
        <div class="breadcrumb">
            <a href="upcoming_classes.php">← Back to Classes Dashboard</a> | 
            <a href="course_view.php?id=<?= $class['CourseID'] ?>">View Course Details</a>
        </div>
        
        <h1>Class Details</h1>
        
        <div class="class-header">
            <h2><?= htmlspecialchars($class['CourseName']) ?></h2>
            <span class="status-badge status-<?= strtolower($class['Status'] ?? '') ?>">
                <?= htmlspecialchars($class['Status'] ?? 'N/A') ?>
            </span>
        </div>
        
        <div class="class-details">
            <div class="detail-section">
                <h3>Class Information</h3>
                <table class="detail-table">
                    <tr>
                        <th>Class ID:</th>
                        <td><?= $class['ClassID'] ?></td>
                    </tr>
                    <tr>
                        <th>Item Code:</th>
                        <td><?= htmlspecialchars($class['ItemCode'] ?? 'N/A') ?></td>
                    </tr>
                    <tr>
                        <th>Start Date:</th>
                        <td><?= $class['StartDate'] ? date('F j, Y', strtotime($class['StartDate'])) : 'TBD' ?></td>
                    </tr>
                    <tr>
                        <th>End Date:</th>
                        <td><?= $class['EndDate'] ? date('F j, Y', strtotime($class['EndDate'])) : 'TBD' ?></td>
                    </tr>
                    <tr>
                        <th>Times:</th>
                        <td><?= htmlspecialchars($class['Times'] ?? ($class['StartTime'] . ' - ' . $class['EndTime'])) ?></td>
                    </tr>
                    <tr>
                        <th>Duration:</th>
                        <td><?= htmlspecialchars($class['CourseDays'] ?? $class['ClassDays'] ?? 'N/A') ?> days</td>
                    </tr>
                    <tr>
                        <th>Delivery Method:</th>
                        <td><?= htmlspecialchars($class['DeliveryMethod'] ?? 'N/A') ?></td>
                    </tr>
                    <?php if ($class['WebinarLink']): ?>
                    <tr>
                        <th>Webinar Link:</th>
                        <td><a href="<?= htmlspecialchars($class['WebinarLink']) ?>" target="_blank" class="webinar-link">Join Webinar</a></td>
                    </tr>
                    <?php endif; ?>
                </table>
            </div>
            
            <div class="detail-section">
                <h3>Enrollment</h3>
                <table class="detail-table">
                    <tr>
                        <th>Enrolled:</th>
                        <td><strong><?= $class['Enrolled'] ?? 0 ?></strong> / <?= $class['MaxEnroll'] ?? 'N/A' ?> maximum</td>
                    </tr>
                    <tr>
                        <th>Minimum Enrollment:</th>
                        <td><?= $class['MinEnroll'] ?? 'N/A' ?></td>
                    </tr>
                    <tr>
                        <th>Reserved Seats:</th>
                        <td><?= $class['ReservedSeats'] ?? 0 ?></td>
                    </tr>
                    <tr>
                        <th>Pending Approval:</th>
                        <td><?= $class['PendingApproval'] ?? 0 ?></td>
                    </tr>
                    <tr>
                        <th>Waitlisted:</th>
                        <td>
                            <?php if ($class['Waitlisted'] > 0): ?>
                                <span class="waitlist-number"><?= $class['Waitlisted'] ?></span>
                            <?php else: ?>
                                0
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th>Dropped:</th>
                        <td><?= $class['Dropped'] ?? 0 ?></td>
                    </tr>
                </table>
            </div>
            
            <?php if ($class['VenueName']): ?>
            <div class="detail-section">
                <h3>Venue Information</h3>
                <table class="detail-table">
                    <tr>
                        <th>Venue:</th>
                        <td><?= htmlspecialchars($class['VenueName']) ?></td>
                    </tr>
                    <tr>
                        <th>Address:</th>
                        <td>
                            <?= htmlspecialchars($class['Address'] ?? '') ?><br>
                            <?= htmlspecialchars($class['City'] ?? '') ?>, <?= htmlspecialchars($class['StateProvince'] ?? '') ?> <?= htmlspecialchars($class['ZIPPostal'] ?? '') ?>
                        </td>
                    </tr>
                    <?php if ($class['ContactName']): ?>
                    <tr>
                        <th>Contact:</th>
                        <td>
                            <?= htmlspecialchars($class['ContactName']) ?>
                            <?php if ($class['BusinessPhone']): ?>
                                <br>Phone: <?= htmlspecialchars($class['BusinessPhone']) ?>
                            <?php endif; ?>
                            <?php if ($class['VenueEmail']): ?>
                                <br>Email: <a href="mailto:<?= htmlspecialchars($class['VenueEmail']) ?>"><?= htmlspecialchars($class['VenueEmail']) ?></a>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endif; ?>
                </table>
            </div>
            <?php endif; ?>
            
            <?php if (count($facilitators) > 0): ?>
            <div class="detail-section">
                <h3>Facilitators</h3>
                <table class="detail-table">
                    <?php foreach ($facilitators as $facilitator): ?>
                    <tr>
                        <th><?= htmlspecialchars($facilitator['Role']) ?>:</th>
                        <td>
                            <?= htmlspecialchars($facilitator['Name']) ?>
                            <?php if ($facilitator['Title']): ?>
                                <span class="subtitle">(<?= htmlspecialchars($facilitator['Title']) ?>)</span>
                            <?php endif; ?>
                            <?php if ($facilitator['Email']): ?>
                                <br><a href="mailto:<?= htmlspecialchars($facilitator['Email']) ?>"><?= htmlspecialchars($facilitator['Email']) ?></a>
                            <?php endif; ?>
                            <?php if ($facilitator['Phone']): ?>
                                <br>Phone: <?= htmlspecialchars($facilitator['Phone']) ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </table>
            </div>
            <?php endif; ?>
            
            <?php if ($class['RequestNotes']): ?>
            <div class="detail-section">
                <h3>Request Notes</h3>
                <p><?= nl2br(htmlspecialchars($class['RequestNotes'])) ?></p>
            </div>
            <?php endif; ?>
            
            <?php if (count($changes) > 0): ?>
            <div class="detail-section">
                <h3>Recent Changes</h3>
                <table class="detail-table">
                    <?php foreach (array_slice($changes, 0, 5) as $change): ?>
                    <tr>
                        <th><?= $change['DateRequested'] ? date('M j, Y', strtotime($change['DateRequested'])) : 'N/A' ?>:</th>
                        <td>
                            <strong><?= htmlspecialchars($change['RequestType'] ?? 'Change') ?></strong><br>
                            <?= htmlspecialchars($change['Request'] ?? '') ?>
                            <?php if ($change['Response']): ?>
                                <br><em>Response: <?= htmlspecialchars($change['Response']) ?></em>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </table>
            </div>
            <?php endif; ?>
            
            <?php if (count($notes) > 0): ?>
            <div class="detail-section">
                <h3>Notes</h3>
                <table class="detail-table">
                    <?php foreach (array_slice($notes, 0, 5) as $note): ?>
                    <tr>
                        <th><?= $note['Date'] ? date('M j, Y', strtotime($note['Date'])) : 'N/A' ?>:</th>
                        <td>
                            <?= nl2br(htmlspecialchars($note['Note'] ?? '')) ?>
                            <?php if ($note['NotedBy']): ?>
                                <br><small>— <?= htmlspecialchars($note['NotedBy']) ?></small>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>