<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * Tests for assigning a content-inventory folder to a course
 * (courses.legacy_content_folder / legacy_content_source), driven from the folder view.
 */
class CourseLegacyFolderAssignTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/course_service.php';

        // A person to resolve as the modifying actor.
        $this->db->exec("INSERT INTO people (id, idir, name) VALUES (501, 'IDIR\\tester', 'Test Er')");
    }

    /**
     * @param array<string,mixed> $o
     */
    private function addCourse(array $o): void
    {
        $d = array_merge([
            'course_id' => 'C1',
            'status' => 'Active',
            'course_name' => 'Course',
            'course_short' => '',
            'legacy_content_folder' => '',
            'legacy_content_source' => 'learning',
        ], $o);
        $this->db->prepare("INSERT INTO courses (course_id, status, course_name, course_short, legacy_content_folder, legacy_content_source)
            VALUES (:course_id, :status, :course_name, :course_short, :legacy_content_folder, :legacy_content_source)")
            ->execute($d);
    }

    private function folderOf(string $courseId): array
    {
        $stmt = $this->db->prepare("SELECT legacy_content_folder, legacy_content_source, modified_at, modified_by_person_id FROM courses WHERE course_id = ?");
        $stmt->execute([$courseId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    // ---------- coursesWithoutLegacyContentFolder ----------

    public function testListsOnlyActiveCoursesWithoutAFolder(): void
    {
        $this->addCourse(['course_id' => 'A', 'course_name' => 'Active Unassigned', 'status' => 'Active', 'legacy_content_folder' => '']);
        $this->addCourse(['course_id' => 'B', 'course_name' => 'Active Assigned', 'status' => 'Active', 'legacy_content_folder' => 'some-folder']);
        $this->addCourse(['course_id' => 'C', 'course_name' => 'Inactive Unassigned', 'status' => 'Inactive', 'legacy_content_folder' => '']);
        $this->addCourse(['course_id' => 'D', 'course_name' => 'Draft Unassigned', 'status' => 'Draft', 'legacy_content_folder' => '']);

        $rows = coursesWithoutLegacyContentFolder($this->db);
        $ids = array_column($rows, 'course_id');

        $this->assertSame(['A'], $ids); // only the active + unassigned course
    }

    public function testTreatsNullFolderAsUnassigned(): void
    {
        $this->db->exec("INSERT INTO courses (course_id, status, course_name, legacy_content_folder) VALUES ('N', 'Active', 'Null Folder', NULL)");
        $rows = coursesWithoutLegacyContentFolder($this->db);
        $this->assertContains('N', array_column($rows, 'course_id'));
    }

    public function testOrderedByCourseName(): void
    {
        $this->addCourse(['course_id' => 'Z', 'course_name' => 'Zebra']);
        $this->addCourse(['course_id' => 'M', 'course_name' => 'Mango']);
        $this->addCourse(['course_id' => 'A', 'course_name' => 'Apple']);

        $rows = coursesWithoutLegacyContentFolder($this->db);
        $this->assertSame(['Apple', 'Mango', 'Zebra'], array_column($rows, 'course_name'));
    }

    // ---------- coursesAssignedToFolder ----------

    public function testFindsCoursesAssignedToAFolderInSource(): void
    {
        $this->addCourse(['course_id' => 'A', 'legacy_content_folder' => 'time-leave', 'legacy_content_source' => 'public']);
        $this->addCourse(['course_id' => 'B', 'legacy_content_folder' => 'time-leave', 'legacy_content_source' => 'learning']); // diff source
        $this->addCourse(['course_id' => 'C', 'legacy_content_folder' => 'other', 'legacy_content_source' => 'public']);          // diff folder

        $rows = coursesAssignedToFolder($this->db, 'time-leave', 'public');
        $this->assertSame(['A'], array_column($rows, 'course_id'));
    }

    public function testCoursesAssignedToFolderAnySourceSpansSources(): void
    {
        $this->addCourse(['course_id' => 'A', 'course_name' => 'Alpha', 'legacy_content_folder' => 'time-leave', 'legacy_content_source' => 'public']);
        $this->addCourse(['course_id' => 'B', 'course_name' => 'Bravo', 'legacy_content_folder' => 'time-leave', 'legacy_content_source' => 'learning']);
        $this->addCourse(['course_id' => 'C', 'course_name' => 'Charlie', 'legacy_content_folder' => 'other', 'legacy_content_source' => 'public']);

        $rows = coursesAssignedToFolderAnySource($this->db, 'time-leave');
        $this->assertSame(['A', 'B'], array_column($rows, 'course_id'));
        $this->assertSame('public', $rows[0]['legacy_content_source']);
        $this->assertSame('learning', $rows[1]['legacy_content_source']);
    }

    // ---------- assignLegacyContentFolder ----------

    public function testAssignSetsFolderSourceAndActor(): void
    {
        $this->addCourse(['course_id' => 'A', 'course_name' => 'Target', 'legacy_content_folder' => '']);

        $res = assignLegacyContentFolder($this->db, 'A', 'time-leave', 'public', 'IDIR\\tester');
        $this->assertSame('success', $res['type']);

        $row = $this->folderOf('A');
        $this->assertSame('time-leave', $row['legacy_content_folder']);
        $this->assertSame('public', $row['legacy_content_source']);
        $this->assertSame(501, (int) $row['modified_by_person_id']);
        $this->assertNotEmpty($row['modified_at']);
    }

    public function testAssignDefaultsBlankSourceToLearning(): void
    {
        $this->addCourse(['course_id' => 'A']);
        assignLegacyContentFolder($this->db, 'A', 'folder-x', '', 'IDIR\\tester');
        $this->assertSame('learning', $this->folderOf('A')['legacy_content_source']);
    }

    public function testAssignRejectsMissingCourse(): void
    {
        $res = assignLegacyContentFolder($this->db, 'NOPE', 'time-leave', 'public', 'IDIR\\tester');
        $this->assertNotSame('success', $res['type']);
    }

    public function testAssignRejectsEmptyCourseOrFolder(): void
    {
        $this->addCourse(['course_id' => 'A']);
        $this->assertNotSame('success', assignLegacyContentFolder($this->db, '', 'f', 'public', 'IDIR\\tester')['type']);
        $this->assertNotSame('success', assignLegacyContentFolder($this->db, 'A', '', 'public', 'IDIR\\tester')['type']);
    }

    public function testAssignAuditRowWritten(): void
    {
        $this->addCourse(['course_id' => 'A']);
        assignLegacyContentFolder($this->db, 'A', 'time-leave', 'public', 'IDIR\\tester');

        $count = (int) $this->db->query("SELECT COUNT(*) FROM audit_log WHERE entity_type = 'courses' AND entity_id = 'A' AND action = 'update'")->fetchColumn();
        $this->assertGreaterThanOrEqual(1, $count);
    }

    // ---------- unassignLegacyContentFolder ----------

    public function testUnassignClearsFolder(): void
    {
        $this->addCourse(['course_id' => 'A', 'legacy_content_folder' => 'time-leave', 'legacy_content_source' => 'public']);

        $res = unassignLegacyContentFolder($this->db, 'A', 'IDIR\\tester');
        $this->assertSame('success', $res['type']);

        $row = $this->folderOf('A');
        $this->assertSame('', (string) $row['legacy_content_folder']);
        // After unassigning, the course re-appears in the unassigned list.
        $this->assertContains('A', array_column(coursesWithoutLegacyContentFolder($this->db), 'course_id'));
    }
}
