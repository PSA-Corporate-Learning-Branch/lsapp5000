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
    <link href="/lsapp/styles/style.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // CSRF token helper for AJAX requests
        window.csrfToken = '<?= generateCSRFToken() ?>';

        // Helper function to include CSRF token in fetch requests
        window.fetchWithCSRF = function(url, options = {}) {
            options.method = options.method || 'POST';

            if (options.method !== 'GET') {
                // Add CSRF token to body
                if (options.body instanceof FormData) {
                    options.body.append('csrf_token', window.csrfToken);
                } else if (typeof options.body === 'string') {
                    // URL-encoded string
                    options.body += '&csrf_token=' + encodeURIComponent(window.csrfToken);
                } else if (options.body && typeof options.body === 'object') {
                    // JSON object
                    options.body.csrf_token = window.csrfToken;
                    options.body = JSON.stringify(options.body);
                    options.headers = options.headers || {};
                    options.headers['Content-Type'] = 'application/json';
                }
            }

            return fetch(url, options);
        };
    </script>
</head>
<body>
    <nav class="navbar navbar-expand-lg px-3 py-2 mb-0 bg-body-tertiary border-bottom">
        <div class="container-fluid px-0 px-lg-3">
            <a href="/lsapp/" class="wordmark navbar-brand order-lg-first mx-1 me-lg-3">
                <span class="fw-bold">Cunitz</span>
            </a>
            
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav" 
                    aria-controls="navbarNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav me-auto">
                    <li class="nav-item">
                        <a class="nav-link <?= basename($_SERVER['PHP_SELF']) === 'index.php' ? 'active' : '' ?>"
                           href="/lsapp/index.php">Dashboard</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= basename($_SERVER['PHP_SELF']) === 'courses.php' ? 'active' : '' ?>"
                           href="/lsapp/courses.php">Courses</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= basename($_SERVER['PHP_SELF']) === 'upcoming_classes.php' ? 'active' : '' ?>"
                           href="/lsapp/upcoming_classes.php">Classes</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= basename($_SERVER['PHP_SELF']) === 'people.php' ? 'active' : '' ?>"
                           href="/lsapp/people.php">People</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= basename($_SERVER['PHP_SELF']) === 'partners.php' ? 'active' : '' ?>"
                           href="/lsapp/partners.php">Partners</a>
                    </li>
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"
                           aria-expanded="false">
                            More
                        </a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="/lsapp/course_request.php">Request Course</a></li>
                            <li><a class="dropdown-item" href="/lsapp/course-changes/">Course Change Requests</a></li>
                        </ul>
                    </li>
                    <?php if (isSuperUser()): ?>
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"
                           aria-expanded="false">
                            Admin
                        </a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="/lsapp/requested_courses.php">Course Requests</a></li>
                            <li><a class="dropdown-item" href="/lsapp/course_edit.php">Add Course</a></li>
                            <li><a class="dropdown-item" href="/lsapp/sync/">Sync Dashboard</a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="/lsapp/import_csv_data.php">Import Data (danger)</a></li>
                            <li><a class="dropdown-item text-danger" href="/lsapp/admin_wipe_database.php">🗑️ Wipe Database (DANGER)</a></li>
                            <!-- <li><a class="dropdown-item" href="/lsapp/setup_fts.php">Rebuild Search Index</a></li> -->
                        </ul>
                    </li>
                    <?php endif; ?>
                </ul>

                <!-- User info in navbar -->
                <div class="navbar-text ms-auto">
                    <?php if ($authUser): ?>
                        <span class="text-body-secondary me-2">
                            <i class="bi bi-person-circle"></i>
                            <a href="/lsapp/person_view.php?id=<?= $authUser['IDIR'] ?>"><?= htmlspecialchars($authUser['Name'] ?? $authUser['IDIR']) ?></a>
                            <?php if (isSuperUser()): ?>
                                <span class="badge bg-warning text-dark ms-1">Admin</span>
                            <?php endif; ?>
                        </span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </nav>