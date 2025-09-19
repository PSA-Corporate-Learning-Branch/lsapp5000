<?php
// Include auth functions if not already included
if (!function_exists('isAuthenticated')) {
    require_once dirname(__DIR__) . '/auth.php';
}
$authUser = getCurrentUser();
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= isset($page_title) ? htmlspecialchars($page_title) . ' - PSA Corporate Learning Branch - Kepler' : 'PSA Corporate Learning Branch - Kepler' ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css" rel="stylesheet">
    <link href="/styles/style.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</head>
<body>
    <nav class="navbar navbar-expand-lg px-3 py-2 mb-0 bg-body-tertiary border-bottom">
        <div class="container-fluid px-0 px-lg-3">
            <a href="/" class="wordmark navbar-brand order-lg-first mx-1 me-lg-3">
                <span class="fw-bold">Kepler</span>
            </a>
            
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav" 
                    aria-controls="navbarNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav me-auto">
                    <li class="nav-item">
                        <a class="nav-link <?= basename($_SERVER['PHP_SELF']) === 'index.php' ? 'active' : '' ?>"
                           href="/index.php">Dashboard</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= basename($_SERVER['PHP_SELF']) === 'courses.php' ? 'active' : '' ?>"
                           href="/courses.php">Courses</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= basename($_SERVER['PHP_SELF']) === 'upcoming_classes.php' ? 'active' : '' ?>" 
                           href="/upcoming_classes.php">Classes</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= basename($_SERVER['PHP_SELF']) === 'people.php' ? 'active' : '' ?>" 
                           href="/people.php">People</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= basename($_SERVER['PHP_SELF']) === 'partners.php' ? 'active' : '' ?>" 
                           href="/partners.php">Partners</a>
                    </li>
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown" 
                           aria-expanded="false">
                            More
                        </a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="/course_request.php">Request Course</a></li>
                            <li><a class="dropdown-item" href="/course-changes/">Course Change Requests</a></li>
                        </ul>
                    </li>
                    <?php if (isSuperUser()): ?>
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"
                           aria-expanded="false">
                            Admin
                        </a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="/requested_courses.php">Course Requests</a></li>
                            <li><a class="dropdown-item" href="/course_edit.php">Add Course</a></li>
                            <li><a class="dropdown-item" href="/sync/">Sync Dashboard</a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="/import_csv_data.php">Import Data (danger)</a></li>
                            <li><a class="dropdown-item text-danger" href="/admin_wipe_database.php">🗑️ Wipe Database (DANGER)</a></li>
                            <!-- <li><a class="dropdown-item" href="/setup_fts.php">Rebuild Search Index</a></li> -->
                        </ul>
                    </li>
                    <?php endif; ?>
                </ul>

                <!-- User info in navbar -->
                <div class="navbar-text ms-auto">
                    <?php if ($authUser): ?>
                        <span class="text-body-secondary me-2">
                            <i class="bi bi-person-circle"></i>
                            <a href="/person_view.php?id=<?= $authUser['IDIR'] ?>"><?= htmlspecialchars($authUser['Name'] ?? $authUser['IDIR']) ?></a>
                            <?php if (isSuperUser()): ?>
                                <span class="badge bg-warning text-dark ms-1">Admin</span>
                            <?php endif; ?>
                        </span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </nav>