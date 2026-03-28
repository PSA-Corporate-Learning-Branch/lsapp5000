<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class EmailServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        $GLOBALS['db'] = $this->db;
        global $db;
        $db = $this->db;

        require_once __DIR__ . '/../../includes/email_service.php';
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
        $stmt = $this->db->prepare("
            INSERT INTO email_templates (
                slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            'partner-request-team-notify',
            'partner.requested',
            '',
            '',
            '',
            '',
            '',
            'function',
            'Corporate.Learning.NoReply@gov.bc.ca',
        ]);

        repairDefaultEmailTemplates();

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
}
