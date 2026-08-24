<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/curriculum_dashboard_service.php';

/**
 * Tests for the read-only Catalog Manager dashboard data providers.
 */
class CurriculumDashboardServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    /**
     * Seed a controlled catalog: people, courses with varied gaps, partners,
     * partner contacts, resource reviews, and change requests.
     */
    private function seed(): void
    {
        $this->db->exec("
            INSERT INTO people (id, idir, name, preferred_name, last_name, status, role_level) VALUES
            (1, 'jdoe', 'Jane Doe', 'Jane', 'Doe', 'Active', 1),
            (2, 'bsmith', 'Bob Smith', 'Bob', 'Smith', 'Active', 0);
        ");

        // Fully-tagged active course WITH steward, repo, description (the 'good' one).
        $this->db->exec("
            INSERT INTO courses
                (course_id, status, course_name, topic_id, audience_id, delivery_method_id, platform,
                 repository_url, course_description, modified_at, modified_by_person_id, completion_model)
            VALUES
                ('GOOD1', 'Active', 'Complete Course', 1, 1, 1, 'Moodle',
                 'https://github.com/org/good1', 'A full description.', '2026-06-01 09:00:00', 1, 'undefined');
        ");

        // Active course missing topic + platform, no steward, no repo, no description.
        $this->db->exec("
            INSERT INTO courses
                (course_id, status, course_name, topic_id, audience_id, delivery_method_id, platform,
                 repository_url, course_description, modified_at, completion_model)
            VALUES
                ('GAP1', 'Active', 'Gappy Course', NULL, 1, 1, '',
                 '', NULL, '2024-01-01 09:00:00', 'undefined');
        ");

        // Active course missing only delivery method; has steward + repo.
        $this->db->exec("
            INSERT INTO courses
                (course_id, status, course_name, topic_id, audience_id, delivery_method_id, platform,
                 repository_url, course_description, modified_at)
            VALUES
                ('GAP2', 'Active', 'Half Course', 1, 1, NULL, 'Brightspace',
                 'https://github.com/org/gap2', 'desc', '2026-05-20 09:00:00');
        ");

        // External-partner active course without a steward. It must not count
        // as Corporate Learning Branch steward work.
        $this->db->exec("
            INSERT INTO courses
                (course_id, status, course_name, topic_id, audience_id, delivery_method_id, platform,
                 repository_url, course_description, modified_at)
            VALUES
                ('EXT1', 'Active', 'External Course', 1, 1, 1, 'Moodle',
                 'https://github.com/org/ext1', 'External description.', '2026-05-10 09:00:00');
        ");

        // Requested course awaiting approval.
        $this->db->exec("
            INSERT INTO courses
                (course_id, status, course_name, requested, requested_by_person_id)
            VALUES
                ('REQ1', 'Requested', 'Pending Course', '2026-06-05 12:00:00', 2);
        ");

        // Draft course (edited earlier than the active ones).
        $this->db->exec("
            INSERT INTO courses (course_id, status, course_name, modified_at)
            VALUES ('DRAFT1', 'Draft', 'Draft Course', '2026-04-01 09:00:00');
        ");

        // Inactive course missing everything — must be excluded from active-only widgets.
        $this->db->exec("
            INSERT INTO courses (course_id, status, course_name, topic_id, repository_url)
            VALUES ('OLD1', 'Inactive', 'Retired Course', NULL, '');
        ");

        // Stewards: GOOD1 active steward, GAP2 active steward, GAP1 has an ENDED steward only.
        $this->db->exec("
            INSERT INTO courses_people (course_id, role, person_id, date, ended_at) VALUES
            ('GOOD1', 'Course Steward', 1, '2025-01-01', NULL),
            ('GAP2',  'Course Steward', 2, '2025-01-01', NULL),
            ('GAP1',  'Course Steward', 1, '2024-01-01', '2025-06-01'),
            ('GAP1',  'Developer', 2, '2024-01-01', NULL);
        ");

        // Partners (ids ascending = creation order).
        $this->db->exec("
            INSERT INTO partners (id, name, slug, status) VALUES
            (9, 'PSA Corporate Learning Branch', 'psa-clb', 'active'),
            (10, 'Alpha Partner', 'alpha', 'active'),
            (11, 'Beta Partner', 'beta', 'active'),
            (12, 'Gamma Partner', 'gamma', 'inactive');
        ");
        $this->db->exec("
            UPDATE courses SET learninghub_partner_id = 11 WHERE course_id = 'GOOD1';
            UPDATE courses SET learninghub_partner_id = 9 WHERE course_id = 'GAP1';
            UPDATE courses SET learninghub_partner_id = 10 WHERE course_id = 'EXT1';
        ");

        // Partner contacts (administrators). Identity lives on `people` since
        // #453 phase 3b, so each contact must resolve to a person — an unlinked
        // contact grants nothing and is no longer displayed anywhere.
        $this->db->exec("
            INSERT INTO people (id, idir, name, email, title, status, role_level, account_type) VALUES
            (30, 'cadmin', 'Carol Admin', 'carol@x.ca', 'Lead', 'Active', 0, 'partner'),
            (31, 'dcontact', 'Dan Contact', 'dan@x.ca', 'Coord', 'Active', 0, 'partner');
        ");
        $this->db->exec("
            INSERT INTO partner_contacts (id, partner_id, person_id, role, added_at) VALUES
            (100, 10, 30, 'Administrator', '2026-06-01 10:00:00'),
            (101, 11, 31, 'Contact', '2026-06-07 10:00:00');
        ");

        // Resource reviews: one open, one completed.
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, status, created_by, resource_type, resource_name, course_id, created_at)
            VALUES
                ('RR1', 'Draft', 'jdoe', 'Course', 'Open Review', 'GOOD1', '2026-06-04 08:00:00'),
                ('RR2', 'Completed', 'jdoe', 'Course', 'Done Review', 'GAP2', '2026-05-01 08:00:00');
        ");

        // Change requests across the lifecycle.
        $this->db->exec("
            INSERT INTO courses_changes
                (changeid, courseid, category, scope, urgent, progress, approval_status, assign_to_id, date_created, date_modified)
            VALUES
                ('CR1', 'GOOD1', 'Content', 'Minor', 1, 'In Progress', 'Pending', 1, 1717000000, 1717500000),
                ('CR2', 'GAP1',  'Content', 'Major', 0, 'Not Started', '', 1, 1717000000, 1717100000),
                ('CR3', 'GAP2',  'Metadata', 'Minor', 0, 'Closed', 'Approved', NULL, 1716000000, 1716100000),
                ('CR4', 'GOOD1', 'Content', 'Moderate', 0, 'In Review', 'Approved', NULL, 1717200000, 1717300000);
        ");
    }

    public function testDashboardStats(): void
    {
        $s = cmDashboardStats($this->db);

        $this->assertSame(4, $s['active_courses']); // GOOD1, GAP1, GAP2, EXT1
        $this->assertSame(1, $s['needing_review']); // REQ1
        $this->assertSame(1, $s['draft_courses']); // DRAFT1
        $this->assertSame(2, $s['missing_taxonomy']); // GAP1, GAP2
        $this->assertSame(1, $s['missing_steward']); // GAP1 only; external EXT1 is out of scope
        $this->assertSame(1, $s['without_repo']); // GAP1 (empty); GOOD1+GAP2 have repos
        $this->assertSame(1, $s['missing_description']); // GAP1 (NULL description)
        $this->assertSame(1, $s['stale']); // GAP1 (edited 2024); the others edited 2026
        $this->assertSame(3, $s['open_change_requests']); // CR1, CR2, CR4
        $this->assertSame(1, $s['urgent_change_requests']); // CR1
        $this->assertSame(1, $s['open_resource_reviews']); // RR1
    }

    public function testTaxonomyCoverage(): void
    {
        $cov = [];
        foreach (cmTaxonomyCoverage($this->db) as $row) {
            $cov[$row['key']] = $row;
        }

        // All eight dimensions, in display order; optional flags on the context ones.
        $this->assertSame(
            ['topic', 'audience', 'delivery', 'platform', 'completion', 'outcomes', 'hosting', 'technology'],
            array_keys($cov)
        );
        $this->assertFalse($cov['completion']['optional']);
        $this->assertFalse($cov['outcomes']['optional']);
        $this->assertTrue($cov['hosting']['optional']);
        $this->assertTrue($cov['technology']['optional']);

        // Drill-down link targets: outcomes are managed on the course page (the
        // create-on-add picker), everything else on the edit form.
        $this->assertSame('course', $cov['outcomes']['url']);
        $this->assertSame('edit', $cov['topic']['url']);

        // Core dimensions over 4 active courses (GOOD1, GAP1, GAP2, EXT1).
        $this->assertSame(4, $cov['topic']['applicable']); // core => every active course
        $this->assertSame(1, $cov['topic']['missing']);    // GAP1
        $this->assertSame(0, $cov['audience']['missing']);
        $this->assertSame(1, $cov['delivery']['missing']); // GAP2
        $this->assertSame(1, $cov['platform']['missing']); // GAP1
        $this->assertSame(4, $cov['completion']['missing']); // all default to 'undefined'
        $this->assertSame(4, $cov['outcomes']['applicable']);
        $this->assertSame(4, $cov['outcomes']['missing']); // none seeded with outcomes

        // Optional dimensions only count non-classroom courses (GOOD1, GAP1, EXT1 are
        // delivery 1 = blended; GAP2 has no delivery method so it's excluded).
        $this->assertSame(3, $cov['hosting']['applicable']);
        $this->assertSame(3, $cov['hosting']['missing']);
        $this->assertSame(3, $cov['technology']['applicable']);
        $this->assertSame(3, $cov['technology']['missing']);
    }

    public function testCoursesMissingTaxonomyTerm(): void
    {
        $this->assertSame(['GAP1'], array_column(cmCoursesMissingTaxonomyTerm($this->db, 'topic'), 'course_id'));
        $this->assertSame(['GAP2'], array_column(cmCoursesMissingTaxonomyTerm($this->db, 'delivery'), 'course_id'));
        $this->assertSame(['GAP1'], array_column(cmCoursesMissingTaxonomyTerm($this->db, 'platform'), 'course_id'));

        // Inactive courses are excluded; an unknown term returns [].
        $this->assertNotContains('OLD1', array_column(cmCoursesMissingTaxonomyTerm($this->db, 'completion'), 'course_id'));
        $this->assertSame([], cmCoursesMissingTaxonomyTerm($this->db, 'not-a-dimension'));
    }

    public function testLearningOutcomesDimension(): void
    {
        // Every active course starts without outcomes; attaching one clears the gap.
        $missing = array_column(cmCoursesMissingTaxonomyTerm($this->db, 'outcomes', 500), 'course_id');
        $this->assertContains('GOOD1', $missing);
        $this->assertContains('GAP1', $missing);
        $this->assertNotContains('OLD1', $missing, 'inactive courses are excluded');

        $this->db->exec("INSERT INTO learning_outcomes (id, name, slug) VALUES (1, 'Be privacy aware', 'be-privacy-aware')");
        $this->db->exec("INSERT INTO courses_learning_outcomes (course_id, learning_outcome_id, display_order) VALUES ('GOOD1', 1, 10)");

        $missing = array_column(cmCoursesMissingTaxonomyTerm($this->db, 'outcomes', 500), 'course_id');
        $this->assertNotContains('GOOD1', $missing);
        $this->assertContains('GAP1', $missing);

        $cov = [];
        foreach (cmTaxonomyCoverage($this->db) as $row) {
            $cov[$row['key']] = $row;
        }
        $this->assertSame(3, $cov['outcomes']['missing']);
        $this->assertSame(4, $cov['outcomes']['applicable']);
    }

    public function testOptionalTaxonomyTermsRespectExpectedRules(): void
    {
        // A classroom course -> neither hosting platform nor course technology is
        // expected -> not flagged. A non-classroom (eLearning) course -> both are.
        $this->db->exec("INSERT INTO courses (course_id, status, course_name, delivery_method_id) VALUES ('CLASS1', 'Active', 'Classroom Course', 3)");
        $this->db->exec("INSERT INTO courses (course_id, status, course_name, delivery_method_id) VALUES ('ONLINE1', 'Active', 'Online Course', 6)");

        foreach (['technology', 'hosting'] as $term) {
            $missing = array_column(cmCoursesMissingTaxonomyTerm($this->db, $term, 500), 'course_id');
            $this->assertNotContains('CLASS1', $missing, "Classroom course is not flagged for missing $term");
            $this->assertContains('ONLINE1', $missing, "Non-classroom course with no $term is flagged");
        }

        // Linking a technology / hosting platform clears the respective gap.
        $techId = (int)$this->db->query("SELECT id FROM course_technologies LIMIT 1")->fetchColumn();
        $this->db->exec("INSERT INTO courses_course_technologies (course_id, course_technology_id) VALUES ('ONLINE1', {$techId})");
        $this->assertNotContains('ONLINE1', array_column(cmCoursesMissingTaxonomyTerm($this->db, 'technology', 500), 'course_id'));

        $hostId = (int)$this->db->query("SELECT id FROM hosting_platforms LIMIT 1")->fetchColumn();
        $this->db->exec("INSERT INTO courses_hosting_platforms (course_id, hosting_platform_id) VALUES ('ONLINE1', {$hostId})");
        $this->assertNotContains('ONLINE1', array_column(cmCoursesMissingTaxonomyTerm($this->db, 'hosting', 500), 'course_id'));
    }

    public function testCoursesNeedingReview(): void
    {
        $rows = cmCoursesNeedingReview($this->db);

        $this->assertCount(1, $rows);
        $this->assertSame('REQ1', $rows[0]['course_id']);
        $this->assertSame('Bob Smith', $rows[0]['requested_by_name']);
        $this->assertSame('2026-06-05 12:00:00', $rows[0]['requested']);
    }

    public function testRecentlyChangedCourses(): void
    {
        $rows = cmRecentlyChangedCourses($this->db, 5);

        // Newest modified_at first; GOOD1 (2026-06-01) is the most recent edit.
        $this->assertSame('GOOD1', $rows[0]['course_id']);
        $this->assertSame('Jane Doe', $rows[0]['modified_by_name']);
        // Ordering is strictly descending by modified_at.
        $dates = array_column($rows, 'modified_at');
        $sorted = $dates;
        rsort($sorted);
        $this->assertSame($sorted, $dates);
    }

    public function testRecentPartners(): void
    {
        $rows = cmRecentPartners($this->db, 10);

        // Highest id (most recent) first.
        $this->assertSame(12, (int)$rows[0]['id']);
        $this->assertSame(11, (int)$rows[1]['id']);
        $this->assertSame(10, (int)$rows[2]['id']);

        $beta = array_values(array_filter($rows, static fn ($r) => (int)$r['id'] === 11))[0];
        $this->assertSame(1, (int)$beta['course_count']); // GOOD1 tied to partner 11
    }

    public function testRecentPartnerAdmins(): void
    {
        $this->db->exec("UPDATE people SET preferred_name = 'Danny', last_name = 'Contact' WHERE id = 31");
        $rows = cmRecentPartnerAdmins($this->db, 10);

        // Dan added 06-07 is newer than Carol added 06-01.
        $this->assertSame('Danny Contact', $rows[0]['name']);
        $this->assertSame('Beta Partner', $rows[0]['partner_name']);
        $this->assertSame('Carol Admin', $rows[1]['name']);
        $this->assertSame('Alpha Partner', $rows[1]['partner_name']);
    }

    public function testRetiredPartnerAdmins(): void
    {
        $this->db->exec("UPDATE people SET preferred_name = 'Carrie', last_name = 'Admin' WHERE id = 30");
        // Deleting a contact fires the audit delete trigger.
        $this->db->exec("DELETE FROM partner_contacts WHERE id = 100;");

        $rows = cmRetiredPartnerAdmins($this->db, 10);

        $this->assertCount(1, $rows);
        $this->assertSame('Carrie Admin', $rows[0]['name']);
        $this->assertSame('Administrator', $rows[0]['role']);
        $this->assertSame('Alpha Partner', $rows[0]['partner_name']);
    }

    public function testRecentCourseWrites(): void
    {
        // An explicit update produces an 'update' audit row for that course.
        $this->db->exec("UPDATE courses SET course_name = 'Complete Course v2' WHERE course_id = 'GOOD1';");

        $rows = cmRecentCourseWrites($this->db, 50);
        $this->assertNotEmpty($rows);

        // Every row is a course-entity audit event.
        foreach ($rows as $r) {
            $this->assertContains($r['action'], ['insert', 'update', 'delete']);
        }

        // The most recent write references GOOD1 and resolves its (new) name.
        $good1 = array_values(array_filter($rows, static fn ($r) => $r['entity_id'] === 'GOOD1'));
        $this->assertNotEmpty($good1);
        $this->assertSame('Complete Course v2', $good1[0]['course_name']);
        $this->assertContains('update', array_column($good1, 'action'));
    }

    public function testChangeRequestSummary(): void
    {
        $s = cmChangeRequestSummary($this->db);

        $this->assertSame(1, $s['progress']['In Progress']);
        $this->assertSame(1, $s['progress']['Not Started']);
        $this->assertSame(1, $s['progress']['In Review']);
        $this->assertSame(1, $s['progress']['Closed']);
        $this->assertSame(0, $s['progress']['Ready to Publish']);

        $this->assertSame(3, $s['open_total']); // CR1, CR2, CR4
        $this->assertSame(1, $s['closed_total']); // CR3
        $this->assertSame(1, $s['urgent_open']); // CR1

        // Open CRs by approval: CR1 Pending, CR2 (none), CR4 Approved.
        $this->assertSame(1, $s['approval']['Pending']);
        $this->assertSame(1, $s['approval']['Approved']);
        $this->assertSame(1, $s['approval']['(none)']);
    }

    public function testRecentChangeRequests(): void
    {
        $rows = cmRecentChangeRequests($this->db, 10);

        $this->assertCount(3, $rows); // excludes the closed CR3
        $this->assertSame('CR1', $rows[0]['changeid']); // urgent first
        $this->assertSame('Complete Course', $rows[0]['course_name']);
        foreach ($rows as $r) {
            $this->assertNotSame('Closed', $r['progress']);
        }
    }

    public function testChangeRequestsByAssignee(): void
    {
        $rows = cmChangeRequestsByAssignee($this->db);
        $byAssignee = [];
        foreach ($rows as $r) {
            $byAssignee[$r['assignee']] = $r['n'];
        }

        $this->assertSame(2, $byAssignee['Jane Doe']); // CR1, CR2 (assign_to_id -> people.name)
        $this->assertSame(1, $byAssignee['(unassigned)']); // CR4
    }

    public function testCoursesMissingSteward(): void
    {
        $ids = array_column(cmCoursesMissingSteward($this->db), 'course_id');

        $this->assertContains('GAP1', $ids); // steward ended -> still missing
        $this->assertNotContains('EXT1', $ids); // external partner excluded
        $this->assertNotContains('GOOD1', $ids); // active steward
        $this->assertNotContains('GAP2', $ids); // active steward
        $this->assertNotContains('OLD1', $ids); // inactive excluded
    }

    public function testOpenResourceReviews(): void
    {
        $rows = cmOpenResourceReviews($this->db);

        $this->assertCount(1, $rows);
        $this->assertSame('RR1', $rows[0]['review_id']);
        $this->assertSame('Complete Course', $rows[0]['course_name']);
    }

    public function testCoursesWithoutRepo(): void
    {
        $ids = array_column(cmCoursesWithoutRepo($this->db), 'course_id');

        $this->assertContains('GAP1', $ids); // empty repository_url
        $this->assertNotContains('GOOD1', $ids);
        $this->assertNotContains('GAP2', $ids);
        $this->assertNotContains('OLD1', $ids); // inactive excluded
    }

    public function testStaleCourses(): void
    {
        $ids = array_column(cmStaleCourses($this->db, 12, 10), 'course_id');

        $this->assertContains('GAP1', $ids); // modified 2024 -> stale
        $this->assertNotContains('GOOD1', $ids); // modified 2026-06
        $this->assertNotContains('GAP2', $ids); // modified 2026-05
    }

    public function testCoursesMissingDescription(): void
    {
        $ids = array_column(cmCoursesMissingDescription($this->db), 'course_id');

        $this->assertContains('GAP1', $ids); // null description
        $this->assertNotContains('GOOD1', $ids);
        $this->assertNotContains('OLD1', $ids); // inactive excluded
    }
}
