<?php
require_once __DIR__ . '/../includes/auth.php';
requireAuth(true);
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="auto">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Color Mode Test - LSApp</title>
    <link href="/assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <style>
        /* Debugging - force dark mode to test */
        html[data-bs-theme="auto"] {
            color-scheme: light dark;
        }
        
        @media (prefers-color-scheme: dark) {
            html[data-bs-theme="auto"] {
                --bs-body-color: #adb5bd;
                --bs-body-bg: #212529;
                --bs-emphasis-color: #fff;
                --bs-secondary-color: rgba(255, 255, 255, 0.75);
                --bs-tertiary-color: rgba(255, 255, 255, 0.5);
                --bs-body-secondary: rgba(255, 255, 255, 0.75);
                --bs-body-tertiary: rgba(255, 255, 255, 0.5);
                --bs-link-color: #6ea8fe;
                --bs-link-hover-color: #8bb9fe;
                --bs-border-color: #495057;
                --bs-border-color-translucent: rgba(255, 255, 255, 0.175);
            }
        }
    </style>
</head>
<body>
    <div class="container-fluid p-4">
        <h1>Color Mode Test</h1>
        <p>This page should automatically switch between light and dark mode based on your system preference.</p>
        
        <div class="alert alert-info">
            <strong>Current Theme Detection:</strong>
            <script>
                // Simple detection script
                const theme = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
                document.write('System prefers: ' + theme);
            </script>
        </div>
        
        <div class="card bg-body-tertiary-subtle">
            <div class="card-body">
                <h5 class="card-title">Test Card</h5>
                <p class="card-text">This card should have appropriate colors for your system theme.</p>
            </div>
        </div>
        
        <div class="mt-3">
            <button class="btn btn-primary">Primary Button</button>
            <button class="btn btn-secondary">Secondary Button</button>
            <button class="btn btn-outline-primary">Outline Button</button>
        </div>
        
        <div class="mt-3">
            <a href="upcoming_classes.php">← Back to Upcoming Classes</a>
        </div>
    </div>
</body>
</html>
