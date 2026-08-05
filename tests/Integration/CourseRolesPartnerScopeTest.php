<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class CourseRolesPartnerScopeTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        $this->db->exec("
            INSERT INTO partners (id, name, slug, status) VALUES
            (50, 'PSA Corporate Learning Branch', 'psa-clb', 'active'),
            (51, 'External Learning Partner', 'external', 'active');

            UPDATE courses
            SET learninghub_partner_id = 50,
                delivery_method_id = 1,
                platform = 'Moodle',
                repository_url = 'https://github.com/org/course001',
                modified_at = '2026-06-01 09:00:00'
            WHERE course_id = 'COURSE001';

            UPDATE courses
            SET learninghub_partner_id = 51,
                delivery_method_id = 1,
                platform = 'Moodle',
                repository_url = 'https://github.com/org/course002',
                modified_at = '2026-06-01 09:00:00'
            WHERE course_id = 'COURSE002';

            INSERT INTO courses (course_id, course_name, status, learninghub_partner_id)
            VALUES ('CORP-OLD', 'Retired Corporate Course', 'Inactive', 50);

            INSERT INTO courses_people (course_id, role, person_id, date, ended_at) VALUES
            ('COURSE001', 'Course Steward', 1, '2025-01-01', '2026-01-01'),
            ('COURSE003', 'Course Steward', 2, '2025-01-01', NULL);
        ");
    }

    public function testCurriculumCatalogLimitsMissingStewardsToCorporateCourses(): void
    {
        // The steward gap list lives on the "Course gaps" sub-tab.
        $html = $this->renderPage(
            'catalog-manager.php',
            ['section' => 'catalog', 'gap' => 'courses'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertStringContainsString('Test Course 1', $html);
        $this->assertStringNotContainsString('Test Course 2', $html);
    }

    /** A taxonomy drill-down over htmx returns just the swappable block, no page chrome. */
    public function testTaxonomyDrillReturnsHtmxFragmentOnly(): void
    {
        $html = $this->renderPage(
            'catalog-manager.php',
            ['section' => 'catalog', 'gap' => 'taxonomy', 'tax' => 'topic'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002', 'HTTP_HX_REQUEST' => 'true']
        );

        $this->assertStringContainsString('id="taxonomy-content"', $html);
        $this->assertStringNotContainsString('<!DOCTYPE', $html);   // no full document
        $this->assertStringNotContainsString('app-sidebar', $html); // no section sidebar
    }

    public function testCourseRolesLimitsUnassignedStewardsToCorporateCourses(): void
    {
        $html = $this->renderPage('course_roles.php', [
            'role' => 'Course Steward',
            'unassigned' => '1',
            'status' => 'Active',
        ]);

        $this->assertStringContainsString('Test Course 1', $html);
        $this->assertStringNotContainsString('Test Course 2', $html);
        $this->assertStringContainsString(
            '1 active PSA Corporate Learning Branch course with no Course Steward assigned',
            $html
        );
    }

    public function testCourseStewardScopeCannotBeChangedToInactive(): void
    {
        $html = $this->renderPage('course_roles.php', [
            'role' => 'Course Steward',
            'unassigned' => '1',
            'status' => 'Inactive',
        ]);

        $this->assertStringContainsString('Test Course 1', $html);
        $this->assertStringNotContainsString('Retired Corporate Course', $html);
        $this->assertStringContainsString(
            '1 active PSA Corporate Learning Branch course with no Course Steward assigned',
            $html
        );
        $this->assertStringNotContainsString('>Inactive</a>', $html);
    }

    public function testOtherUnassignedRolesRemainCatalogWide(): void
    {
        $html = $this->renderPage('course_roles.php', [
            'role' => 'Developer',
            'unassigned' => '1',
            'status' => 'Active',
        ]);

        $this->assertStringContainsString('Test Course 2', $html);
    }
}
