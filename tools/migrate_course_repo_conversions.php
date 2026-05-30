<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create the course_repo_conversion_jobs queue table and register
 * the 'course_repo_conversion' scheduled task.
 *
 * Run once:  php tools/migrate_course_repo_conversions.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// scheduled_tasks and email_templates carry audit triggers that call these
// functions; register them so the seed INSERTs below don't fail.
$db->sqliteCreateFunction('audit_actor', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
    if ($oldJson === null || $newJson === null) {
        return null;
    }
    $old = json_decode($oldJson, true) ?? [];
    $new = json_decode($newJson, true) ?? [];
    $diff = [];
    foreach ($old as $key => $val) {
        if ((string)($val ?? '') !== (string)($new[$key] ?? null)) {
            $diff[$key] = ['old' => $val, 'new' => $new[$key] ?? null];
        }
    }
    foreach ($new as $key => $val) {
        if (!array_key_exists($key, $old)) {
            $diff[$key] = ['old' => null, 'new' => $val];
        }
    }
    return $diff ? json_encode($diff) : null;
}, 2);

echo "Creating course_repo_conversion_jobs table...\n";
$db->exec("
    CREATE TABLE IF NOT EXISTS course_repo_conversion_jobs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        course_id TEXT NOT NULL,
        repo_name TEXT NOT NULL,
        description TEXT,
        status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending', 'running', 'done', 'error')),
        message TEXT,
        repo_url TEXT,
        requested_by TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        started_at TEXT,
        finished_at TEXT
    )
");
$db->exec("CREATE INDEX IF NOT EXISTS idx_course_repo_conversion_jobs_status ON course_repo_conversion_jobs(status)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_course_repo_conversion_jobs_course ON course_repo_conversion_jobs(course_id)");

echo "Registering 'course_repo_conversion' scheduled task...\n";
$stmt = $db->prepare("
    INSERT OR IGNORE INTO scheduled_tasks (key, label, command, schedule, platform, sort_order)
    VALUES (?, ?, ?, ?, ?, ?)
");
$stmt->execute([
    'course_repo_conversion',
    'Course Repo Conversion',
    'tools/process_course_repo_conversions.php',
    '* * * * *',
    'any',
    20,
]);

echo "Seeding conversion notification email templates...\n";
$tpl = $db->prepare("
    INSERT OR IGNORE INTO email_templates (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email)
    VALUES (?, ?, ?, ?, ?, ?, ?, 'submitter', 'Corporate.Learning.NoReply@gov.bc.ca')
");
$tpl->execute([
    'course-repo-converted', 'course.repo.converted', 'Course Repo Conversion — Complete',
    'Notifies the person who requested a folder→repo conversion that the repository is ready.',
    'Your course repository “{{repo_name}}” is ready',
    '<h2>Your course repository is ready</h2><p>The content folder for <strong>{{course_name}}</strong> has been packaged into a new GitHub repository.</p><p><strong>Repository:</strong> <a href="{{repo_url}}">{{repo_url}}</a></p><p>The course is now linked to it — you can publish it as a course site from the course page.</p><p><a href="{{course_url}}">Open the course</a></p>',
    "Your course repository is ready\n\nThe content folder for {{course_name}} has been packaged into a new GitHub repository.\n\nRepository: {{repo_url}}\n\nThe course is now linked to it — you can publish it as a course site from the course page.\n\nOpen the course: {{course_url}}",
]);
$tpl->execute([
    'course-repo-conversion-failed', 'course.repo.conversion_failed', 'Course Repo Conversion — Failed',
    'Notifies the person who requested a folder→repo conversion that it did not complete.',
    'Course repository conversion failed: {{repo_name}}',
    '<h2>Course repository conversion failed</h2><p>The conversion of the content folder for <strong>{{course_name}}</strong> into the repository <code>{{repo_name}}</code> did not complete.</p><p><strong>Reason:</strong> {{error_message}}</p><p>You can retry from the course page.</p><p><a href="{{course_url}}">Open the course</a></p>',
    "Course repository conversion failed\n\nThe conversion of the content folder for {{course_name}} into the repository {{repo_name}} did not complete.\n\nReason: {{error_message}}\n\nYou can retry from the course page: {{course_url}}",
]);

echo "\nMigration complete.\n";
