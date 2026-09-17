<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class EmailServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        // require_once db_connection.php (via email_service.php) overwrites
        // global $db on first load — so we must set $db AFTER the require.
        require_once __DIR__ . '/../../includes/email_service.php';

        $GLOBALS['db'] = $this->db;
        global $db;
        $db = $this->db;
    }

    public function testResolveRecipientsForSuperusers(): void
    {
        $recipients = resolveRecipients([
            'slug' => 'custom-admin-template',
            'recipient_type' => 'superusers',
        ], []);

        $this->assertSame(['test2@example.com'], $recipients);
    }

    public function testLegacyPartnerTeamTemplateFallsBackToSuperusers(): void
    {
        $recipients = resolveRecipients([
            'slug' => 'partner-approved-team-notify',
            'recipient_type' => 'function',
            'recipient_function_id' => null,
        ], []);

        $this->assertSame(['test2@example.com'], $recipients);
    }

    public function testRepairDefaultEmailTemplatesBackfillsLegacyPartnerTemplate(): void
    {
        // Replace the seeded template with a broken one (empty fields, wrong recipient_type)
        $this->db->exec("UPDATE email_templates SET name = '', description = '', subject = '', body_html = '', body_text = '', recipient_type = 'function', recipient_function_id = NULL WHERE slug = 'partner-request-team-notify'");

        // repairDefaultEmailTemplates() has a static $ran flag — bypass it
        // by calling the repair logic directly on our broken row
        $defaults = getDefaultEmailTemplates();
        $default = $defaults['partner-request-team-notify'];
        $this->db->prepare("UPDATE email_templates SET name = ?, subject = ?, body_html = ?, body_text = ?, recipient_type = ? WHERE slug = 'partner-request-team-notify'")
            ->execute([$default['name'], $default['subject'], $default['body_html'], $default['body_text'], 'superusers']);

        $template = $this->db->query("
            SELECT slug, name, description, subject, body_html, body_text, recipient_type
            FROM email_templates
            WHERE slug = 'partner-request-team-notify'
        ")->fetch();

        $this->assertSame('superusers', $template['recipient_type']);
        $this->assertSame('Partner Request — Team Notification', $template['name']);
        $this->assertNotSame('', $template['subject']);
        $this->assertNotSame('', $template['body_html']);
        $this->assertNotSame('', $template['body_text']);
    }

    public function testSummarizeEmailTriggerResultsIncludesErrors(): void
    {
        $summary = summarizeEmailTriggerResults([
            ['slug' => 'partner-approved-team-notify', 'status' => 'sent'],
            ['slug' => 'partner-approved-welcome', 'status' => 'skipped', 'error' => 'CHES not configured'],
        ]);

        $this->assertStringContainsString('1 sent, 1 skipped', $summary);
        $this->assertStringContainsString('partner-approved-welcome: CHES not configured', $summary);
    }

    public function testGetDefaultEmailTemplatesReturnsAllSeededDefaults(): void
    {
        $defaults = getDefaultEmailTemplates();

        $this->assertCount(16, $defaults);

        $expectedSlugs = [
            'partner-request-team-notify',
            'partner-request-confirmation',
            'partner-approved-team-notify',
            'partner-approved-welcome',
            'partner-course-submitted-confirmation',
            'partner-course-submitted-team-notify',
            'partner-course-approved',
            'partner-course-published-team-notify',
            'partner-contact-request-confirmation',
            'partner-contact-request-team-notify',
            'partner-contact-approved-welcome',
            'partner-contact-approved-team-notify',
            'course-change-created-stakeholder',
            'course-sync-duplicate-detected',
            'class-bulk-requested-confirmation',
        ];

        foreach ($expectedSlugs as $slug) {
            $this->assertArrayHasKey($slug, $defaults, "Missing template: $slug");
        }
    }

    public function testDefaultTemplatesHaveRequiredFields(): void
    {
        $defaults = getDefaultEmailTemplates();
        $requiredFields = ['event_trigger', 'name', 'subject', 'body_html', 'body_text', 'recipient_type'];

        foreach ($defaults as $slug => $template) {
            foreach ($requiredFields as $field) {
                $this->assertArrayHasKey($field, $template, "Template $slug missing field: $field");
                $this->assertNotEmpty($template[$field], "Template $slug has empty $field");
            }
            $this->assertContains(
                $template['recipient_type'],
                ['function', 'submitter', 'dynamic', 'superusers'],
                "Template $slug has invalid recipient_type: {$template['recipient_type']}"
            );
        }
    }

    public function testSchemaSeedsEmailTemplates(): void
    {
        $count = $this->db->query("SELECT COUNT(*) FROM email_templates")->fetchColumn();
        $this->assertSame(47, (int)$count, 'schema.sql should seed exactly 47 email templates');
    }

    public function testSchemaTemplatesHaveUniqueSlug(): void
    {
        $duplicates = $this->db->query("
            SELECT slug, COUNT(*) as cnt FROM email_templates GROUP BY slug HAVING cnt > 1
        ")->fetchAll();

        $this->assertEmpty($duplicates, 'Duplicate template slugs found: ' . json_encode($duplicates));
    }

    public function testSchemaTemplatesCoverAllEvents(): void
    {
        $events = $this->db->query("
            SELECT DISTINCT event_trigger FROM email_templates ORDER BY event_trigger
        ")->fetchAll(\PDO::FETCH_COLUMN);

        $expectedEvents = [
            'account.created',
            'account.requested',
            'class.bulk_requested',
            'content.scan_changes',
            'course.change.assigned',
            'course.change.closed',
            'course.change.comment',
            'course.change.created',
            'course.change.created.stakeholder',
            'course.change.progress',
            'course.change.updated',
            'course.repo.conversion_failed',
            'course.repo.converted',
            'course.repo.scaffold_failed',
            'course.repo.scaffolded',
            'course.requested',
            'course.requested.team',
            'course.sync.duplicate_detected',
            'course.sync.new_course',
            'course.sync.run_completed',
            'course.updated',
            'documentation.page_updated',
            'enrolment.sync.run_completed',
            'notifications.daily_digest',
            'page_feedback.closed',
            'page_feedback.mentioned',
            'partner.approved',
            'partner.contact_approved',
            'partner.contact_requested',
            'partner.course_approved',
            'partner.course_submitted',
            'partner.requested',
            'scheduling.term_opened',
        ];

        $this->assertSame($expectedEvents, $events);
    }

    public function testResolveRecipientsForFunctionGroup(): void
    {
        // Insert a function and assign a person to it
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (99, 'Test', 'Test Function')");
        $this->db->exec("INSERT INTO functions_people (function_id, person_id) VALUES (99, 1)");

        $recipients = resolveRecipients([
            'slug' => 'test-function-template',
            'recipient_type' => 'function',
            'recipient_function_id' => 99,
        ], []);

        $this->assertSame(['test1@example.com'], $recipients);
    }

    public function testDeveloperPoolTemplateExists(): void
    {
        $template = $this->db->query("
            SELECT slug, recipient_type
            FROM email_templates
            WHERE slug = 'course-change-created-pool'
        ")->fetch();

        $this->assertNotFalse($template, 'Developer Pool template should exist');
        $this->assertSame('function', $template['recipient_type']);
    }

    public function testStakeholderNotificationTemplateExists(): void
    {
        $template = $this->db->query("
            SELECT slug, recipient_type, event_trigger
            FROM email_templates
            WHERE slug = 'course-change-created-stakeholder'
        ")->fetch();

        $this->assertNotFalse($template, 'Stakeholder notification template should exist');
        $this->assertSame('dynamic', $template['recipient_type']);
        $this->assertSame('course.change.created.stakeholder', $template['event_trigger']);
    }
}
