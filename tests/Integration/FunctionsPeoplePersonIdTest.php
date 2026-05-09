<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

class FunctionsPeoplePersonIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testSchemaHasPersonIdirAndPersonId(): void
    {
        $cols = $this->db->query("PRAGMA table_info(functions_people)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
        }
        $this->assertArrayHasKey('person_idir', $byName);
        $this->assertArrayHasKey('person_id', $byName);
        $this->assertSame('TEXT', strtoupper($byName['person_idir']['type']));
        $this->assertSame('INTEGER', strtoupper($byName['person_id']['type']));
    }

    public function testFixtureBackfillsPersonIdFromIdir(): void
    {
        // basic_data.sql now seeds with person_idir; the new person_id should
        // be populated either by the seed itself or via a post-load mechanism.
        $rows = $this->db->query("
            SELECT fp.function_id, fp.person_idir, fp.person_id, p.id AS expected_id
            FROM functions_people fp
            JOIN people p ON p.IDIR = fp.person_idir
        ")->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty($rows);
        foreach ($rows as $r) {
            $this->assertSame((int)$r['expected_id'], (int)$r['person_id'],
                "function_id {$r['function_id']} / person_idir {$r['person_idir']}: expected person_id {$r['expected_id']}, got {$r['person_id']}");
        }
    }

    public function testAddPersonDualWritesIdirAndPersonId(): void
    {
        $response = $this->requestPage(
            'function-map.php',
            [],
            [
                'action' => 'add_person',
                'function_id' => '3',         // LMS Administration
                'person_id' => 'TEST003',     // form field is IDIR (kept for UX continuity)
                'csrf_token' => 'fp-csrf',
            ],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',  // admin
                'HTTP_X_CSRF_TOKEN' => 'fp-csrf',
            ],
            ['csrf_token' => 'fp-csrf']
        );

        $this->assertContains($response['status'], [200, 302, 303],
            'Expected redirect/200, got ' . $response['status']);

        $row = $this->db->query("
            SELECT fp.person_idir, fp.person_id
            FROM functions_people fp
            WHERE fp.function_id = 3 AND fp.person_idir = 'TEST003'
        ")->fetch();

        $this->assertNotFalse($row, 'New row not inserted');
        $this->assertSame('TEST003', $row['person_idir']);
        $this->assertSame(3, (int)$row['person_id']);
    }

    public function testAuditCapturesBothColumns(): void
    {
        $this->db->exec("DELETE FROM audit_log WHERE entity_type = 'functions_people'");

        $this->requestPage(
            'function-map.php',
            [],
            [
                'action' => 'add_person',
                'function_id' => '3',
                'person_id' => 'TEST003',
                'csrf_token' => 'fp-csrf',
            ],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'fp-csrf',
            ],
            ['csrf_token' => 'fp-csrf']
        );

        $row = $this->db->query("
            SELECT context_json FROM audit_log
            WHERE entity_type = 'functions_people' AND action = 'insert'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $this->assertNotFalse($row);
        $ctx = json_decode($row['context_json'], true);
        $this->assertSame('TEST003', $ctx['person_idir']);
        $this->assertSame(3, $ctx['person_id']);
    }

    public function testFunctionMapListingFiltersByPersonId(): void
    {
        // Phase 3: function-map.php's assigned-people listing must JOIN people via
        // person_id. Insert a row with valid person_idir but NULL person_id; that
        // row must not appear in the listing.
        $this->db->exec("
            INSERT OR IGNORE INTO functions_people (function_id, person_idir, person_id)
            VALUES (3, 'TEST001', NULL)
        ");

        $response = $this->requestPage(
            'function-map.php',
            ['id' => '3'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
            ]
        );

        $this->assertSame(200, $response['status']);
        // The assigned-people list builds person.php links from p.IDIR. With the
        // legacy join (fp.person_idir=p.IDIR) the orphan row would resolve to
        // TEST001 and render person.php?id=TEST001. With the new person_id join,
        // the orphan p.IDIR is NULL so no such link appears. (TEST001 still
        // appears in the unrelated "add person" autocomplete datalist.)
        $this->assertStringNotContainsString('person.php?id=TEST001', $response['body'],
            'Orphan functions_people row leaked into rendered listing');
    }

    public function testJoinViaPersonIdResolves(): void
    {
        $rows = $this->db->query("
            SELECT f.name AS function_name, p.IDIR
            FROM functions_people fp
            JOIN functions f ON f.id = fp.function_id
            JOIN people p ON p.id = fp.person_id
            ORDER BY f.id, p.IDIR
        ")->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty($rows);
        foreach ($rows as $r) {
            $this->assertNotEmpty($r['IDIR']);
        }
    }
}
