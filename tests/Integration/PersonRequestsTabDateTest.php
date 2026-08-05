<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Regression for #50: the person profile's Requests tab rendered every change
 * request's created date as "Dec 31, 1969".
 *
 * courses_changes.date_created is a Unix epoch INTEGER (schema default
 * strftime('%s','now')); wrapping it in strtotime() yields false -> 0 -> the
 * epoch. The value must be passed to date() directly, as every other
 * courses_changes renderer does.
 */
class PersonRequestsTabDateTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    private const EPOCH = 1746120000; // 2025-05-01 10:20 PDT — away from midnight, tz-safe

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("
            INSERT INTO courses_changes (
                changeid, courseid, category, description, scope, approval_status,
                urgent, progress, created_by_id, assign_to_id, crm_ticket_reference, date_created
            ) VALUES (
                'CHG-DATE-050', 'COURSE001', 'Content Update', 'Epoch date regression', 'Minor', '',
                0, 'Not Started', 2, 1, '', " . self::EPOCH . "
            )
        ");
    }

    public function testRequestsTabRendersEpochCreatedDateNotUnixZero(): void
    {
        $body = $this->renderPage(
            'person.php',
            ['id' => 'TEST001', 'tab' => 'requests'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertStringContainsString('Not Started', $body, 'the assigned change request renders on the tab');
        $this->assertStringContainsString(date('M j, Y', self::EPOCH), $body, 'epoch date_created renders as the real date');
        $this->assertStringNotContainsString('1969', $body, 'no strtotime(epoch) failure collapsing to Dec 31, 1969');
    }
}
