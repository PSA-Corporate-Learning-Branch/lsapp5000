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

    public function testSchemaHasPersonId(): void
    {
        $cols = $this->db->query("PRAGMA table_info(notification_digest_items)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
        }
        $this->assertArrayHasKey('person_id', $byName);
        $this->assertSame('INTEGER', strtoupper($byName['person_id']['type']));
    }

    public function testStageDigestItemDualWritesBothColumns(): void
    {
        $person = [
            'IDIR' => 'TEST001',
            'id' => 1,
            'Email' => 'test1@example.com',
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

        $row = $this->db->query("SELECT person_idir, person_id FROM notification_digest_items WHERE id = $rowId")->fetch();
        $this->assertSame('TEST001', $row['person_idir']);
        $this->assertSame(1, (int)$row['person_id']);
    }

    public function testJoinViaPersonIdResolves(): void
    {
        $person = [
            'IDIR' => 'TEST001',
            'id' => 1,
            'Email' => 'test1@example.com',
            'email_notification_mode' => 'daily_digest',
        ];
        $template = [
            'id' => 1,
            'slug' => 'pilot-template',
            'event_trigger' => 'pilot.event',
        ];
        stageDigestItem($this->db, $person, $template, 'S', 'B', '<p>B</p>', []);

        $row = $this->db->query("
            SELECT p.IDIR, p.Name
            FROM notification_digest_items ndi
            JOIN people p ON p.id = ndi.person_id
            ORDER BY ndi.id DESC LIMIT 1
        ")->fetch();

        $this->assertSame('TEST001', $row['IDIR']);
        $this->assertSame('Test User 1', $row['Name']);
    }
}
