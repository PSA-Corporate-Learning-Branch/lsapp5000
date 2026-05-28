<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class CourseEffectiveDateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/helpers.php';
        require_once __DIR__ . '/../../includes/validation.php';
        require_once __DIR__ . '/../../includes/course_edit_service.php';
    }

    // --- pendingEffectiveDate helper ---

    public function testFutureDateIsPending(): void
    {
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $this->assertSame($tomorrow, pendingEffectiveDate($tomorrow));
    }

    public function testTodayIsNotPending(): void
    {
        $this->assertNull(pendingEffectiveDate(date('Y-m-d')));
    }

    public function testPastDateIsNotPending(): void
    {
        $this->assertNull(pendingEffectiveDate(date('Y-m-d', strtotime('-1 day'))));
    }

    public function testEmptyAndFreeTextAreNotPending(): void
    {
        $this->assertNull(pendingEffectiveDate(''));
        $this->assertNull(pendingEffectiveDate(null));
        $this->assertNull(pendingEffectiveDate('asap'));
        $this->assertNull(pendingEffectiveDate('September 25, 2020'));
    }

    // --- validateCourseForm activation rule ---

    private function baseForm(array $overrides = []): array
    {
        return array_merge([
            'course_name' => 'X',
            'course_short' => 'X',
            'status' => 'Draft',
            'min_enroll' => 0,
            'max_enroll' => 0,
        ], $overrides);
    }

    public function testActiveBeforeEffectiveDateIsBlocked(): void
    {
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $errors = validateCourseForm($this->baseForm(['status' => 'Active', 'effective_date' => $tomorrow]));
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString($tomorrow, implode(' ', $errors));
    }

    public function testActiveOnPastEffectiveDateIsAllowed(): void
    {
        $past = date('Y-m-d', strtotime('-1 day'));
        $errors = validateCourseForm($this->baseForm(['status' => 'Active', 'effective_date' => $past]));
        $this->assertEmpty($errors);
    }

    public function testNonActiveStatusWithFutureDateIsAllowed(): void
    {
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $errors = validateCourseForm($this->baseForm(['status' => 'Draft', 'effective_date' => $tomorrow]));
        $this->assertEmpty($errors);
    }
}
