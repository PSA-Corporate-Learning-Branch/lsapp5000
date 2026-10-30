<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

/**
 * The legacy partner-contact backfill treats the demographic API as enrichment,
 * not an allow-list. Real partner colleagues can be absent from that API or
 * have no IDIR at all; both still need a people row before the edge migration.
 */
class PartnerContactBackfillTest extends TestCase
{
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        // Recreate the pre-#467 shape that exists on production immediately
        // before tools/migrate_partner_contacts_edge.php is applied.
        $this->db->exec('DROP TRIGGER IF EXISTS audit_partner_contacts_ins');
        $this->db->exec('DROP TRIGGER IF EXISTS audit_partner_contacts_upd');
        $this->db->exec('DROP TRIGGER IF EXISTS audit_partner_contacts_del');
        // These lifecycle rules were introduced after this legacy schema.
        $this->db->exec('DROP TRIGGER IF EXISTS partner_decommission_retire_contacts');
        $this->db->exec('DROP TRIGGER IF EXISTS partner_contacts_reject_inactive_insert');
        $this->db->exec('DROP TRIGGER IF EXISTS partner_contacts_reject_inactive_restore');
        $this->db->exec('DROP TABLE partner_contacts');
        $this->db->exec("
            CREATE TABLE partner_contacts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                partner_id INTEGER,
                idir TEXT,
                person_id INTEGER REFERENCES people(id),
                email TEXT,
                name TEXT,
                title TEXT,
                role TEXT,
                added_at TEXT,
                retired_at TEXT,
                FOREIGN KEY (partner_id) REFERENCES partners(id)
            )
        ");
        $this->db->exec('CREATE INDEX idx_partner_contacts_person_id ON partner_contacts(person_id)');
        $this->db->exec(
            "INSERT INTO partners (id, name, slug, status)
             VALUES (9894, 'TES Partner', 'tes-partner', 'active')"
        );
        $this->db->exec("
            INSERT INTO partner_contacts
                (id, partner_id, idir, email, name, title, role, added_at)
            VALUES
                (55, 9894, 'tescolleague', 'tes.colleague@example.org',
                 'Tess Colleague', 'Learning Lead', 'CLP Admin', '2026-08-01 09:00:00'),
                (56, 9894, '', 'outside.colleague@example.org',
                 'Outside Colleague', 'Advisor', '', '2026-08-01 09:00:00')
        ");

        // No configured demographic endpoint makes queryDemographicAPI() return
        // null deterministically, exactly the policy boundary under test.
        $this->db->exec(
            "DELETE FROM app_settings
              WHERE key IN ('demographic_api_url', 'demographic_api_token_encrypted')"
        );
    }

    private function runTool(string $tool, string $args = ''): string
    {
        $path = dirname(__DIR__, 2) . '/tools/' . $tool;
        $cmd = 'DATABASE_PATH=' . escapeshellarg($this->dbPath()) . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path)
            . ($args !== '' ? ' ' . $args : '') . ' 2>&1';
        return (string)shell_exec($cmd);
    }

    public function testDryRunPlansFlaggedAndExternalPeopleWithoutWriting(): void
    {
        $output = $this->runTool('backfill_partner_contact_people.php', '--delay=0');

        $this->assertStringContainsString('CREATE flagged partner account for Tess Colleague', $output);
        $this->assertStringContainsString('CREATE external person shell for Outside Colleague', $output);
        $this->assertStringContainsString('unresolved                : 0', $output);
        $this->assertSame(
            0,
            (int)$this->db->query("SELECT COUNT(*) FROM people WHERE idir = 'tescolleague'")->fetchColumn()
        );
        $this->assertSame(
            2,
            (int)$this->db->query('SELECT COUNT(*) FROM partner_contacts WHERE person_id IS NULL')->fetchColumn()
        );
    }

    public function testApplyCreatesFlaggedAndExternalPeopleThenUnblocksEdgeMigration(): void
    {
        $output = $this->runTool('backfill_partner_contact_people.php', '--apply --delay=0');

        $this->assertStringContainsString('flagged as not_found     : 1', $output);
        $this->assertStringContainsString('external shells created   : 1', $output);
        $this->assertStringContainsString('unresolved                : 0', $output);

        $flagged = $this->db->query(
            "SELECT idir, name, email, title, account_type, audit_flag, last_audited_at
               FROM people WHERE idir = 'tescolleague'"
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($flagged);
        $this->assertSame('Tess Colleague', $flagged['name']);
        $this->assertSame('tes.colleague@example.org', $flagged['email']);
        $this->assertSame('Learning Lead', $flagged['title']);
        $this->assertSame('partner', $flagged['account_type']);
        $this->assertSame('not_found', $flagged['audit_flag']);
        $this->assertNotEmpty($flagged['last_audited_at']);

        $external = $this->db->query(
            "SELECT idir, name, email, account_type, is_external
               FROM people WHERE email = 'outside.colleague@example.org'"
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($external);
        $this->assertStringStartsWith('ext-', $external['idir']);
        $this->assertSame('Outside Colleague', $external['name']);
        $this->assertSame('external', $external['account_type']);
        $this->assertSame(1, (int)$external['is_external']);

        $this->assertSame(
            0,
            (int)$this->db->query('SELECT COUNT(*) FROM partner_contacts WHERE person_id IS NULL')->fetchColumn()
        );

        $dryRun = $this->runTool('migrate_partner_contacts_edge.php');
        $this->assertStringContainsString('unlinked       : 0', $dryRun);

        $migration = $this->runTool('migrate_partner_contacts_edge.php', '--apply');
        $this->assertStringContainsString('Migration complete.', $migration);
        $columns = array_column(
            $this->db->query('PRAGMA table_info(partner_contacts)')->fetchAll(PDO::FETCH_ASSOC),
            'name'
        );
        $this->assertNotContains('idir', $columns);
        $this->assertContains('person_id', $columns);
        $this->assertSame(2, (int)$this->db->query('SELECT COUNT(*) FROM partner_contacts')->fetchColumn());
    }
}
