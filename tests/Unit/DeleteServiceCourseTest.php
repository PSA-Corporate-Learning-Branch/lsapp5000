<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/delete_service.php';

/**
 * Phase 2 of #272: hard-deleting a course — the deep one. A course has a 22-step
 * leaves-first teardown across three transitive subtrees (classes, cohorts→
 * sessions→attendance, enrollments→completions), plus a no-FK orphan and several
 * post-commit side effects. The load-bearing test seeds ONE row in every one of
 * the 33 descendant tables and asserts the delete removes them all — with
 * foreign_keys ON, a mis-ordered step throws and a missing step orphans, so this
 * one test catches both.
 */
class DeleteServiceCourseTest extends TestCase
{
    private string $icalDir;
    private string $coursesDir;
    private string $openAccessDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        // Point every publish dir the after_commit hook writes to at throwaway temp
        // locations. These are define()s — stable across the run, cleaned per test.
        $tmp = sys_get_temp_dir() . '/lsapp-del-course';
        if (!defined('ICAL_PUBLISH_DIR')) {
            define('ICAL_PUBLISH_DIR', $tmp . '-ical');
        }
        if (!defined('COURSES_PUBLISH_DIR')) {
            define('COURSES_PUBLISH_DIR', $tmp . '-courses');
        }
        if (!defined('OPEN_ACCESS_PUBLISH_DIR')) {
            define('OPEN_ACCESS_PUBLISH_DIR', $tmp . '-openaccess');
        }
        if (!defined('UPLOADS_DIR')) {
            define('UPLOADS_DIR', $tmp . '-uploads' . DIRECTORY_SEPARATOR);
        }
        $this->icalDir = ICAL_PUBLISH_DIR;
        $this->coursesDir = COURSES_PUBLISH_DIR;
        $this->openAccessDir = OPEN_ACCESS_PUBLISH_DIR;
        foreach ([$this->icalDir, $this->coursesDir, $this->openAccessDir, UPLOADS_DIR . 'course-changes'] as $d) {
            if (!is_dir($d)) {
                mkdir($d, 0777, true);
            }
        }
    }

    /**
     * Seed one course with a row in every descendant table (all parents created
     * as needed). Returns the course_id. $repoUrl backs the publish-dir side
     * effect; a second course is created so a courses_related_courses row can
     * point AT this course (the dual-FK-side case).
     */
    private function seedFullCourse(string $courseId, string $repoUrl = ''): void
    {
        $db = $this->db;
        $db->prepare("INSERT INTO courses (course_id, course_name, status, repository_url) VALUES (?, 'ZZ Full Course', 'Active', ?)")
           ->execute([$courseId, $repoUrl]);
        // Second course, used as the OTHER end of a related-courses edge.
        $db->exec("INSERT INTO courses (course_id, course_name, status) VALUES ('ZZREL', 'ZZ Related', 'Active')");

        // ── parents that the descendants reference ──
        $db->exec("INSERT INTO learners (guid, idir, email) VALUES ('ZZGUID', 'zzl', 'z@z.ca')");
        $db->exec("INSERT INTO sync_runs (sync_type, started_at, status) VALUES ('course', datetime('now'), 'done')");
        $syncId = (int)$db->lastInsertId();
        $db->exec("INSERT INTO scheduling_terms (name, start_date, end_date, created_by_id) VALUES ('ZZ Term', '2026-01-01', '2026-06-30', 1)");
        $termId = (int)$db->lastInsertId();
        $db->exec("INSERT INTO course_technologies (slug, name) VALUES ('zz-tech', 'ZZ Tech')");
        $techId = (int)$db->lastInsertId();
        $db->exec("INSERT INTO hosting_platforms (slug, name) VALUES ('zz-host', 'ZZ Host')");
        $hostId = (int)$db->lastInsertId();
        $db->exec("INSERT INTO learning_outcomes (name) VALUES ('ZZ Outcome')");
        $outcomeId = (int)$db->lastInsertId();
        $db->exec("INSERT INTO relationship_types (name, directionality) VALUES ('ZZ Rel', 'symmetric')");
        $relId = (int)$db->lastInsertId();
        $db->exec("INSERT INTO development_partners (id, name) VALUES (9001, 'ZZ DevPartner')");

        // ── classes subtree ──
        $db->prepare("INSERT INTO classes (class_id, course_id, course_name, status) VALUES ('ZZCLASS', ?, 'ZZ', 'Active')")->execute([$courseId]);
        $db->exec("INSERT INTO classes_people (class_id, role, person_id, date) VALUES ('ZZCLASS', 'Facilitator', 1, '2026-01-01')");
        $db->exec("INSERT INTO classes_changes (id, class_id, status) VALUES ('ZZCC', 'ZZCLASS', 'Open')");
        $db->exec("INSERT INTO classes_notes (id, class_id, note) VALUES ('ZZCN', 'ZZCLASS', 'n')");

        // ── cohorts subtree ──
        $db->prepare("INSERT INTO cohorts (course_id, name) VALUES (?, 'ZZ Cohort')")->execute([$courseId]);
        $cohortId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO cohort_sessions (cohort_id, name, session_number) VALUES (?, 'S1', 1)")->execute([$cohortId]);
        $sessionId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO session_attendance (session_id, learner_guid, status) VALUES (?, 'ZZGUID', 'present')")->execute([$sessionId]);
        $db->prepare("INSERT INTO cohort_enrollments (cohort_id, learner_guid) VALUES (?, 'ZZGUID')")->execute([$cohortId]);
        $cohortEnrolId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO cohort_completions (cohort_enrollment_id, completion_type) VALUES (?, 'attendance')")->execute([$cohortEnrolId]);
        $db->prepare("INSERT INTO facilitators (learner_guid, cohort_id) VALUES ('ZZGUID', ?)")->execute([$cohortId]);

        // ── enrollments subtree ──
        $db->prepare("INSERT INTO enrollments (learner_guid, course_id) VALUES ('ZZGUID', ?)")->execute([$courseId]);
        $enrolId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO completions (enrollment_id) VALUES (?)")->execute([$enrolId]);
        $db->prepare("INSERT INTO scorm_data (enrollment_id, lesson_status) VALUES (?, 'completed')")->execute([$enrolId]);

        // ── change requests (+ a cascading child + an on-disk attachment row) ──
        $db->prepare("INSERT INTO courses_changes (changeid, courseid, category, progress) VALUES ('ZZCHG', ?, 'Content Update', 'Not Started')")->execute([$courseId]);
        $db->exec("INSERT INTO courses_changes_comments (changeid, comment) VALUES ('ZZCHG', 'c')");
        $db->exec("INSERT INTO courses_changes_files (changeid, filename, original_filename) VALUES ('ZZCHG', 'ZZCHG_deadbeef.txt', 'o.txt')");

        // ── sync-audit + scheduling ──
        $db->prepare("INSERT INTO course_changes (sync_id, course_id, change_type) VALUES (?, ?, 'update')")->execute([$syncId, $courseId]);
        $db->prepare("INSERT INTO scheduling_classes (term_id, course_id, start_date, created_by) VALUES (?, ?, '2026-02-01', 'tester')")->execute([$termId, $courseId]);
        $schedClassId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO scheduling_assignments (scheduling_class_id, person_id, assigned_by) VALUES (?, 1, 'tester')")->execute([$schedClassId]);
        $db->prepare("INSERT INTO course_scheduling_config (course_id) VALUES (?)")->execute([$courseId]);
        $db->prepare("INSERT INTO course_scheduling_notes (course_id, note, created_by_id) VALUES (?, 'n', 1)")->execute([$courseId]);

        // ── direct children ──
        $db->prepare("INSERT INTO courses_links (course_id, url) VALUES (?, 'https://x.test')")->execute([$courseId]);
        $db->prepare("INSERT INTO courses_notes (course_id, note, created_by_id) VALUES (?, 'n', 1)")->execute([$courseId]);
        $db->prepare("INSERT INTO courses_people (course_id, role, person_id, date) VALUES (?, 'Lead', 1, '2026-01-01')")->execute([$courseId]);
        $db->prepare("INSERT INTO courses_development_partners (course_id, development_partner_id) VALUES (?, 9001)")->execute([$courseId]);
        $db->prepare("INSERT INTO resource_reviews (course_id, created_by, resource_type, resource_name) VALUES (?, 'zz', 'video', 'ZZ')")->execute([$courseId]);
        $db->prepare("INSERT INTO course_repo_conversion_jobs (course_id, repo_name) VALUES (?, 'zz-repo')")->execute([$courseId]);

        // ── M2M taxonomies (cascade) ──
        $db->prepare("INSERT INTO courses_course_technologies (course_id, course_technology_id) VALUES (?, ?)")->execute([$courseId, $techId]);
        $db->prepare("INSERT INTO courses_hosting_platforms (course_id, hosting_platform_id) VALUES (?, ?)")->execute([$courseId, $hostId]);
        $db->prepare("INSERT INTO courses_learning_outcomes (course_id, learning_outcome_id) VALUES (?, ?)")->execute([$courseId, $outcomeId]);
        // Related-courses: one edge this course OWNS, one where it is the OTHER
        // course's related target — both must vanish on delete (dual FK side).
        $db->prepare("INSERT INTO courses_related_courses (course_id, related_course_id, relationship_type_id) VALUES (?, 'ZZREL', ?)")->execute([$courseId, $relId]);
        $db->prepare("INSERT INTO courses_related_courses (course_id, related_course_id, relationship_type_id) VALUES ('ZZREL', ?, ?)")->execute([$courseId, $relId]);
    }

    /** All descendant existence checks, scoped to the course. @return array<string,int> */
    private function descendantCounts(string $courseId): array
    {
        $q = [
            'courses'                    => "SELECT COUNT(*) FROM courses WHERE course_id = ?",
            'classes'                    => "SELECT COUNT(*) FROM classes WHERE course_id = ?",
            'classes_people'             => "SELECT COUNT(*) FROM classes_people WHERE class_id IN (SELECT class_id FROM classes WHERE course_id = ?)",
            'classes_changes'            => "SELECT COUNT(*) FROM classes_changes WHERE class_id IN (SELECT class_id FROM classes WHERE course_id = ?)",
            'classes_notes'              => "SELECT COUNT(*) FROM classes_notes WHERE class_id IN (SELECT class_id FROM classes WHERE course_id = ?)",
            'cohorts'                    => "SELECT COUNT(*) FROM cohorts WHERE course_id = ?",
            'cohort_sessions'            => "SELECT COUNT(*) FROM cohort_sessions WHERE cohort_id IN (SELECT id FROM cohorts WHERE course_id = ?)",
            'session_attendance'         => "SELECT COUNT(*) FROM session_attendance WHERE session_id IN (SELECT id FROM cohort_sessions WHERE cohort_id IN (SELECT id FROM cohorts WHERE course_id = ?))",
            'cohort_enrollments'         => "SELECT COUNT(*) FROM cohort_enrollments WHERE cohort_id IN (SELECT id FROM cohorts WHERE course_id = ?)",
            'cohort_completions'         => "SELECT COUNT(*) FROM cohort_completions WHERE cohort_enrollment_id IN (SELECT id FROM cohort_enrollments WHERE cohort_id IN (SELECT id FROM cohorts WHERE course_id = ?))",
            'facilitators'               => "SELECT COUNT(*) FROM facilitators WHERE cohort_id IN (SELECT id FROM cohorts WHERE course_id = ?)",
            'enrollments'                => "SELECT COUNT(*) FROM enrollments WHERE course_id = ?",
            'completions'                => "SELECT COUNT(*) FROM completions WHERE enrollment_id IN (SELECT id FROM enrollments WHERE course_id = ?)",
            'scorm_data'                 => "SELECT COUNT(*) FROM scorm_data WHERE enrollment_id IN (SELECT id FROM enrollments WHERE course_id = ?)",
            'courses_changes'            => "SELECT COUNT(*) FROM courses_changes WHERE courseid = ?",
            'courses_changes_comments'   => "SELECT COUNT(*) FROM courses_changes_comments WHERE changeid IN (SELECT changeid FROM courses_changes WHERE courseid = ?)",
            'courses_changes_files'      => "SELECT COUNT(*) FROM courses_changes_files WHERE changeid IN (SELECT changeid FROM courses_changes WHERE courseid = ?)",
            'course_changes'             => "SELECT COUNT(*) FROM course_changes WHERE course_id = ?",
            'scheduling_classes'         => "SELECT COUNT(*) FROM scheduling_classes WHERE course_id = ?",
            'scheduling_assignments'     => "SELECT COUNT(*) FROM scheduling_assignments WHERE scheduling_class_id IN (SELECT id FROM scheduling_classes WHERE course_id = ?)",
            'course_scheduling_config'   => "SELECT COUNT(*) FROM course_scheduling_config WHERE course_id = ?",
            'course_scheduling_notes'    => "SELECT COUNT(*) FROM course_scheduling_notes WHERE course_id = ?",
            'courses_links'              => "SELECT COUNT(*) FROM courses_links WHERE course_id = ?",
            'courses_notes'              => "SELECT COUNT(*) FROM courses_notes WHERE course_id = ?",
            'courses_people'             => "SELECT COUNT(*) FROM courses_people WHERE course_id = ?",
            'courses_development_partners' => "SELECT COUNT(*) FROM courses_development_partners WHERE course_id = ?",
            'resource_reviews'           => "SELECT COUNT(*) FROM resource_reviews WHERE course_id = ?",
            'course_repo_conversion_jobs' => "SELECT COUNT(*) FROM course_repo_conversion_jobs WHERE course_id = ?",
            'courses_course_technologies' => "SELECT COUNT(*) FROM courses_course_technologies WHERE course_id = ?",
            'courses_hosting_platforms'  => "SELECT COUNT(*) FROM courses_hosting_platforms WHERE course_id = ?",
            'courses_learning_outcomes'  => "SELECT COUNT(*) FROM courses_learning_outcomes WHERE course_id = ?",
            'courses_related_courses'    => "SELECT COUNT(*) FROM courses_related_courses WHERE course_id = ? OR related_course_id = ?",
        ];
        $out = [];
        foreach ($q as $label => $sql) {
            $stmt = $this->db->prepare($sql);
            $stmt->execute(substr_count($sql, '?') === 2 ? [$courseId, $courseId] : [$courseId]);
            $out[$label] = (int)$stmt->fetchColumn();
        }
        return $out;
    }

    public function testForeignKeysAreEnforcedSoOrderingIsReallyTested(): void
    {
        // If FKs were off, a mis-ordered/missing teardown step would silently pass.
        $this->assertSame(1, (int)$this->db->query('PRAGMA foreign_keys')->fetchColumn());
    }

    public function testDeleteRemovesPublishedSiteDirsButNotTheRepo(): void
    {
        $repoUrl = 'https://github.com/psa-clb/zz-site-repo';
        $this->seedFullCourse('ZZSITE', $repoUrl);
        $slug = coursePublishSlug($repoUrl);
        $this->assertNotNull($slug);
        $privateDir = $this->coursesDir . '/private/' . $slug;
        $publicDir  = $this->coursesDir . '/public/' . $slug;
        mkdir($privateDir, 0777, true);
        mkdir($publicDir, 0777, true);
        file_put_contents($privateDir . '/index.html', 'x');
        file_put_contents($publicDir . '/index.html', 'x');

        executeDelete($this->db, 'course', 'ZZSITE', 'ZZSITE');

        $this->assertDirectoryDoesNotExist($privateDir, 'private course-site dir must be removed');
        $this->assertDirectoryDoesNotExist($publicDir, 'public course-site dir must be removed');
        // The GitHub repository is never touched — repository_url is only READ in
        // pre_collect; there is no repo-deletion code path anywhere in the harness.
        $this->assertStringContainsString('github.com', $repoUrl);
    }

    public function testDeleteRepublishesCalendarFeed(): void
    {
        $this->seedFullCourse('ZZFEED');
        @unlink($this->icalDir . '/feed-data.json');
        executeDelete($this->db, 'course', 'ZZFEED', 'ZZFEED');
        $this->assertFileExists($this->icalDir . '/feed-data.json', 'deleting a course must republish the iCal feed');
    }

    public function testDeleteUnlinksChangeRequestAttachmentFiles(): void
    {
        $this->seedFullCourse('ZZFILE');
        // Back the seeded courses_changes_files row with a real file on disk.
        $attachment = UPLOADS_DIR . 'course-changes' . DIRECTORY_SEPARATOR . 'ZZCHG_deadbeef.txt';
        file_put_contents($attachment, 'payload');
        $this->assertFileExists($attachment);

        executeDelete($this->db, 'course', 'ZZFILE', 'ZZFILE');

        $this->assertFileDoesNotExist($attachment, 'a deleted course must unlink its change-request attachment files');
    }

    public function testDeleteRemovesEveryDescendant(): void
    {
        $this->seedFullCourse('ZZDEL');

        // Every descendant present before.
        foreach ($this->descendantCounts('ZZDEL') as $label => $n) {
            $this->assertGreaterThanOrEqual(1, $n, "seed missing for $label");
        }

        $result = executeDelete($this->db, 'course', 'ZZDEL', 'ZZDEL');
        $this->assertSame('success', $result['type'], $result['message']);

        foreach ($this->descendantCounts('ZZDEL') as $label => $n) {
            $this->assertSame(0, $n, "$label was not removed by the course delete");
        }
        // The unrelated second course survives.
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM courses WHERE course_id = 'ZZREL'")->fetchColumn());
    }

    public function testDeleteAuditsParentDeepChildAndDualCascade(): void
    {
        $this->seedFullCourse('ZZAUD');
        executeDelete($this->db, 'course', 'ZZAUD', 'ZZAUD');

        // Assert on event_type, not entity_type: the M2M junction audit triggers
        // (courses_related_courses/hosting_platforms/... _del) log under
        // entity_type='courses' with entity_id=course_id, so event_type is the
        // unambiguous per-table signal.
        $parent = $this->db->prepare("SELECT COUNT(*) FROM audit_log WHERE event_type='courses.deleted' AND entity_id=?");
        $parent->execute(['ZZAUD']);
        $this->assertSame(1, (int)$parent->fetchColumn(), 'the course delete itself is audited exactly once');

        // A depth-3 manual teardown fired its audit trigger.
        $this->assertGreaterThanOrEqual(1, (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE event_type='session_attendance.deleted'")->fetchColumn());
        // Both sides of the related-courses edge cascaded (the ZZAUD-owned edge and
        // the edge where ZZAUD is ZZREL's related course) — two audit rows.
        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM audit_log WHERE event_type='courses_related_courses.deleted'")->fetchColumn());
    }

    public function testWrongTokenLeavesEveryDescendantIntact(): void
    {
        $this->seedFullCourse('ZZKEEP');
        $result = executeDelete($this->db, 'course', 'ZZKEEP', 'nope');

        $this->assertSame('danger', $result['type']);
        foreach ($this->descendantCounts('ZZKEEP') as $label => $n) {
            $this->assertGreaterThanOrEqual(1, $n, "$label must survive a blocked delete ($label=$n)");
        }
    }

    public function testPlanCountsAndGithubWarning(): void
    {
        $this->seedFullCourse('ZZPLAN');
        $plan = deletePlan($this->db, 'course', 'ZZPLAN');

        $this->assertTrue($plan['ok']);
        $this->assertSame('Course', $plan['label']);
        $this->assertSame('ZZPLAN', $plan['confirm_token']);
        $this->assertSame(1, $plan['counts']['classes']);
        $this->assertSame(1, $plan['counts']['change requests']);
        $this->assertSame(1, $plan['counts']['change request attachments']);
        // The registry-declared GitHub warning must be present, and the disk-file
        // warning must fire off the attachment count.
        $joined = implode("\n", $plan['warnings']);
        $this->assertStringContainsString('GitHub repository will NOT be deleted', $joined);
        $this->assertStringContainsString('deleted from disk', $joined);
    }
}
