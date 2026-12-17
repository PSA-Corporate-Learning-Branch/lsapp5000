<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * activity.php end to end: open to every authenticated user, raw-audit links
 * for admins only, and the automated-activity switch.
 */
class ActivityPageRequestTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // Loading the fixture fires the audit triggers; start from a known log.
        $this->db->exec('DELETE FROM audit_log');
        $this->db->exec("
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json, created_at) VALUES
            ('courses.updated', 'courses', 'COURSE001', 'update', 'test003', 'x',
                '{\"status\":{\"old\":\"Draft\",\"new\":\"Active\"}}', datetime('now', 'localtime', '-2 hours')),
            ('classes.updated', 'classes', 'CLASS002', 'update', 'elm-enrolment-sync', 'cli',
                '{\"enrolled\":{\"old\":19,\"new\":20}}', datetime('now', 'localtime', '-1 hours'))
        ");
    }

    private function render(string $idir, array $get = []): string
    {
        return $this->renderPage('activity.php', $get, [], ['REMOTE_USER' => 'IDIR\\' . $idir]);
    }

    public function testEveryUserSeesTheFeedWithoutAuditLinks(): void
    {
        $html = $this->render('TEST001'); // role_level 0

        $this->assertStringContainsString('Test User 3', $html);
        $this->assertStringContainsString('changed the status of', $html);
        $this->assertStringContainsString('course.php?id=COURSE001', $html);
        $this->assertStringContainsString('updated enrolment on', $html);
        $this->assertStringNotContainsString('Audit rows', $html);
        $this->assertStringNotContainsString('Raw audit log', $html);
    }

    public function testAdminsGetLinksToTheRawAuditLog(): void
    {
        $html = $this->render('TEST002'); // role_level 2

        $this->assertStringContainsString('Audit rows', $html);
        $this->assertStringContainsString('Raw audit log', $html);
    }

    public function testAutomatedActivityCanBeSwitchedOff(): void
    {
        $html = $this->render('TEST001', ['filtered' => '1']); // submitted, switch unchecked

        // The actor stays in the Who filter's options; its POST must be gone.
        $this->assertStringContainsString('changed the status of', $html);
        $this->assertStringNotContainsString('updated enrolment on', $html);
    }
}
