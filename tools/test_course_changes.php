<?php
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../course-changes/includes/widget.php';

requireAuth(true);

// Test course ID from our logged changes
$testCourseId = '20210520142849';

// Get course details
$stmt = $db->prepare("SELECT course_name FROM _courses WHERE course_id = ?");
$stmt->execute([$testCourseId]);
$course = $stmt->fetch();
?>

<!DOCTYPE html>
<html lang="en" data-bs-theme="auto">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Course Changes Widget Test</title>
    <link href="/assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="/assets/vendor/bootstrap-icons/font/bootstrap-icons.css" rel="stylesheet">
</head>
<body>
    <div class="container mt-4">
        <h1>Course Changes Widget Test</h1>

        <div class="row">
            <div class="col-8">
                <h2><?= htmlspecialchars($course['course_name']) ?></h2>
                <p class="text-muted">Course ID: <?= htmlspecialchars($testCourseId) ?></p>
                <p>This is a test page showing how the course changes widget can be integrated into course detail pages.</p>
            </div>
            <div class="col-4">
                <?php renderCourseChangesWidget($db, $testCourseId); ?>
            </div>
        </div>
    </div>
</body>
</html>
