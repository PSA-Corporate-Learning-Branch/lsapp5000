<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/course/_related.php';

/**
 * Related Courses panel: loader (grouping) and template, without course.php
 * or a session (#509). Request behaviour lives in
 * Integration/CourseRelationshipRequestTest.
 */
class CourseRelatedSectionTest extends TestCase
{
    private int $prereqId;
    private int $seriesId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->prereqId = (int)$this->db->query("SELECT id FROM relationship_types WHERE slug = 'prerequisite'")->fetchColumn();
        $this->seriesId = (int)$this->db->query("SELECT id FROM relationship_types WHERE slug = 'series'")->fetchColumn();
    }

    private function edge(string $from, string $to, int $typeId): void
    {
        $this->db->prepare('INSERT INTO courses_related_courses (course_id, related_course_id, relationship_type_id) VALUES (?, ?, ?)')
            ->execute([$from, $to, $typeId]);
    }

    /** @return array<string, mixed> */
    private function load(string $courseId, bool $admin = true): array
    {
        $actor = $admin ? new \Actor('TEST002', 2, 2) : new \Actor('TEST001', 1, 0);
        return courseRelatedLoad($this->db, $courseId, $actor);
    }

    /** @param array<string, mixed> $data */
    private function render(array $data, string $courseId = 'COURSE001'): string
    {
        ob_start();
        courseRelatedRender($data, ['base' => '/lsapp', 'courseId' => $courseId, 'csrfToken' => 'tok-123', 'message' => '', 'messageType' => '']);
        return (string)ob_get_clean();
    }

    public function testDirectionalTypeSplitsIntoOwnedForwardAndReadOnlyInverseHeadings(): void
    {
        $this->edge('COURSE001', 'COURSE002', $this->prereqId);

        $owner = $this->load('COURSE001')['groups'];
        $target = $this->load('COURSE002')['groups'];

        $this->assertSame([['Prerequisite', true]], array_map(fn ($g) => [$g['label'], $g['removable']], $owner));
        $this->assertSame([['Prerequisite for', false]], array_map(fn ($g) => [$g['label'], $g['removable']], $target));
        $this->assertSame('COURSE002', $owner[0]['items'][0]['course_id']);
        $this->assertSame('Test Course 2', $owner[0]['items'][0]['title']);
    }

    public function testSymmetricTypeIsOneRemovableHeadingFromEitherSide(): void
    {
        $this->edge('COURSE001', 'COURSE002', $this->seriesId);

        foreach (['COURSE001', 'COURSE002'] as $courseId) {
            $groups = $this->load($courseId)['groups'];
            $this->assertSame([['Series', true]], array_map(fn ($g) => [$g['label'], $g['removable']], $groups), $courseId);
        }
    }

    public function testCountsWhatIsListedAfterDedupe(): void
    {
        // Reciprocal directional rows, then the type flipped to symmetric.
        $this->edge('COURSE001', 'COURSE002', $this->prereqId);
        $this->edge('COURSE002', 'COURSE001', $this->prereqId);
        $this->db->exec("UPDATE relationship_types SET directionality = 'symmetric' WHERE id = {$this->prereqId}");

        $data = $this->load('COURSE001');

        $this->assertCount(1, $data['groups'][0]['items']);
        $this->assertSame(1, $data['total']);
    }

    public function testCandidatesAreLoadedOnlyForAdmins(): void
    {
        $admin = $this->load('COURSE001');
        $user = $this->load('COURSE001', false);

        $this->assertSame(['COURSE002', 'COURSE003'], array_column($admin['candidates'], 'course_id'));
        $this->assertSame(['Prerequisite', 'Series'], array_column($admin['types'], 'name'));
        $this->assertSame([], $user['candidates']);
        $this->assertFalse($user['canManage']);
    }

    public function testTemplateRendersFromSuppliedDataWithoutADatabase(): void
    {
        $this->edge('COURSE001', 'COURSE002', $this->prereqId);
        $data = $this->load('COURSE001');
        $saved = $GLOBALS['db'] ?? null;
        $GLOBALS['db'] = null;
        try {
            $html = $this->render($data);
        } finally {
            $GLOBALS['db'] = $saved;
        }

        $this->assertStringStartsWith('<div id="course-related-section"', trim($html));
        $this->assertStringContainsString('href="/lsapp/course.php?id=COURSE002"', $html);
        $this->assertStringContainsString('name="action" value="remove_related"', $html);
        $this->assertStringContainsString('name="relationship_type_id" value="' . $this->prereqId . '"', $html);
        $this->assertStringContainsString('name="action" value="add_related"', $html);
        $this->assertStringContainsString('<option value="COURSE003">Test Course 3 (COURSE003)</option>', $html);
        $this->assertStringContainsString('value="tok-123"', $html);
    }

    public function testInverseHeadingHasNoRemoveControlEvenForAdmins(): void
    {
        $this->edge('COURSE001', 'COURSE002', $this->prereqId);

        $html = $this->render($this->load('COURSE002'), 'COURSE002');

        $this->assertStringContainsString('Prerequisite for', $html);
        $this->assertStringNotContainsString('remove_related', $html);
    }

    public function testShowsInactiveStatusAndEmptyState(): void
    {
        $this->assertStringContainsString('No related courses yet.', $this->render($this->load('COURSE001')));

        $this->edge('COURSE001', 'COURSE003', $this->prereqId); // COURSE003 is Draft
        $this->assertMatchesRegularExpression('#Test Course 3</a>\s*<span class="badge[^"]*">Draft</span>#', $this->render($this->load('COURSE001')));
    }
}
