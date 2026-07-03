<?php
// Include auth functions if not already included
if (!function_exists('isAuthenticated')) {
    require_once __DIR__ . '/auth.php';
}
require_once __DIR__ . '/scheduling_gate.php';
$authUser = getCurrentUser();
$base = APP_BASE_PATH;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= isset($page_title) ? htmlspecialchars($page_title) . ' - PSA Corporate Learning Branch - Kepler' : 'PSA Corporate Learning Branch - Kepler' ?></title>
    <link rel="icon" type="image/x-icon" href="<?= $base ?>/favicon.ico">
    <script>
    /* Bootstrap 5.3 color mode: check localStorage, fall back to OS preference */
    (function() {
        var stored = localStorage.getItem('theme');
        if (stored === 'light' || stored === 'dark') {
            document.documentElement.setAttribute('data-bs-theme', stored);
        } else {
            document.documentElement.setAttribute('data-bs-theme',
                window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
        }
    })();
    </script>
    <link href="<?= $base ?>/assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="<?= $base ?>/assets/vendor/bootstrap-icons/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?= $base ?>/assets/css/basic.css?v=<?= @filemtime(__DIR__ . '/../assets/css/basic.css') ?: '0' ?>" rel="stylesheet">
    <link href="<?= $base ?>/assets/css/people-picker.css?v=<?= @filemtime(__DIR__ . '/../assets/css/people-picker.css') ?: '0' ?>" rel="stylesheet">
    <script src="<?= $base ?>/assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
    <script src="<?= $base ?>/assets/vendor/htmx/htmx.min.js"></script>
    <?php if (!empty($extraHeadScripts)) :
        foreach ($extraHeadScripts as $src) : ?>
    <script src="<?= htmlspecialchars($src) ?>"></script>
        <?php endforeach;
    endif; ?>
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
    <style>
        /* Hover effect for clickable cards (links styled as cards) */
        a.card { transition: background-color 0.15s; }
        a.card:hover { background-color: var(--bs-tertiary-bg) !important; }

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
        .skip-link:focus {
            top: 0;
        }
        /*
         * The skip-link target <main id="main-content" tabindex="-1"> is a
         * programmatic focus landing spot, not an actionable control. Suppress
         * the 2px focus ring basic.css gives every :focus-visible element so we
         * don't box the entire main content region when the skip link fires.
         * (Higher specificity than the bare :focus-visible rule, so it wins.)
         */
        #main-content:focus {
            outline: none;
        }
        /*
         * Non-button WCAG AA contrast overrides. Button colours are owned
         * by the comprehensive table in assets/css/basic.css — keep button
         * tweaks out of this block so per-state CSS variables aren't
         * outranked by direct `color:` declarations on hover.
         */
        [data-bs-theme="light"], html:not([data-bs-theme]) {
            --bs-link-color-rgb: 10, 88, 202;
            --bs-code-color: #ab296a;
            --bs-warning-text-emphasis: #664d03;
            --bs-info-text-emphasis: #055160;
        }

        /* Force tooltips to use a dark background in both color modes for legibility */
        .tooltip-inner { background-color: #1a1a2e; color: #f8f9fa; }
        .tooltip .tooltip-arrow::before { border-top-color: #1a1a2e; }
        .bs-tooltip-bottom .tooltip-arrow::before { border-bottom-color: #1a1a2e; }
        .bs-tooltip-start .tooltip-arrow::before { border-left-color: #1a1a2e; }
        .bs-tooltip-end .tooltip-arrow::before { border-right-color: #1a1a2e; }
    </style>
</head>
<body>
    <a href="#main-content" class="skip-link">Skip to main content</a>
    <nav class="navbar navbar-expand-lg px-3 py-2 mb-0 bg-body-tertiary border-bottom" aria-label="Main navigation">
        <div class="container-fluid px-0 px-lg-3">
            <a href="<?= $base ?>/" class="wordmark navbar-brand order-lg-first mx-1 me-lg-3">
                <!-- <span class="fw-bold">Kepler</span><span class="wordmark-lms">LMS</span> -->
                <span class="fw-bold">LSApp</span><span class="wordmark-lms">5K</span>
            </a>

            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav"
                    aria-controls="navbarNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>

            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav me-auto">
                    <li class="nav-item">
                        <?php $isDashboard = basename($_SERVER['PHP_SELF']) === 'index.php' && dirname($_SERVER['PHP_SELF']) === $base; ?>
                        <a class="nav-link <?= $isDashboard ? 'active' : '' ?>"
                           <?= $isDashboard ? 'aria-current="page"' : '' ?>
                           href="<?= $base ?>/index.php">Dashboard</a>
                    </li>
                    <?php $isClasses = basename($_SERVER['PHP_SELF']) === 'classes.php';
                    $isScheduling = str_contains($_SERVER['PHP_SELF'] ?? '', '/scheduling/'); ?>
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle <?= ($isClasses || $isScheduling) ? 'active' : '' ?>"
                           href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                            Classes
                        </a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="<?= $base ?>/classes.php?tab=upcoming">Upcoming</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/classes.php?tab=past">Past</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/classes.php?tab=calendar">Calendar</a></li>
                            <?php if (schedulingVisibleToCurrentUser()) : ?>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/scheduling/<?= isAdmin() ? '' : 'my-schedule.php' ?>">Scheduling</a></li>
                            <?php endif; ?>
                        </ul>
                    </li>
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"
                           aria-expanded="false">
                            Courses
                        </a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="<?= $base ?>/courses.php">Catalog</a></li>
                            <?php if (isAdmin()) : ?>
                            <li><a class="dropdown-item" href="<?= $base ?>/catalog-manager.php">Catalog Manager</a></li>
                            <?php endif; ?>
                            <li><a class="dropdown-item" href="<?= $base ?>/surveys/">Surveys</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/course_roles.php">Course Team Roles</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/course-changes/">Change Requests</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/course-changes/guidance.php">Change Request Guidance</a></li>
                        </ul>
                    </li>
                    <?php
                    $pendingAccessCount = 0;
                    try {
                        $pendingAccessCount = (int)$db->query("SELECT COUNT(*) FROM access_requests WHERE status = 'Pending'")->fetchColumn();
                    } catch (PDOException $e) {
                        // Table may not exist yet
                    }
                    ?>
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"
                           aria-expanded="false">
                            Colleagues
                            <?php if ($pendingAccessCount > 0) : ?>
                                <span class="badge bg-warning text-dark"><?= $pendingAccessCount ?></span>
                            <?php endif; ?>
                        </a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="<?= $base ?>/people.php">All People
                                <?php if ($pendingAccessCount > 0) : ?>
                                    <span class="badge bg-warning text-dark"><?= $pendingAccessCount ?> pending</span>
                                <?php endif; ?>
                            </a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/teams.php">CLB Teams</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/partners/">Corporate Partners</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/partners-development/">Development Partners</a></li>
                            <!-- <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/timeoff/">Leave Calendar</a></li> -->
                        </ul>
                    </li>
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"
                           aria-expanded="false">
                            More
                        </a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="<?= $base ?>/documentation/">Documentation</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/content-inventory/">Content Inventory</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/function-map.php">Functions</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/newsletters/">Emailer</a></li>
                            <?php if (function_exists('canViewPageFeedback') && canViewPageFeedback()) : ?>
                            <li><a class="dropdown-item" href="<?= $base ?>/feedback/">Page Feedback</a></li>
                            <?php endif; ?>
                            <li><a class="dropdown-item" href="<?= RESOURCE_REVIEW_BASE_PATH ?>/">Resource Reviews</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/taxonomy.php">Taxonomy</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/taxonomy.php?tab=completion_models">Completion Models</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/venues.php">Venues</a></li>
                        </ul>
                    </li>
                    <?php if (isAdmin()) : ?>
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"
                           aria-expanded="false">
                            Admin
                        </a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="<?= $base ?>/admin.php">LST Dashboard</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/teams_admin.php">Manage Teams</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/course_team_roles_admin.php">Course Team Roles</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/sync/">Synchronize</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/open-access-code-manager.php">Open Access Code Manager</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/audit/">Audit Log</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/links/">Link Manager</a></li>
                            <?php if (isSuperUser()) : ?>
                            <li><hr class="dropdown-divider"></li>
                            <li><h6 class="dropdown-header">Super</h6></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/queries/">Saved Queries</a></li>
                            <li><a class="dropdown-item" href="<?= $base ?>/settings/">Settings</a></li>
                            <?php endif; ?>
                        </ul>
                    </li>
                    <?php endif; ?>
                    <li class="nav-item">
                        <a class="nav-link" href="<?= $base ?>/search.php">
                            <i class="bi bi-search me-1" aria-hidden="true"></i>Search
                        </a>
                    </li>
                </ul>

                <!-- User area -->
                <ul class="navbar-nav ms-auto align-items-center gap-3">
                    <?php if ($authUser) : ?>
                    <li class="nav-item">
                        <a class="nav-link py-0" href="<?= $base ?>/person.php?id=<?= urlencode($authUser['idir']) ?>">
                            <?php if (!empty($authUser['profile_image'])) : ?>
                                <img src="<?= $base ?>/profile-image.php?id=<?= urlencode($authUser['idir']) ?>"
                                     alt="" class="rounded-circle me-1" width="24" height="24"
                                     style="object-fit: cover; vertical-align: text-bottom;">
                            <?php else : ?>
                                <?= profilePlaceholder(displayName($authUser), 24) ?>
                            <?php endif; ?>
                            <?= htmlspecialchars(displayName($authUser)) ?>
                            <?php if (isSuperUser()) : ?>
                                <span class="badge bg-secondary-subtle text-body-emphasis">Super</span>
                            <?php elseif (isAdmin()) : ?>
                                <span class="badge bg-secondary-subtle text-body-emphasis">Admin</span>
                            <?php endif; ?>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="btn btn-sm btn-primary" href="<?= $base ?>/requests.php" aria-label="Service requests"><i class="bi bi-plus-circle me-1" aria-hidden="true"></i>Requests</a>
                    </li>
                    <?php endif; ?>
                    <!-- Color mode switcher -->
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle py-0" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Toggle color mode" id="theme-toggle">
                            <i class="bi bi-circle-half" aria-hidden="true"></i>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><button class="dropdown-item" type="button" data-theme-value="light"><i class="bi bi-sun me-2" aria-hidden="true"></i>Light</button></li>
                            <li><button class="dropdown-item" type="button" data-theme-value="dark"><i class="bi bi-moon-stars me-2" aria-hidden="true"></i>Dark</button></li>
                            <li><button class="dropdown-item" type="button" data-theme-value="auto"><i class="bi bi-circle-half me-2" aria-hidden="true"></i>Auto</button></li>
                        </ul>
                    </li>
                </ul>
            </div>
        </div>
    </nav>
    <script>
    (function() {
        var icons = { light: 'bi-sun', dark: 'bi-moon-stars', auto: 'bi-circle-half' };
        var toggle = document.getElementById('theme-toggle');
        if (!toggle) return;
        var icon = toggle.querySelector('i');

        function applyTheme(mode) {
            if (mode === 'auto') {
                var resolved = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
                document.documentElement.setAttribute('data-bs-theme', resolved);
                localStorage.removeItem('theme');
            } else {
                document.documentElement.setAttribute('data-bs-theme', mode);
                localStorage.setItem('theme', mode);
            }
            icon.className = 'bi ' + (icons[mode] || icons.auto);
            toggle.parentNode.querySelectorAll('.dropdown-item').forEach(function(item) {
                item.classList.toggle('active', item.getAttribute('data-theme-value') === mode);
            });
        }

        // Set initial icon based on current state
        var stored = localStorage.getItem('theme');
        var current = stored || 'auto';
        icon.className = 'bi ' + (icons[current] || icons.auto);

        // Mark active item and handle clicks
        toggle.closest('.dropdown').querySelectorAll('[data-theme-value]').forEach(function(btn) {
            btn.classList.toggle('active', btn.getAttribute('data-theme-value') === current);
            btn.addEventListener('click', function() {
                applyTheme(this.getAttribute('data-theme-value'));
            });
        });

        // Listen for OS theme changes when in auto mode
        window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function() {
            if (!localStorage.getItem('theme')) {
                document.documentElement.setAttribute('data-bs-theme', this.matches ? 'dark' : 'light');
            }
        });
    })();
    </script>
    <?php /* TEST-SITE data-reset notice — TEMPORARY; remove before go-live (delete this line + includes/test_site_banner.php) */ include __DIR__ . '/test_site_banner.php'; ?>
    <main id="main-content" tabindex="-1">
