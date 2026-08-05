<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

class FunctionsPeoplePersonIdTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testSchemaAfterPhase4(): void
    {
        // Phase 4 of issue #78: person_idir column dropped, person_id NOT NULL
        // and part of the new PRIMARY KEY (function_id, person_id).
        $cols = $this->db->query("PRAGMA table_info(functions_people)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        $pkCols = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
            if ((int)$c['pk'] > 0) {
                $pkCols[(int)$c['pk']] = $c['name'];
            }
        }
        ksort($pkCols);

        $this->assertArrayNotHasKey('person_idir', $byName);
        $this->assertArrayHasKey('person_id', $byName);
        $this->assertSame(1, (int)$byName['person_id']['notnull']);
        $this->assertSame(['function_id', 'person_id'], array_values($pkCols));
    }

    public function testAddPersonWritesPersonIdOnly(): void
    {
        $response = $this->requestPage(
            'function-map.php',
            [],
            [
                'action' => 'add_person',
                'function_id' => '3',         // LMS Administration
                'person_id' => 'TEST003',     // form field is still the IDIR
                'csrf_token' => 'fp-csrf',
            ],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'fp-csrf',
            ],
            ['csrf_token' => 'fp-csrf']
        );

        $this->assertContains($response['status'], [200, 302, 303]);

        $row = $this->db->query("
            SELECT fp.person_id
            FROM functions_people fp
            WHERE fp.function_id = 3 AND fp.person_id = 3
        ")->fetch();

        $this->assertNotFalse($row, 'New row not inserted');
        $this->assertSame(3, (int)$row['person_id']);
    }

    public function testAddPersonAcceptsPeopleIdToken(): void
    {
        // The people-picker submits a people.id; the add_person handler resolves it
        // via resolvePersonId() the same as a legacy idir. (#108)
        $response = $this->requestPage(
            'function-map.php',
            [],
            [
                'action' => 'add_person',
                'function_id' => '3',
                'person_id' => '3',   // people.id from the picker
                'csrf_token' => 'fp-csrf',
            ],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'fp-csrf',
            ],
            ['csrf_token' => 'fp-csrf']
        );
        $this->assertContains($response['status'], [200, 302, 303]);

        $row = $this->db->query("
            SELECT person_id FROM functions_people WHERE function_id = 3 AND person_id = 3
        ")->fetch();
        $this->assertNotFalse($row, 'New row not inserted from people.id token');
        $this->assertSame(3, (int)$row['person_id']);
    }

    public function testAddPersonFormRendersPicker(): void
    {
        // The datalist input was replaced by the <people-picker> combobox.
        $response = $this->requestPage('function-map.php', ['id' => '3'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertContains($response['status'], [200, 302, 303]);
        if ($response['status'] === 200) {
            $this->assertStringContainsString('<people-picker', $response['body']);
            $this->assertStringContainsString('name="person_id"', $response['body']);
        }
    }

    public function testAuditCapturesPersonId(): void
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
            SELECT context_json, entity_id FROM audit_log
            WHERE entity_type = 'functions_people' AND action = 'insert'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $this->assertNotFalse($row);
        $ctx = json_decode($row['context_json'], true);
        $this->assertArrayNotHasKey('person_idir', $ctx);
        $this->assertSame(3, $ctx['person_id']);
        $this->assertSame('3:3', $row['entity_id'], 'entity_id is now function_id:person_id');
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
            $this->assertNotEmpty($r['idir']);
        }
    }
}
