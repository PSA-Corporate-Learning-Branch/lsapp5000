<?php
$reviewBase = RESOURCE_REVIEW_BASE_PATH;
$currentUser = reviewGetCurrentUser();
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="auto">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= isset($page_title) ? htmlspecialchars($page_title) . ' - Resource Review' : 'Learning Resource Review' ?></title>
    <link rel="icon" type="image/x-icon" href="<?= APP_BASE_PATH ?>/favicon.ico">
    <link href="<?= APP_BASE_PATH ?>/assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="<?= APP_BASE_PATH ?>/assets/vendor/bootstrap-icons/font/bootstrap-icons.css" rel="stylesheet">
    <!-- Must load AFTER Bootstrap: basic.css wins on source order at equal
         specificity. This sub-app was previously missing it entirely, so it
         shipped every Bootstrap button/focus contrast failure that the main app
         had already patched — .btn-outline-danger at 3.4:1 on the dark body was
         the one an audited page happened to expose. (#389) -->
    <link href="<?= APP_BASE_PATH ?>/assets/css/basic.css" rel="stylesheet">
    <script src="<?= APP_BASE_PATH ?>/assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
    <script>
        (function() {
            var saved = localStorage.getItem('theme');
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
    </style>
</head>
<body>
    <a href="#main-content" class="skip-link">Skip to main content</a>
    <nav class="navbar navbar-expand-lg px-3 py-2 mb-0 bg-body-tertiary border-bottom" aria-label="Main navigation">
        <div class="container-fluid px-0 px-lg-3">
            <a href="<?= $reviewBase ?>/" class="navbar-brand order-lg-first mx-1 me-lg-3">
                <span class="fw-bold">Resource Review</span>
            </a>

            <ul class="navbar-nav me-auto">
                <li class="nav-item">
                    <a class="nav-link" href="<?= $reviewBase ?>/">Dashboard</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="<?= $reviewBase ?>/create.php">New Review</a>
                </li>
            </ul>

            <?php if ($currentUser) : ?>
            <div class="navbar-text ms-auto">
                <span class="text-body-secondary">
                    <i class="bi bi-person-circle"></i>
                    <?= htmlspecialchars($currentUser) ?>
                    <?php if (reviewIsAdmin()) : ?>
                        <span class="badge bg-warning text-dark ms-1">Admin</span>
                    <?php endif; ?>
                </span>
                <a href="<?= APP_BASE_PATH ?>/" class="btn btn-outline-secondary btn-sm ms-2">LSApp</a>
            </div>
            <?php endif; ?>
        </div>
    </nav>
    <main id="main-content">
