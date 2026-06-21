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
        // completion_model 'resource' satisfies the registration-config gate so this
        // case isolates the effective-date rule.
        $errors = validateCourseForm($this->baseForm([
            'status' => 'Active',
            'effective_date' => $past,
            'completion_model' => 'resource',
        ]));
        $this->assertEmpty($errors);
    }

    public function testNonActiveStatusWithFutureDateIsAllowed(): void
    {
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $errors = validateCourseForm($this->baseForm(['status' => 'Draft', 'effective_date' => $tomorrow]));
        $this->assertEmpty($errors);
    }

    // --- registration-config gate on Active (courseActivationConfigErrors) ---

    public function testActivePsalsWithoutItemCodeIsBlocked(): void
    {
        $errors = validateCourseForm($this->baseForm([
            'status' => 'Active',
            'platform' => 'PSA Learning System',
            'item_code' => '',
        ]));
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('Item Code', implode(' ', $errors));
    }

    public function testActivePsalsWithItemCodeIsAllowed(): void
    {
        $errors = validateCourseForm($this->baseForm([
            'status' => 'Active',
            'platform' => 'PSA Learning System',
            'item_code' => 'ABC123',
        ]));
        $this->assertEmpty($errors);
    }

    public function testActivePsalsResourceStillNeedsItemCode(): void
    {
        // The "resource" exception applies only to the registration-link rule,
        // not to the PSALS item-code rule.
        $errors = validateCourseForm($this->baseForm([
            'status' => 'Active',
            'platform' => 'PSA Learning System',
            'completion_model' => 'resource',
            'item_code' => '',
        ]));
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('Item Code', implode(' ', $errors));
    }

    public function testActiveNonPsalsWithoutRegistrationLinkIsBlocked(): void
    {
        $errors = validateCourseForm($this->baseForm([
            'status' => 'Active',
            'platform' => 'Brightspace',
            'completion_model' => 'simple',
            'registration_link' => '',
        ]));
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('registration link', implode(' ', $errors));
    }

    public function testActiveNonPsalsWithRegistrationLinkIsAllowed(): void
    {
        $errors = validateCourseForm($this->baseForm([
            'status' => 'Active',
            'platform' => 'Brightspace',
            'completion_model' => 'simple',
            'registration_link' => 'https://example.gov.bc.ca/enrol',
        ]));
        $this->assertEmpty($errors);
    }

    public function testActiveResourceModelNeedsNoRegistrationLink(): void
    {
        $errors = validateCourseForm($this->baseForm([
            'status' => 'Active',
            'platform' => 'Brightspace',
            'completion_model' => 'resource',
            'registration_link' => '',
        ]));
        $this->assertEmpty($errors);
    }

    public function testActiveNoRegistrationContradictionIsBlocked(): void
    {
        $errors = validateCourseForm($this->baseForm([
            'status' => 'Active',
            'platform' => 'No registration',
            'completion_model' => 'simple',
            'registration_link' => '',
        ]));
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('No registration', implode(' ', $errors));
    }

    public function testNonActiveStatusSkipsRegistrationConfigGate(): void
    {
        // A Draft PSALS course with no Item Code is fine — the gate is only for Active.
        $errors = validateCourseForm($this->baseForm([
            'status' => 'Draft',
            'platform' => 'PSA Learning System',
            'item_code' => '',
        ]));
        $this->assertEmpty($errors);
    }
}
