<!DOCTYPE html>
<!-- Starter landing page scaffolded by LSApp. Replace it with your course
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

        <h2>About this course</h2>
        <p>This is a <strong>self-paced</strong> course: learners work through the
            content at their own pace and self-certify completion. This repository
            holds the course&rsquo;s source content and deploys from the
            <code>main</code> branch.</p>

        <div class="note">
            <p>This is a starter page. Replace it with your course content, add your
                HTML/CSS and media alongside it, then commit to <code>main</code> —
                every push is auditable and runs an automated accessibility check.</p>
        </div>
    </main>
    <footer class="site-footer">
        Scaffolded by LSApp on {{DATE}}.
    </footer>
</body>
</html>
