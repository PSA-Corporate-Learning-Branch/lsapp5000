<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add newsletter email templates and feature images
 *
 * Creates newsletter_templates table and adds feature_image_url column
 * to newsletters. Seeds a default responsive email template.
 *
 * Usage:
 *   php tools/migrate_newsletter_templates.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

echo "Newsletter Templates Migration\n\n";

$nlDb = getNewsletterDb();

// ----- newsletter_templates table -----
$exists = $nlDb->query("SELECT name FROM sqlite_master WHERE type='table' AND name='newsletter_templates'")->fetchColumn();
if ($exists) {
    echo "  Table newsletter_templates already exists — skipping.\n";
} else {
    $nlDb->exec("CREATE TABLE newsletter_templates (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        description TEXT,
        html_template TEXT NOT NULL,
        is_default INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
    )");
    echo "  Created table: newsletter_templates\n";

    // Seed default template
    $defaultTemplate = <<<'HTML'
<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<title>{{subject}}</title>
<style>
/* Reset */
body, table, td, a { -webkit-text-size-adjust: 100%; -ms-text-size-adjust: 100%; }
table, td { mso-table-lspace: 0pt; mso-table-rspace: 0pt; }
img { -ms-interpolation-mode: bicubic; border: 0; height: auto; line-height: 100%; outline: none; text-decoration: none; }
body { margin: 0; padding: 0; width: 100% !important; height: 100% !important; background-color: #f4f5f7; }

/* Container */
.email-container { max-width: 640px; margin: 0 auto; }

/* Header */
.email-header { background-color: #003366; padding: 24px 32px; }
.email-header h1 { color: #ffffff; font-family: 'Segoe UI', Helvetica, Arial, sans-serif; font-size: 22px; font-weight: 600; margin: 0; line-height: 1.3; }

/* Feature image */
.email-feature-img { width: 100%; height: auto; display: block; }

/* Body */
.email-body { background-color: #ffffff; padding: 32px; font-family: 'Segoe UI', Helvetica, Arial, sans-serif; font-size: 16px; line-height: 1.6; color: #333333; }
.email-body h1 { font-size: 24px; font-weight: 600; color: #003366; margin: 0 0 16px 0; }
.email-body h2 { font-size: 20px; font-weight: 600; color: #003366; margin: 24px 0 12px 0; }
.email-body h3 { font-size: 18px; font-weight: 600; color: #333333; margin: 20px 0 10px 0; }
.email-body p { margin: 0 0 16px 0; }
.email-body a { color: #1a5a96; }
.email-body ul, .email-body ol { margin: 0 0 16px 0; padding-left: 24px; }
.email-body li { margin-bottom: 6px; }
.email-body blockquote { border-left: 4px solid #003366; margin: 16px 0; padding: 12px 20px; background-color: #f4f5f7; }
.email-body img { max-width: 100%; height: auto; }
.email-body table { border-collapse: collapse; width: 100%; margin-bottom: 16px; }
.email-body th, .email-body td { border: 1px solid #dddddd; padding: 8px 12px; text-align: left; }
.email-body th { background-color: #f4f5f7; font-weight: 600; }

/* Footer */
.email-footer { background-color: #f4f5f7; padding: 24px 32px; text-align: center; font-family: 'Segoe UI', Helvetica, Arial, sans-serif; font-size: 13px; color: #666666; line-height: 1.5; }
.email-footer a { color: #1a5a96; }

/* Mobile */
@media only screen and (max-width: 480px) {
    .email-header { padding: 16px 20px; }
    .email-header h1 { font-size: 18px; }
    .email-body { padding: 20px; font-size: 15px; }
    .email-footer { padding: 16px 20px; }
}
</style>
</head>
<body>
<center>
<table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="background-color: #f4f5f7;">
<tr><td style="padding: 20px 10px;">
<table role="presentation" cellspacing="0" cellpadding="0" border="0" class="email-container" style="max-width: 640px; margin: 0 auto; width: 100%;">

<!-- Header -->
<tr><td class="email-header" style="background-color: #003366; padding: 24px 32px;">
<h1 style="color: #ffffff; font-family: 'Segoe UI', Helvetica, Arial, sans-serif; font-size: 22px; font-weight: 600; margin: 0; line-height: 1.3;">{{newsletter_name}}</h1>
</td></tr>

<!-- Feature Image -->
{{#feature_image}}
<tr><td style="background-color: #ffffff;">
<img src="{{feature_image}}" alt="" class="email-feature-img" style="width: 100%; height: auto; display: block;">
</td></tr>
{{/feature_image}}

<!-- Body -->
<tr><td class="email-body" style="background-color: #ffffff; padding: 32px; font-family: 'Segoe UI', Helvetica, Arial, sans-serif; font-size: 16px; line-height: 1.6; color: #333333;">
{{content}}
</td></tr>

<!-- Footer -->
<tr><td class="email-footer" style="background-color: #f4f5f7; padding: 24px 32px; text-align: center; font-family: 'Segoe UI', Helvetica, Arial, sans-serif; font-size: 13px; color: #666666; line-height: 1.5;">
BC Public Service Agency &mdash; Corporate Learning Branch<br>
<a href="https://learningcentre.gww.gov.bc.ca" style="color: #1a5a96;">learningcentre.gww.gov.bc.ca</a>
</td></tr>

</table>
</td></tr>
</table>
</center>
</body>
</html>
HTML;

    $nlDb->prepare("INSERT INTO newsletter_templates (name, description, html_template, is_default) VALUES (?, ?, ?, 1)")
        ->execute([
            'Default',
            'Responsive email template with BC Gov header, optional feature image, and footer',
            $defaultTemplate,
        ]);
    echo "  Seeded default email template\n";
}

// ----- feature_image_url on newsletters -----
$columns = $nlDb->query("PRAGMA table_info(newsletters)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (in_array('feature_image_url', $columnNames, true)) {
    echo "  Column newsletters.feature_image_url already exists — skipping.\n";
} else {
    $nlDb->exec("ALTER TABLE newsletters ADD COLUMN feature_image_url TEXT");
    echo "  Added column: newsletters.feature_image_url\n";
}

// ----- template_id on newsletters -----
if (in_array('template_id', $columnNames, true)) {
    echo "  Column newsletters.template_id already exists — skipping.\n";
} else {
    $nlDb->exec("ALTER TABLE newsletters ADD COLUMN template_id INTEGER");
    echo "  Added column: newsletters.template_id\n";
}

echo "\nMigration complete.\n";
