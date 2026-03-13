<?php
$hubBase = LEARNINGHUB_BASE_PATH;
$currentUser = hubGetCurrentUser();
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="auto">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= isset($page_title) ? htmlspecialchars($page_title) . ' - LearningHUB' : 'LearningHUB Partner Management' ?></title>
    <link href="<?= APP_BASE_PATH ?>/assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="<?= APP_BASE_PATH ?>/assets/vendor/bootstrap-icons/font/bootstrap-icons.css" rel="stylesheet">
    <script src="<?= APP_BASE_PATH ?>/assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
    <script>
        // Auto-detect and apply color scheme
        (function() {
            const saved = localStorage.getItem('theme');
            if (saved && saved !== 'auto') {
                document.documentElement.setAttribute('data-bs-theme', saved);
            } else if (window.matchMedia('(prefers-color-scheme: dark)').matches) {
                document.documentElement.setAttribute('data-bs-theme', 'dark');
            } else {
                document.documentElement.setAttribute('data-bs-theme', 'light');
            }
        })();
    </script>
    <style>
        .skip-link {
            position: absolute;
            top: -100%;
            left: 0;
            z-index: 9999;
            padding: 0.5rem 1rem;
            background: var(--bs-primary);
            color: #fff;
            text-decoration: none;
        }
        .skip-link:focus { top: 0; }
        [data-bs-theme="dark"] .btn-outline-primary { color: #6ea8fe; border-color: #6ea8fe; }
        [data-bs-theme="dark"] .btn-outline-secondary { color: #a7acb1; border-color: #a7acb1; }
        [data-bs-theme="dark"] .btn-outline-success { color: #75b798; border-color: #75b798; }
        [data-bs-theme="dark"] .btn-outline-danger { color: #ea868f; border-color: #ea868f; }
        [data-bs-theme="dark"] .btn-outline-warning { color: #ffda6a; border-color: #ffda6a; }
        [data-bs-theme="dark"] .btn-outline-info { color: #6edff6; border-color: #6edff6; }
    </style>
</head>
<body>
    <a href="#main-content" class="skip-link">Skip to main content</a>
    <nav class="navbar navbar-expand-lg px-3 py-2 mb-0 bg-body-tertiary border-bottom" aria-label="Main navigation">
        <div class="container-fluid px-0 px-lg-3">
            <a href="<?= $hubBase ?>/" class="navbar-brand order-lg-first mx-1 me-lg-3">
                <span class="fw-bold">Learning<span class="text-warning">HUB</span></span>
                <small class="text-body-secondary ms-2">Partner Portal</small>
            </a>

            <?php if ($currentUser) : ?>
            <div class="navbar-text ms-auto">
                <span class="text-body-secondary">
                    <i class="bi bi-person-circle"></i>
                    <?= htmlspecialchars($currentUser) ?>
                    <?php if (hubIsAdmin()) : ?>
                        <span class="badge bg-warning text-dark ms-1">Admin</span>
                    <?php endif; ?>
                </span>
            </div>
            <?php endif; ?>
        </div>
    </nav>
    <main id="main-content">
