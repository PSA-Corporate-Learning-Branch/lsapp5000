<!DOCTYPE html>
<!-- Starter landing page scaffolded by LSApp. Replace it with your public
     content; keep it accessible (the Lighthouse workflow checks every push). -->
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="{{COURSE_DESCRIPTION}}">
    <title>{{COURSE_NAME}}</title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
    <header class="site-header">
        <div class="wrap">
            <h1>{{COURSE_NAME}}</h1>
        </div>
    </header>
    <main>
        <p>{{COURSE_DESCRIPTION}}</p>

        <ul class="meta">
            <li><span class="label">Completion model</span> <span>{{COMPLETION_MODEL}}</span></li>
            <li><span class="label">Delivery method</span> <span>{{DELIVERY_METHOD}}</span></li>
            <li><span class="label">Course ID</span> <code>{{COURSE_ID}}</code></li>
        </ul>

        <h2>About this resource</h2>
        <p>This is <strong>public reference content</strong>: no sign-in, no
            enrollment, and no completion tracking. Use it for job aids, reference
            material, and documentation that should be freely available. This
            repository holds the source content and deploys from <code>main</code> to
            the public site.</p>

        <div class="note">
            <p>This is a starter page. Replace it with your reference content — public
                content especially should be accessible to everyone — then commit to
                <code>main</code>, which runs an automated accessibility check.</p>
        </div>
    </main>
    <footer class="site-footer">
        Scaffolded by LSApp on {{DATE}}.
    </footer>
</body>
</html>
