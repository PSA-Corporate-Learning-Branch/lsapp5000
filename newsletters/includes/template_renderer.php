<?php

/**
 * Newsletter Template Renderer
 *
 * Renders markdown content through Parsedown and wraps it in an
 * HTML email template with placeholder substitution.
 */

require_once __DIR__ . '/../../includes/Parsedown.php';

/**
 * Render markdown to HTML and wrap in a newsletter template.
 *
 * @param string $markdown The markdown content
 * @param array $template The template row from newsletter_templates (or null for no template)
 * @param array $vars Placeholder values: newsletter_name, subject, feature_image
 * @return string The complete HTML email
 */
function renderNewsletterEmail(string $markdown, ?array $template, array $vars = []): string
{
    $parsedown = new Parsedown();
    $parsedown->setSafeMode(true);
    $contentHtml = $parsedown->text($markdown);

    if (!$template || empty($template['html_template'])) {
        return $contentHtml;
    }

    $html = $template['html_template'];

    // Simple placeholder substitution
    $html = str_replace('{{content}}', $contentHtml, $html);
    $html = str_replace('{{newsletter_name}}', htmlspecialchars($vars['newsletter_name'] ?? ''), $html);
    $html = str_replace('{{subject}}', htmlspecialchars($vars['subject'] ?? ''), $html);
    $html = str_replace('{{feature_image}}', htmlspecialchars($vars['feature_image'] ?? ''), $html);

    // Conditional feature image block: {{#feature_image}}...{{/feature_image}}
    if (!empty($vars['feature_image'])) {
        $html = preg_replace('/\{\{#feature_image\}\}/', '', $html);
        $html = preg_replace('/\{\{\/feature_image\}\}/', '', $html);
    } else {
        $html = preg_replace('/\{\{#feature_image\}\}.*?\{\{\/feature_image\}\}/s', '', $html);
    }

    return $html;
}

/**
 * Generate plain text from markdown (strips formatting for text/plain part).
 *
 * @param string $markdown The markdown content
 * @return string Plain text version
 */
function markdownToPlainText(string $markdown): string
{
    // Strip markdown formatting for a clean plain text version
    $text = $markdown;
    // Remove headers
    $text = preg_replace('/^#{1,6}\s+/m', '', $text);
    // Remove bold/italic markers
    $text = preg_replace('/\*{1,3}([^*]+)\*{1,3}/', '$1', $text);
    $text = preg_replace('/_{1,3}([^_]+)_{1,3}/', '$1', $text);
    // Convert links to "text (url)" format
    $text = preg_replace('/\[([^\]]+)\]\(([^)]+)\)/', '$1 ($2)', $text);
    // Remove images
    $text = preg_replace('/!\[([^\]]*)\]\([^)]+\)/', '$1', $text);
    // Collapse whitespace
    $text = trim(preg_replace('/\n{3,}/', "\n\n", $text));

    return $text;
}
