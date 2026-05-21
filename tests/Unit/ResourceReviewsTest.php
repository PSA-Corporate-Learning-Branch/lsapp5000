<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class ResourceReviewsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testCreateReview(): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO resource_reviews (review_id, status, created_by, resource_type, resource_name)
            VALUES (?, ?, ?, ?, ?)
        ");
        $result = $stmt->execute(['review-test-001', 'Draft', 'TEST001', 'Corporate catalog course', 'Test Course Review']);

        $this->assertTrue($result);

        $stmt = $this->db->prepare("SELECT * FROM resource_reviews WHERE review_id = ?");
        $stmt->execute(['review-test-001']);
        $review = $stmt->fetch();

        $this->assertNotFalse($review);
        $this->assertEquals('Draft', $review['status']);
        $this->assertEquals('TEST001', $review['created_by']);
        $this->assertEquals('Corporate catalog course', $review['resource_type']);
        $this->assertEquals('Test Course Review', $review['resource_name']);
    }

    public function testStatusCheckConstraint(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, status)
            VALUES ('review-bad', 'TEST001', 'Course', 'Bad', 'Invalid')
        ");
    }

    public function testStatusDraftAndCompleted(): void
    {
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, status)
            VALUES ('review-draft', 'TEST001', 'Video', 'Draft Review', 'Draft')
        ");
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, status)
            VALUES ('review-done', 'TEST001', 'Video', 'Done Review', 'Completed')
        ");

        $count = $this->db->query("SELECT COUNT(*) FROM resource_reviews")->fetchColumn();
        $this->assertEquals(2, $count);
    }

    public function testPrincipleCheckConstraints(): void
    {
        // Valid values: Yes, No, Yes & No
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name,
                principle_learner_centre, principle_business_priority, principle_available_jit)
            VALUES ('review-prin', 'TEST001', 'Video', 'Principles Test', 'Yes', 'No', 'Yes & No')
        ");

        $stmt = $this->db->prepare("SELECT principle_learner_centre, principle_business_priority, principle_available_jit FROM resource_reviews WHERE review_id = ?");
        $stmt->execute(['review-prin']);
        $row = $stmt->fetch();

        $this->assertEquals('Yes', $row['principle_learner_centre']);
        $this->assertEquals('No', $row['principle_business_priority']);
        $this->assertEquals('Yes & No', $row['principle_available_jit']);
    }

    public function testInvalidPrincipleValueRejected(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, principle_learner_centre)
            VALUES ('review-bad-p', 'TEST001', 'Video', 'Bad Principle', 'Maybe')
        ");
    }

    public function testOverallPercentCheckConstraint(): void
    {
        foreach ([25, 50, 75, 100] as $pct) {
            $id = "review-pct-$pct";
            $stmt = $this->db->prepare("
                INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, principle_overall_percent)
                VALUES (?, 'TEST001', 'Video', ?, ?)
            ");
            $stmt->execute([$id, "Test $pct%", $pct]);
        }

        $count = $this->db->query("SELECT COUNT(*) FROM resource_reviews WHERE principle_overall_percent IS NOT NULL")->fetchColumn();
        $this->assertEquals(4, $count);
    }

    public function testInvalidOverallPercentRejected(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, principle_overall_percent)
            VALUES ('review-bad-pct', 'TEST001', 'Video', 'Bad Percent', 60)
        ");
    }

    public function testYesNoFieldConstraints(): void
    {
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name,
                meets_accessibility, missing_content, reduces_risk, significant_reach, resource_redirect)
            VALUES ('review-yn', 'TEST001', 'Video', 'Yes No Test', 'Yes', 'No', 'Yes', 'No', 'Yes')
        ");

        $stmt = $this->db->prepare("SELECT meets_accessibility, missing_content, reduces_risk FROM resource_reviews WHERE review_id = ?");
        $stmt->execute(['review-yn']);
        $row = $stmt->fetch();

        $this->assertEquals('Yes', $row['meets_accessibility']);
        $this->assertEquals('No', $row['missing_content']);
        $this->assertEquals('Yes', $row['reduces_risk']);
    }

    public function testInvalidYesNoRejected(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, meets_accessibility)
            VALUES ('review-bad-yn', 'TEST001', 'Video', 'Bad YesNo', 'Maybe')
        ");
    }

    public function testRecommendedUpdatesConstraint(): void
    {
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, recommended_updates)
            VALUES ('review-crit', 'TEST001', 'Video', 'Critical', 'Critical Updates')
        ");
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, recommended_updates)
            VALUES ('review-time', 'TEST001', 'Video', 'If Time', 'If Time Allows')
        ");

        $count = $this->db->query("SELECT COUNT(*) FROM resource_reviews WHERE recommended_updates IS NOT NULL")->fetchColumn();
        $this->assertEquals(2, $count);
    }

    public function testInvalidRecommendedUpdatesRejected(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, recommended_updates)
            VALUES ('review-bad-upd', 'TEST001', 'Video', 'Bad', 'Urgent')
        ");
    }

    public function testCourseForeignKey(): void
    {
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, course_id)
            VALUES ('review-fk', 'TEST001', 'Corporate catalog course', 'Linked Review', 'COURSE001')
        ");

        $stmt = $this->db->prepare("
            SELECT r.resource_name, c.course_name
            FROM resource_reviews r
            JOIN _courses c ON r.course_id = c.course_id
            WHERE r.review_id = ?
        ");
        $stmt->execute(['review-fk']);
        $row = $stmt->fetch();

        $this->assertEquals('Linked Review', $row['resource_name']);
        $this->assertEquals('Test Course 1', $row['course_name']);
    }

    public function testNullCourseIdAllowed(): void
    {
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name)
            VALUES ('review-nolink', 'TEST001', 'Job Aid', 'Unlinked Review')
        ");

        $stmt = $this->db->prepare("SELECT course_id FROM resource_reviews WHERE review_id = ?");
        $stmt->execute(['review-nolink']);
        $row = $stmt->fetch();

        $this->assertNull($row['course_id']);
    }

    public function testUpdateReview(): void
    {
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, status)
            VALUES ('review-upd', 'TEST001', 'Video', 'Original Name', 'Draft')
        ");

        $stmt = $this->db->prepare("
            UPDATE resource_reviews
            SET status = 'Completed', updated_by = 'TEST002', updated_at = datetime('now'), resource_name = 'Updated Name'
            WHERE review_id = ?
        ");
        $stmt->execute(['review-upd']);

        $stmt = $this->db->prepare("SELECT status, updated_by, resource_name FROM resource_reviews WHERE review_id = ?");
        $stmt->execute(['review-upd']);
        $row = $stmt->fetch();

        $this->assertEquals('Completed', $row['status']);
        $this->assertEquals('TEST002', $row['updated_by']);
        $this->assertEquals('Updated Name', $row['resource_name']);
    }

    public function testDeleteReview(): void
    {
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name)
            VALUES ('review-del', 'TEST001', 'Video', 'To Delete')
        ");

        $this->db->exec("DELETE FROM resource_reviews WHERE review_id = 'review-del'");

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM resource_reviews WHERE review_id = ?");
        $stmt->execute(['review-del']);
        $this->assertEquals(0, $stmt->fetchColumn());
    }

    public function testAllPrincipleSupportTextStored(): void
    {
        $this->db->exec("
            INSERT INTO resource_reviews (
                review_id, created_by, resource_type, resource_name,
                principle_learner_centre, principle_learner_centre_support,
                principle_business_priority, principle_business_priority_support,
                principle_available_jit, principle_available_jit_support,
                principle_empower_growth, principle_empower_growth_support,
                principle_promote_connectedness, principle_promote_connectedness_support,
                principle_anchor_content, principle_anchor_content_support,
                principle_encourage_reflection, principle_encourage_reflection_support
            ) VALUES (
                'review-support', 'TEST001', 'Course outside of corporate catalog', 'Support Test',
                'Yes', 'Good learner focus',
                'No', 'Not aligned to priorities',
                'Yes & No', 'Partially available',
                'Yes', 'Career growth supported',
                'No', 'Lacks community element',
                'Yes', 'Uses established frameworks',
                'No', 'No reflection activities'
            )
        ");

        $stmt = $this->db->prepare("SELECT * FROM resource_reviews WHERE review_id = ?");
        $stmt->execute(['review-support']);
        $row = $stmt->fetch();

        $this->assertEquals('Good learner focus', $row['principle_learner_centre_support']);
        $this->assertEquals('Not aligned to priorities', $row['principle_business_priority_support']);
        $this->assertEquals('Partially available', $row['principle_available_jit_support']);
        $this->assertEquals('No reflection activities', $row['principle_encourage_reflection_support']);
    }

    public function testContinuousImprovementFieldsStored(): void
    {
        $this->db->exec("
            INSERT INTO resource_reviews (
                review_id, created_by, resource_type, resource_name,
                meets_accessibility, meets_accessibility_detail,
                missing_content, missing_content_detail,
                reduces_risk, reduces_risk_detail,
                significant_reach, significant_reach_detail,
                recommended_updates, recommended_updates_detail, uncompleted_update_risk,
                resource_redirect, resource_redirect_detail
            ) VALUES (
                'review-ci', 'TEST001', 'eLearning', 'CI Test',
                'No', 'Missing alt text on images',
                'Yes', 'Lacks conflict resolution module',
                'Yes', 'Reduces compliance risk',
                'No', 'Niche audience',
                'Critical Updates', 'Needs accessibility fixes', 'Non-compliance with WCAG',
                'Yes', 'Similar course on LinkedIn Learning'
            )
        ");

        $stmt = $this->db->prepare("SELECT * FROM resource_reviews WHERE review_id = ?");
        $stmt->execute(['review-ci']);
        $row = $stmt->fetch();

        $this->assertEquals('No', $row['meets_accessibility']);
        $this->assertEquals('Missing alt text on images', $row['meets_accessibility_detail']);
        $this->assertEquals('Critical Updates', $row['recommended_updates']);
        $this->assertEquals('Non-compliance with WCAG', $row['uncompleted_update_risk']);
        $this->assertEquals('Yes', $row['resource_redirect']);
    }

    public function testAuditTriggerOnInsert(): void
    {
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name)
            VALUES ('review-audit', 'TEST001', 'Video', 'Audit Trigger Test')
        ");

        $stmt = $this->db->prepare("
            SELECT * FROM audit_log
            WHERE entity_type = 'resource_reviews' AND entity_id = 'review-audit' AND action = 'insert'
        ");
        $stmt->execute();
        $log = $stmt->fetch();

        $this->assertNotFalse($log);
        $this->assertEquals('resource_reviews.inserted', $log['event_type']);
    }

    public function testAuditTriggerOnUpdate(): void
    {
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, status)
            VALUES ('review-audit-upd', 'TEST001', 'Video', 'Audit Update Test', 'Draft')
        ");

        $this->db->exec("UPDATE resource_reviews SET status = 'Completed' WHERE review_id = 'review-audit-upd'");

        $stmt = $this->db->prepare("
            SELECT * FROM audit_log
            WHERE entity_type = 'resource_reviews' AND entity_id = 'review-audit-upd' AND action = 'update'
        ");
        $stmt->execute();
        $log = $stmt->fetch();

        $this->assertNotFalse($log);
        $this->assertNotNull($log['changes_json']);
        $changes = json_decode($log['changes_json'], true);
        $this->assertArrayHasKey('status', $changes);
    }

    public function testAuditTriggerOnDelete(): void
    {
        $this->db->exec("
            INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name)
            VALUES ('review-audit-del', 'TEST001', 'Video', 'Audit Delete Test')
        ");

        $this->db->exec("DELETE FROM resource_reviews WHERE review_id = 'review-audit-del'");

        $stmt = $this->db->prepare("
            SELECT * FROM audit_log
            WHERE entity_type = 'resource_reviews' AND entity_id = 'review-audit-del' AND action = 'delete'
        ");
        $stmt->execute();
        $log = $stmt->fetch();

        $this->assertNotFalse($log);
        $this->assertEquals('resource_reviews.deleted', $log['event_type']);
    }

    public function testFilterByStatus(): void
    {
        $this->db->exec("INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, status) VALUES ('r1', 'TEST001', 'Video', 'Draft 1', 'Draft')");
        $this->db->exec("INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, status) VALUES ('r2', 'TEST001', 'Video', 'Draft 2', 'Draft')");
        $this->db->exec("INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, status) VALUES ('r3', 'TEST001', 'Video', 'Done 1', 'Completed')");

        $drafts = $this->db->query("SELECT COUNT(*) FROM resource_reviews WHERE status = 'Draft'")->fetchColumn();
        $completed = $this->db->query("SELECT COUNT(*) FROM resource_reviews WHERE status = 'Completed'")->fetchColumn();

        $this->assertEquals(2, $drafts);
        $this->assertEquals(1, $completed);
    }

    public function testFilterByCreator(): void
    {
        $this->db->exec("INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name) VALUES ('r-u1', 'TEST001', 'Video', 'User 1 Review')");
        $this->db->exec("INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name) VALUES ('r-u2', 'TEST002', 'Video', 'User 2 Review')");
        $this->db->exec("INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name) VALUES ('r-u3', 'TEST001', 'Video', 'User 1 Another')");

        $user1 = $this->db->query("SELECT COUNT(*) FROM resource_reviews WHERE created_by = 'TEST001'")->fetchColumn();
        $this->assertEquals(2, $user1);
    }
}
