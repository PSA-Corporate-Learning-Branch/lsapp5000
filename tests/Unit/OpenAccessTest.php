<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class OpenAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        $GLOBALS['db'] = $this->db;
        global $db;
        $db = $this->db;

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/app_settings.php';
    }

    // --- Access code storage ---

    public function testSetAndGetAccessCode(): void
    {
        setAppSetting('open_access_code', 'testcode99');
        $this->assertEquals('testcode99', getAppSetting('open_access_code'));
    }

    public function testGetAccessCodeReturnsNullWhenNotSet(): void
    {
        $this->assertNull(getAppSetting('open_access_code'));
    }

    public function testCodeRotationArchivesCurrent(): void
    {
        // Set up initial code
        setAppSetting('open_access_code', 'oldcode123');
        setAppSetting('open_access_code_created', '2025-01-01 00:00:00');
        setAppSetting('open_access_code_created_by', 'testuser');
        setAppSetting('open_access_code_history', json_encode([]));

        // Simulate rotation: archive current, set new
        $currentCode = getAppSetting('open_access_code');
        $history = json_decode(getAppSetting('open_access_code_history'), true);
        $history[] = [
            'code' => $currentCode,
            'created' => getAppSetting('open_access_code_created'),
            'createdby' => getAppSetting('open_access_code_created_by'),
        ];
        setAppSetting('open_access_code_history', json_encode($history));
        setAppSetting('open_access_code', 'newcode456');
        setAppSetting('open_access_code_created', '2025-06-01 00:00:00');
        setAppSetting('open_access_code_created_by', 'admin');

        // Verify new code
        $this->assertEquals('newcode456', getAppSetting('open_access_code'));

        // Verify old code is in history
        $history = json_decode(getAppSetting('open_access_code_history'), true);
        $this->assertCount(1, $history);
        $this->assertEquals('oldcode123', $history[0]['code']);
        $this->assertEquals('testuser', $history[0]['createdby']);
    }

    public function testCodeRestoreFromHistory(): void
    {
        // Set up current code and history
        setAppSetting('open_access_code', 'currentcode');
        setAppSetting('open_access_code_created', '2025-06-01 00:00:00');
        setAppSetting('open_access_code_created_by', 'admin');
        setAppSetting('open_access_code_history', json_encode([
            ['code' => 'old1', 'created' => '2025-01-01 00:00:00', 'createdby' => 'user1'],
            ['code' => 'old2', 'created' => '2025-03-01 00:00:00', 'createdby' => 'user2'],
        ]));

        // Restore index 0 (old1)
        $history = json_decode(getAppSetting('open_access_code_history'), true);
        $restored = $history[0];
        unset($history[0]);
        $history = array_values($history);

        // Archive current into history
        $history[] = [
            'code' => getAppSetting('open_access_code'),
            'created' => getAppSetting('open_access_code_created'),
            'createdby' => getAppSetting('open_access_code_created_by'),
        ];

        setAppSetting('open_access_code', $restored['code']);
        setAppSetting('open_access_code_created', $restored['created']);
        setAppSetting('open_access_code_created_by', $restored['createdby']);
        setAppSetting('open_access_code_history', json_encode($history));

        // Verify restored code is now current
        $this->assertEquals('old1', getAppSetting('open_access_code'));
        $this->assertEquals('user1', getAppSetting('open_access_code_created_by'));

        // History should have old2 + archived currentcode
        $history = json_decode(getAppSetting('open_access_code_history'), true);
        $this->assertCount(2, $history);
        $codes = array_column($history, 'code');
        $this->assertContains('old2', $codes);
        $this->assertContains('currentcode', $codes);
    }

    // --- Course lookup for open access ---

    public function testOpenAccessCourseLookupBySlug(): void
    {
        // Insert an open access course
        $this->db->exec("
            INSERT INTO courses (CourseID, CourseName, CourseShort, Status, OpenAccessOptin)
            VALUES ('OA001', 'Test Open Access Course', 'TOA Course', 'Active', 'Yes')
        ");

        // Look up by slug (same logic as openaccess/index.php)
        $slug = 'toa-course';
        $stmt = $this->db->prepare("
            SELECT CourseID, CourseName, CourseShort
            FROM courses
            WHERE LOWER(REPLACE(CourseShort, ' ', '-')) = :slug
              AND LOWER(OpenAccessOptin) IN ('yes', 'on', '1', 'true')
        ");
        $stmt->execute([':slug' => $slug]);
        $course = $stmt->fetch();

        $this->assertNotFalse($course);
        $this->assertEquals('OA001', $course['CourseID']);
        $this->assertEquals('Test Open Access Course', $course['CourseName']);
    }

    public function testNonOptedCourseNotReturnedBySlug(): void
    {
        // Insert a course that is NOT opted into open access
        $this->db->exec("
            INSERT INTO courses (CourseID, CourseName, CourseShort, Status, OpenAccessOptin)
            VALUES ('NA001', 'Not Open Access', 'NOA Course', 'Active', 'No')
        ");

        $stmt = $this->db->prepare("
            SELECT CourseID FROM courses
            WHERE LOWER(REPLACE(CourseShort, ' ', '-')) = :slug
              AND LOWER(OpenAccessOptin) IN ('yes', 'on', '1', 'true')
        ");
        $stmt->execute([':slug' => 'noa-course']);
        $this->assertFalse($stmt->fetch());
    }

    public function testOpenAccessOptinVariants(): void
    {
        // All of these should match the open access filter
        $variants = ['yes', 'Yes', 'on', 'On', 'true', 'True', '1'];

        foreach ($variants as $i => $value) {
            $this->db->exec("
                INSERT INTO courses (CourseID, CourseName, CourseShort, Status, OpenAccessOptin)
                VALUES ('VAR{$i}', 'Variant {$i}', 'Var{$i}', 'Active', '{$value}')
            ");
        }

        $count = $this->db->query("
            SELECT COUNT(*) FROM courses
            WHERE LOWER(OpenAccessOptin) IN ('yes', 'on', '1', 'true')
        ")->fetchColumn();

        $this->assertEquals(count($variants), (int) $count);
    }

    // --- Access code verification ---

    public function testAccessCodeVerificationWithHashEquals(): void
    {
        $expectedCode = 'abc123test';
        setAppSetting('open_access_code', $expectedCode);

        $stored = getAppSetting('open_access_code');

        // Valid code
        $this->assertTrue(hash_equals($stored, 'abc123test'));

        // Invalid code
        $this->assertFalse(hash_equals($stored, 'wrongcode'));

        // Empty code
        $this->assertFalse(hash_equals($stored, ''));
    }

    // --- Upcoming classes for open access courses ---

    public function testUpcomingClassesQuery(): void
    {
        $this->db->exec("
            INSERT INTO courses (CourseID, CourseName, CourseShort, Status, OpenAccessOptin)
            VALUES ('UC001', 'Upcoming Test', 'UpTest', 'Active', 'Yes')
        ");

        $futureDate = date('Y-m-d', strtotime('+7 days'));
        $pastDate = date('Y-m-d', strtotime('-7 days'));

        $this->db->exec("
            INSERT INTO classes (ClassID, CourseID, Status, StartDate, StartTime, EndTime, Enrolled, MaxEnroll)
            VALUES
                ('CL001', 'UC001', 'Active', '{$futureDate}', '9:00 AM', '12:00 PM', 5, 30),
                ('CL002', 'UC001', 'Active', '{$pastDate}', '9:00 AM', '12:00 PM', 10, 30),
                ('CL003', 'UC001', 'Cancelled', '{$futureDate}', '1:00 PM', '4:00 PM', 0, 30)
        ");

        $today = date('Y-m-d');
        $stmt = $this->db->prepare("
            SELECT ClassID FROM classes
            WHERE CourseID = :cid AND StartDate >= :today AND Status = 'Active'
            ORDER BY StartDate ASC
        ");
        $stmt->execute([':cid' => 'UC001', ':today' => $today]);
        $classes = $stmt->fetchAll();

        // Should only return future active class
        $this->assertCount(1, $classes);
        $this->assertEquals('CL001', $classes[0]['ClassID']);
    }

    // --- Slug generation ---

    public function testSlugGenerationMatchesOldFormat(): void
    {
        // The old system used: str_replace(' ', '-', strtolower($courseShort))
        $courseShort = 'FRO 101';
        $slug = strtolower(str_replace(' ', '-', $courseShort));
        $this->assertEquals('fro-101', $slug);

        // Verify the DB query matches the same slug
        $this->db->exec("
            INSERT INTO courses (CourseID, CourseName, CourseShort, Status, OpenAccessOptin)
            VALUES ('SLUG1', 'FRO Course', 'FRO 101', 'Active', 'Yes')
        ");

        $stmt = $this->db->prepare("
            SELECT CourseID FROM courses
            WHERE LOWER(REPLACE(CourseShort, ' ', '-')) = :slug
              AND LOWER(OpenAccessOptin) IN ('yes', 'on', '1', 'true')
        ");
        $stmt->execute([':slug' => $slug]);
        $result = $stmt->fetch();

        $this->assertNotFalse($result);
        $this->assertEquals('SLUG1', $result['CourseID']);
    }

    // --- History JSON integrity ---

    public function testHistoryStaysValidJsonThroughMultipleRotations(): void
    {
        setAppSetting('open_access_code', 'first');
        setAppSetting('open_access_code_created', '2025-01-01 00:00:00');
        setAppSetting('open_access_code_created_by', 'user1');
        setAppSetting('open_access_code_history', json_encode([]));

        // Simulate 5 rotations
        for ($i = 2; $i <= 6; $i++) {
            $history = json_decode(getAppSetting('open_access_code_history'), true);
            $history[] = [
                'code' => getAppSetting('open_access_code'),
                'created' => getAppSetting('open_access_code_created'),
                'createdby' => getAppSetting('open_access_code_created_by'),
            ];
            setAppSetting('open_access_code_history', json_encode($history));
            setAppSetting('open_access_code', "code{$i}");
            setAppSetting('open_access_code_created', "2025-0{$i}-01 00:00:00");
            setAppSetting('open_access_code_created_by', "user{$i}");
        }

        $this->assertEquals('code6', getAppSetting('open_access_code'));

        $history = json_decode(getAppSetting('open_access_code_history'), true);
        $this->assertCount(5, $history);
        $this->assertEquals('first', $history[0]['code']);
        $this->assertEquals('code5', $history[4]['code']);
    }
}
