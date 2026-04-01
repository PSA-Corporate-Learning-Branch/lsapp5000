<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class PageRenderingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testCoursesPageRendersCatalogAndCourseRows(): void
    {
        $html = $this->renderPage('courses.php');

        $this->assertStringContainsString('<title>Courses', $html);
        $this->assertStringContainsString('Test Course 1', $html);
        $this->assertStringContainsString('Test Course 2', $html);
        $this->assertStringContainsString('Browse and manage course catalog', $html);
    }

    public function testCoursesPageSearchRendersFilteredResults(): void
    {
        $html = $this->renderPage('courses.php', ['search' => 'Test Course 1']);

        $this->assertStringContainsString('Test Course 1', $html);
        $this->assertStringNotContainsString('Pagination Course', $html);
        $this->assertStringContainsString('name="search"', $html);
    }

    public function testSearchPageRendersPeopleAndCourseMatches(): void
    {
        $html = $this->renderPage('search.php', ['q' => 'Test']);

        $this->assertStringContainsString('<title>Search: Test', $html);
        $this->assertStringContainsString('People', $html);
        $this->assertStringContainsString('Courses', $html);
        $this->assertStringContainsString('Test User 1', $html);
        $this->assertStringContainsString('Test Course 1', $html);
    }

    public function testCoursePageRendersCourseDetailsAndRelatedSections(): void
    {
        $html = $this->renderPage('course.php', ['id' => 'COURSE001']);

        $this->assertStringContainsString('<title>Test Course 1', $html);
        $this->assertStringContainsString('Test Course 1', $html);
        $this->assertStringContainsString('test course 1 description about leadership', strtolower($html));
        $this->assertStringContainsString('Course Team', $html);
        $this->assertStringContainsString('Classes', $html);
    }

    public function testClassPageRendersClassAndVenueDetails(): void
    {
        $html = $this->renderPage('class.php', ['id' => 'CLASS001']);

        $this->assertStringContainsString('CLASS001', $html);
        $this->assertStringContainsString('Test Course 1', $html);
        $this->assertStringContainsString('Venue 1', $html);
        $this->assertStringContainsString('Service Requests', $html);
    }
}
