<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class CourseRelationshipRequestTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // TEST002 is admin (role_level 2); TEST001 is a plain user (role_level 0).
    }

    private function prereqId(): int
    {
        return (int)$this->db->query("SELECT id FROM relationship_types WHERE slug = 'prerequisite'")->fetchColumn();
    }

    private function edgeCount(): int
    {
        return (int)$this->db->query("SELECT COUNT(*) FROM courses_related_courses")->fetchColumn();
    }

    public function testAdminCanAddRelationship(): void
    {
        $response = $this->requestPage(
            'course.php',
            ['id' => 'COURSE001'],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'add_related',
                'related_course_id' => 'COURSE002',
                'relationship_type_id' => (string)$this->prereqId(),
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );
        // The CLI test harness can't observe the Location header, but the PRG
        // redirect stores a flash message in the session on its way out.
        $this->assertFlashMessage($response, 'added', 'success');

        $count = (int)$this->db->query(
            "SELECT COUNT(*) FROM courses_related_courses WHERE course_id = 'COURSE001' AND related_course_id = 'COURSE002'"
        )->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testNonAdminCannotAddRelationship(): void
    {
        $this->requestPage(
            'course.php',
            ['id' => 'COURSE001'],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'add_related',
                'related_course_id' => 'COURSE002',
                'relationship_type_id' => (string)$this->prereqId(),
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertSame(0, $this->edgeCount());
    }

    public function testAdminCanRemoveRelationship(): void
    {
        $prereqId = $this->prereqId();
        $this->db->exec("INSERT INTO courses_related_courses (course_id, related_course_id, relationship_type_id) VALUES ('COURSE001', 'COURSE002', $prereqId)");

        $response = $this->requestPage(
            'course.php',
            ['id' => 'COURSE001'],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'remove_related',
                'related_course_id' => 'COURSE002',
                'relationship_type_id' => (string)$prereqId,
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertFlashMessage($response, 'Relationship removed', 'warning');
        $this->assertSame(0, $this->edgeCount());
    }

    public function testRelatedCoursesPanelRendersLinkedCourse(): void
    {
        $prereqId = $this->prereqId();
        $this->db->exec("INSERT INTO courses_related_courses (course_id, related_course_id, relationship_type_id) VALUES ('COURSE001', 'COURSE002', $prereqId)");

        $response = $this->requestPage(
            'course.php',
            ['id' => 'COURSE001'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );
        $this->assertPageRenders($response);
        $this->assertStringContainsString('Related Courses', $response['body']);
        $this->assertStringContainsString('Test Course 2', $response['body']);
    }

    /**
     * A symmetric type whose directionality was flipped from 'directional' AFTER
     * reciprocal edges existed can surface both directions for one pair. The
     * panel must still list the related course only once (deduped by course).
     */
    public function testSymmetricGroupDoesNotDoubleListACourse(): void
    {
        $prereqId = $this->prereqId();
        // Reciprocal directional edges (distinct PK rows), then flip to symmetric.
        $this->db->exec("INSERT INTO courses_related_courses (course_id, related_course_id, relationship_type_id) VALUES ('COURSE001', 'COURSE002', $prereqId)");
        $this->db->exec("INSERT INTO courses_related_courses (course_id, related_course_id, relationship_type_id) VALUES ('COURSE002', 'COURSE001', $prereqId)");
        $this->db->exec("UPDATE relationship_types SET directionality = 'symmetric' WHERE id = $prereqId");

        $response = $this->requestPage(
            'course.php',
            ['id' => 'COURSE001'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );
        $this->assertPageRenders($response);
        // Exactly one remove form for COURSE002 in the panel (not two).
        $this->assertSame(
            1,
            substr_count($response['body'], 'name="related_course_id" value="COURSE002"'),
            'Related course COURSE002 should be listed exactly once'
        );
    }
}
