<?php
require_once __DIR__ . '/../includes/auth.php';
requireAuth(true);
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="auto">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Minimal Color Test</title>
    <link href="/assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
</head>
<body>
    <div class="container mt-4">
        <h1>Minimal Bootstrap Auto Color Mode Test</h1>
        <p>This should automatically respect your system's color preference.</p>
        
        <div class="card">
            <div class="card-body">
                <h5 class="card-title">Test Card</h5>
                <p class="card-text">If your system is set to dark mode, this should appear dark.</p>
                <button class="btn btn-primary">Primary Button</button>
            </div>
        </div>
        
        <div class="mt-3">
            <p><strong>Current computed styles:</strong></p>
            <div id="debug-info"></div>
        </div>
    </div>
    
    <script>
        // Debug info to see what's happening
        document.addEventListener('DOMContentLoaded', function() {
            const html = document.documentElement;
            const body = document.body;
            const computedStyle = getComputedStyle(body);
            
            const debugInfo = document.getElementById('debug-info');
            debugInfo.innerHTML = `
                <small>
                    HTML data-bs-theme: ${html.getAttribute('data-bs-theme')}<br>
                    Body background: ${computedStyle.backgroundColor}<br>
                    Body color: ${computedStyle.color}<br>
                    System prefers dark: ${window.matchMedia('(prefers-color-scheme: dark)').matches}<br>
                    Bootstrap variables loaded: ${getComputedStyle(html).getPropertyValue('--bs-blue') ? 'Yes' : 'No'}
                </small>
            `;
        });
    </script>
</body>
</html>
