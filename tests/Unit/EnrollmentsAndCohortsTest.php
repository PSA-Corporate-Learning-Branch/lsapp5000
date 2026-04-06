<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

class EnrollmentsAndCohortsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("DELETE FROM audit_log");
    }

    // ── Table existence ─────────────────────────────────────────

    public function testEnrollmentsTableExists(): void
    {
        $table = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='enrollments'")->fetchColumn();
        $this->assertEquals('enrollments', $table);
    }

    public function testCompletionsTableExists(): void
    {
        $table = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='completions'")->fetchColumn();
        $this->assertEquals('completions', $table);
    }

    public function testCohortsTableExists(): void
    {
        $table = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='cohorts'")->fetchColumn();
        $this->assertEquals('cohorts', $table);
    }

    public function testCohortSessionsTableExists(): void
    {
        $table = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='cohort_sessions'")->fetchColumn();
        $this->assertEquals('cohort_sessions', $table);
    }

    public function testCohortEnrollmentsTableExists(): void
    {
        $table = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='cohort_enrollments'")->fetchColumn();
        $this->assertEquals('cohort_enrollments', $table);
    }

    public function testSessionAttendanceTableExists(): void
    {
        $table = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='session_attendance'")->fetchColumn();
        $this->assertEquals('session_attendance', $table);
    }

    public function testCohortCompletionsTableExists(): void
    {
        $table = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='cohort_completions'")->fetchColumn();
        $this->assertEquals('cohort_completions', $table);
    }

    public function testScormDataTableExists(): void
    {
        $table = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='scorm_data'")->fetchColumn();
        $this->assertEquals('scorm_data', $table);
    }

    public function testFacilitatorsTableExists(): void
    {
        $table = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='facilitators'")->fetchColumn();
        $this->assertEquals('facilitators', $table);
    }

    // ── Enrollment CRUD ─────────────────────────────────────────

    public function testInsertAndRetrieveEnrollment(): void
    {
        $this->db->exec("INSERT INTO enrollments (person_idir, course_id) VALUES ('TEST001', 'COURSE001')");

        $row = $this->db->query("SELECT * FROM enrollments WHERE person_idir = 'TEST001'")->fetch();
        $this->assertEquals('COURSE001', $row['course_id']);
        $this->assertEquals('active', $row['status']);
        $this->assertNotNull($row['enrolled_at']);
    }

    public function testEnrollmentStatusCheckConstraint(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO enrollments (person_idir, course_id, status) VALUES ('TEST001', 'COURSE001', 'invalid')");
    }

    public function testEnrollmentUniqueConstraint(): void
    {
        $this->db->exec("INSERT INTO enrollments (person_idir, course_id) VALUES ('TEST001', 'COURSE001')");
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO enrollments (person_idir, course_id) VALUES ('TEST001', 'COURSE001')");
    }

    public function testEnrollmentForeignKeyPerson(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO enrollments (person_idir, course_id) VALUES ('NONEXISTENT', 'COURSE001')");
    }

    public function testEnrollmentForeignKeyCourse(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO enrollments (person_idir, course_id) VALUES ('TEST001', 'NONEXISTENT')");
    }

    // ── Completions ─────────────────────────────────────────────

    public function testCompletionLinksToEnrollment(): void
    {
        $this->db->exec("INSERT INTO enrollments (person_idir, course_id) VALUES ('TEST001', 'COURSE001')");
        $enrollmentId = $this->db->lastInsertId();

        $this->db->exec("INSERT INTO completions (enrollment_id) VALUES ($enrollmentId)");
        $row = $this->db->query("SELECT * FROM completions WHERE enrollment_id = $enrollmentId")->fetch();

        $this->assertEquals(0, $row['posted_to_elm']);
        $this->assertNotNull($row['completed_at']);
    }

    public function testCompletionUniquePerEnrollment(): void
    {
        $this->db->exec("INSERT INTO enrollments (person_idir, course_id) VALUES ('TEST001', 'COURSE001')");
        $id = $this->db->lastInsertId();
        $this->db->exec("INSERT INTO completions (enrollment_id) VALUES ($id)");

        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO completions (enrollment_id) VALUES ($id)");
    }

    // ── Cohorts ─────────────────────────────────────────────────

    public function testCreateCohort(): void
    {
        $this->db->exec("INSERT INTO cohorts (course_id, name) VALUES ('COURSE001', 'Spring 2026 Cohort')");
        $id = $this->db->lastInsertId();

        $row = $this->db->query("SELECT * FROM cohorts WHERE id = $id")->fetch();
        $this->assertEquals('Spring 2026 Cohort', $row['name']);
        $this->assertEquals('attendance', $row['completion_mode']);
        $this->assertEquals(1, $row['active']);
    }

    public function testCohortCompletionModeCheck(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO cohorts (course_id, name, completion_mode) VALUES ('COURSE001', 'Test', 'invalid')");
    }

    public function testCohortForeignKeyCourse(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO cohorts (course_id, name) VALUES ('NONEXISTENT', 'Test')");
    }

    // ── Cohort sessions ─────────────────────────────────────────

    public function testCreateCohortSession(): void
    {
        $this->db->exec("INSERT INTO cohorts (course_id, name) VALUES ('COURSE001', 'Test Cohort')");
        $cohortId = $this->db->lastInsertId();

        $this->db->exec("INSERT INTO cohort_sessions (cohort_id, name, session_number, session_date) VALUES ($cohortId, 'Week 1', 1, '2026-05-01')");
        $row = $this->db->query("SELECT * FROM cohort_sessions WHERE cohort_id = $cohortId")->fetch();

        $this->assertEquals('Week 1', $row['name']);
        $this->assertEquals(1, $row['session_number']);
    }

    // ── Cohort enrollments ──────────────────────────────────────

    public function testCohortEnrollment(): void
    {
        $this->db->exec("INSERT INTO cohorts (course_id, name) VALUES ('COURSE001', 'Test Cohort')");
        $cohortId = $this->db->lastInsertId();

        $this->db->exec("INSERT INTO cohort_enrollments (cohort_id, person_idir) VALUES ($cohortId, 'TEST001')");
        $row = $this->db->query("SELECT * FROM cohort_enrollments WHERE cohort_id = $cohortId")->fetch();

        $this->assertEquals('TEST001', $row['person_idir']);
        $this->assertEquals('active', $row['status']);
    }

    public function testCohortEnrollmentUniqueConstraint(): void
    {
        $this->db->exec("INSERT INTO cohorts (course_id, name) VALUES ('COURSE001', 'Test')");
        $cohortId = $this->db->lastInsertId();
        $this->db->exec("INSERT INTO cohort_enrollments (cohort_id, person_idir) VALUES ($cohortId, 'TEST001')");

        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO cohort_enrollments (cohort_id, person_idir) VALUES ($cohortId, 'TEST001')");
    }

    public function testCohortEnrollmentStatusCheck(): void
    {
        $this->db->exec("INSERT INTO cohorts (course_id, name) VALUES ('COURSE001', 'Test')");
        $cohortId = $this->db->lastInsertId();

        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO cohort_enrollments (cohort_id, person_idir, status) VALUES ($cohortId, 'TEST001', 'invalid')");
    }

    // ── Session attendance ──────────────────────────────────────

    public function testSessionAttendance(): void
    {
        $this->db->exec("INSERT INTO cohorts (course_id, name) VALUES ('COURSE001', 'Test')");
        $cohortId = $this->db->lastInsertId();
        $this->db->exec("INSERT INTO cohort_sessions (cohort_id, name, session_number) VALUES ($cohortId, 'S1', 1)");
        $sessionId = $this->db->lastInsertId();

        $this->db->exec("INSERT INTO session_attendance (session_id, person_idir, status) VALUES ($sessionId, 'TEST001', 'present')");
        $row = $this->db->query("SELECT * FROM session_attendance WHERE session_id = $sessionId")->fetch();

        $this->assertEquals('present', $row['status']);
    }

    public function testSessionAttendanceStatusCheck(): void
    {
        $this->db->exec("INSERT INTO cohorts (course_id, name) VALUES ('COURSE001', 'Test')");
        $cohortId = $this->db->lastInsertId();
        $this->db->exec("INSERT INTO cohort_sessions (cohort_id, name, session_number) VALUES ($cohortId, 'S1', 1)");
        $sessionId = $this->db->lastInsertId();

        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO session_attendance (session_id, person_idir, status) VALUES ($sessionId, 'TEST001', 'late')");
    }

    public function testSessionAttendanceUnique(): void
    {
        $this->db->exec("INSERT INTO cohorts (course_id, name) VALUES ('COURSE001', 'Test')");
        $cohortId = $this->db->lastInsertId();
        $this->db->exec("INSERT INTO cohort_sessions (cohort_id, name, session_number) VALUES ($cohortId, 'S1', 1)");
        $sessionId = $this->db->lastInsertId();
        $this->db->exec("INSERT INTO session_attendance (session_id, person_idir, status) VALUES ($sessionId, 'TEST001', 'present')");

        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO session_attendance (session_id, person_idir, status) VALUES ($sessionId, 'TEST001', 'absent')");
    }

    // ── SCORM data ──────────────────────────────────────────────

    public function testScormDataLinksToEnrollment(): void
    {
        $this->db->exec("INSERT INTO enrollments (person_idir, course_id) VALUES ('TEST001', 'COURSE001')");
        $enrollmentId = $this->db->lastInsertId();

        $this->db->exec("INSERT INTO scorm_data (enrollment_id, lesson_status, score_raw) VALUES ($enrollmentId, 'completed', 85.5)");
        $row = $this->db->query("SELECT * FROM scorm_data WHERE enrollment_id = $enrollmentId")->fetch();

        $this->assertEquals('completed', $row['lesson_status']);
        $this->assertEquals(85.5, $row['score_raw']);
    }

    public function testScormDataUniquePerEnrollment(): void
    {
        $this->db->exec("INSERT INTO enrollments (person_idir, course_id) VALUES ('TEST001', 'COURSE001')");
        $id = $this->db->lastInsertId();
        $this->db->exec("INSERT INTO scorm_data (enrollment_id) VALUES ($id)");

        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO scorm_data (enrollment_id) VALUES ($id)");
    }

    // ── Facilitators ────────────────────────────────────────────

    public function testFacilitatorAssignment(): void
    {
        $this->db->exec("INSERT INTO cohorts (course_id, name) VALUES ('COURSE001', 'Test')");
        $cohortId = $this->db->lastInsertId();

        $this->db->exec("INSERT INTO facilitators (person_idir, cohort_id) VALUES ('TEST001', $cohortId)");
        $row = $this->db->query("SELECT * FROM facilitators WHERE cohort_id = $cohortId")->fetch();

        $this->assertEquals('TEST001', $row['person_idir']);
    }

    public function testFacilitatorUniqueConstraint(): void
    {
        $this->db->exec("INSERT INTO cohorts (course_id, name) VALUES ('COURSE001', 'Test')");
        $cohortId = $this->db->lastInsertId();
        $this->db->exec("INSERT INTO facilitators (person_idir, cohort_id) VALUES ('TEST001', $cohortId)");

        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO facilitators (person_idir, cohort_id) VALUES ('TEST001', $cohortId)");
    }

    // ── Audit triggers ──────────────────────────────────────────

    public function testEnrollmentAuditOnInsert(): void
    {
        $this->db->exec("INSERT INTO enrollments (person_idir, course_id) VALUES ('TEST001', 'COURSE001')");

        $row = $this->db->query("SELECT * FROM audit_log WHERE entity_type = 'enrollments' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertEquals('enrollments.inserted', $row['event_type']);
        $this->assertEquals('insert', $row['action']);

        $ctx = json_decode($row['context_json'], true);
        $this->assertEquals('TEST001', $ctx['person_idir']);
        $this->assertEquals('COURSE001', $ctx['course_id']);
    }

    public function testEnrollmentAuditOnUpdate(): void
    {
        $this->db->exec("INSERT INTO enrollments (person_idir, course_id) VALUES ('TEST001', 'COURSE001')");
        $id = $this->db->lastInsertId();
        $this->db->exec("DELETE FROM audit_log");

        $this->db->prepare("UPDATE enrollments SET status = ? WHERE id = ?")->execute(['completed', $id]);

        $row = $this->db->query("SELECT * FROM audit_log WHERE entity_type = 'enrollments' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertEquals('update', $row['action']);

        $changes = json_decode($row['changes_json'], true);
        $this->assertEquals('active', $changes['status']['old']);
        $this->assertEquals('completed', $changes['status']['new']);
    }

    public function testCohortAuditOnInsert(): void
    {
        $this->db->exec("INSERT INTO cohorts (course_id, name) VALUES ('COURSE001', 'Audit Test Cohort')");

        $row = $this->db->query("SELECT * FROM audit_log WHERE entity_type = 'cohorts' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertEquals('cohorts.inserted', $row['event_type']);

        $ctx = json_decode($row['context_json'], true);
        $this->assertEquals('Audit Test Cohort', $ctx['name']);
    }

    public function testEnrollmentAuditOnDelete(): void
    {
        $this->db->exec("INSERT INTO enrollments (person_idir, course_id) VALUES ('TEST001', 'COURSE001')");
        $id = $this->db->lastInsertId();
        $this->db->exec("DELETE FROM audit_log");

        $this->db->exec("DELETE FROM enrollments WHERE id = $id");

        $row = $this->db->query("SELECT * FROM audit_log WHERE entity_type = 'enrollments' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertEquals('delete', $row['action']);

        $ctx = json_decode($row['context_json'], true);
        $this->assertEquals('TEST001', $ctx['person_idir']);
    }
}
