<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

class NotificationDigestItemsPersonIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE people SET email_notification_mode = 'daily_digest'");

        require_once __DIR__ . '/../../includes/email_service.php';
        require_once __DIR__ . '/../../includes/digest_service.php';

        $GLOBALS['db'] = $this->db;
        global $db;
        $db = $this->db;
    }

    public function testSchemaAfterPhase4(): void
    {
        // Phase 4 of issue #78: person_idir column dropped, person_id NOT NULL.
        $cols = $this->db->query("PRAGMA table_info(notification_digest_items)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
        }
        $this->assertArrayNotHasKey('person_idir', $byName, 'person_idir must be dropped in Phase 4');
        $this->assertArrayHasKey('person_id', $byName);
        $this->assertSame(1, (int)$byName['person_id']['notnull']);
    }

    public function testStageDigestItemWritesPersonIdOnly(): void
    {
        $person = [
            'idir' => 'TEST001',
            'id' => 1,
            'email' => 'test1@example.com',
            'email_notification_mode' => 'daily_digest',
        ];
        $template = [
            'id' => 1,
            'slug' => 'pilot-template',
            'event_trigger' => 'pilot.event',
        ];
        $rowId = stageDigestItem(
            $this->db,
            $person,
            $template,
            'Subject',
            'Body text',
            '<p>Body html</p>',
            ['key' => 'value']
        );

        $this->assertGreaterThan(0, $rowId);

        $row = $this->db->query("SELECT person_id FROM notification_digest_items WHERE id = $rowId")->fetch();
        $this->assertSame(1, (int)$row['person_id']);
    }

    public function testIdirRenameDoesNotBreakDigestJoin(): void
    {
        // The whole point of issue #78: a person renaming their IDIR
        // must not orphan their digest items. Use a fresh person with
        // no other FK references — full rename safety only lands once
        // every Phase 4 table has been migrated.
        $this->db->exec("
            INSERT INTO people (id, IDIR, Role, Name, Email, Status, Title, role_level)
            VALUES (777, 'NDPILOT', 'Admin', 'Digest Pilot', 'pilot@example.com', 'Active', 'Pilot', 0)
        ");

        $person = [
            'idir' => 'NDPILOT',
            'id' => 777,
            'email' => 'pilot@example.com',
            'email_notification_mode' => 'daily_digest',
        ];
        $template = [
            'id' => 1,
            'slug' => 'pilot-template',
            'event_trigger' => 'pilot.event',
        ];
        stageDigestItem($this->db, $person, $template, 'S', 'B', '<p>B</p>', []);

        $this->db->exec("UPDATE people SET IDIR = 'NDPILOT_RENAMED' WHERE id = 777");

        $row = $this->db->query("
            SELECT p.IDIR
            FROM notification_digest_items ndi
            JOIN people p ON p.id = ndi.person_id
            WHERE ndi.person_id = 777
            ORDER BY ndi.id DESC LIMIT 1
        ")->fetch();

        $this->assertSame('NDPILOT_RENAMED', $row['IDIR']);
    }
}
