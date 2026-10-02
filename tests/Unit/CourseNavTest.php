<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/course/_nav.php';

/**
 * Two-level course page navigation (#509): five main sections at most, with
 * Upcoming/Past/Calendar under Classes and Survey/Reviews under Feedback.
 * Pure functions — no database, no request.
 */
class CourseNavTest extends TestCase
{
    /** @return array{classes: bool, survey: bool, scheduling: bool} */
    private function avail(bool $classes = true, bool $survey = true, bool $scheduling = true): array
    {
        return ['classes' => $classes, 'survey' => $survey, 'scheduling' => $scheduling];
    }

    /** @return array{classes: int, reviews: int, activeChanges: int} */
    private function counts(int $classes = 0, int $reviews = 0, int $activeChanges = 0): array
    {
        return ['classes' => $classes, 'reviews' => $reviews, 'activeChanges' => $activeChanges];
    }

    // ── Tab resolution ───────────────────────────────────────────────────

    public function testDefaultsToInfo(): void
    {
        $this->assertSame('info', courseResolveTab([], $this->avail()));
    }

    public function testAcceptsEachAvailableTab(): void
    {
        foreach (['info', 'classes', 'survey', 'reviews', 'scheduling', 'changes'] as $tab) {
            $this->assertSame($tab, courseResolveTab(['tab' => $tab], $this->avail()));
        }
    }

    public function testUnavailableTabsFallBackToInfo(): void
    {
        $none = $this->avail(false, false, false);
        foreach (['classes', 'survey', 'scheduling', 'bogus'] as $tab) {
            $this->assertSame('info', courseResolveTab(['tab' => $tab], $none), $tab);
        }
        $this->assertSame('reviews', courseResolveTab(['tab' => 'reviews'], $none), 'reviews is always available');
    }

    public function testLegacyClassUrlWithoutTabOpensClasses(): void
    {
        // Bookmarks from when the class views sat under Course Info: ?id=X&cl_tab=past
        $this->assertSame('classes', courseResolveTab(['cl_tab' => 'past'], $this->avail()));
        $this->assertSame('info', courseResolveTab(['cl_tab' => 'past'], $this->avail(classes: false)));
    }

    public function testNonStringTabIsIgnored(): void
    {
        $this->assertSame('info', courseResolveTab(['tab' => ['classes']], $this->avail()));
    }

    // ── Main row ─────────────────────────────────────────────────────────

    public function testFullMainRowHasFiveSectionsInOrder(): void
    {
        $items = courseNavItems('info', $this->avail(), $this->counts());

        $this->assertSame(['info', 'classes', 'feedback', 'scheduling', 'changes'], array_column($items, 'key'));
        $this->assertSame(['Course Info', 'Classes', 'Feedback', 'Scheduling', 'Course Changes'], array_column($items, 'label'));
    }

    public function testElearningCourseHasNoClassesOrScheduling(): void
    {
        $items = courseNavItems('info', $this->avail(classes: false, scheduling: false), $this->counts());

        $this->assertSame(['info', 'feedback', 'changes'], array_column($items, 'key'));
    }

    public function testFeedbackLinksToSurveyWhenThereIsOneElseReviews(): void
    {
        $with = courseNavItems('info', $this->avail(), $this->counts());
        $without = courseNavItems('info', $this->avail(survey: false), $this->counts());

        $this->assertSame('survey', $this->item($with, 'feedback')['tab']);
        $this->assertSame('reviews', $this->item($without, 'feedback')['tab']);
    }

    public function testFeedbackIsActiveForSurveyAndReviews(): void
    {
        foreach (['survey', 'reviews'] as $tab) {
            $items = courseNavItems($tab, $this->avail(), $this->counts());
            $this->assertSame(['feedback'], $this->activeKeys($items), $tab);
        }
    }

    public function testExactlyOneMainItemIsActive(): void
    {
        foreach (['info' => 'info', 'classes' => 'classes', 'scheduling' => 'scheduling', 'changes' => 'changes'] as $tab => $key) {
            $items = courseNavItems($tab, $this->avail(), $this->counts());
            $this->assertSame([$key], $this->activeKeys($items), $tab);
        }
    }

    public function testActiveParentOfASubRowIsCurrentTrueNotPage(): void
    {
        // The sub-row link is the page; its parent section is only "current".
        $this->assertSame('true', $this->item(courseNavItems('classes', $this->avail(), $this->counts()), 'classes')['current']);
        $this->assertSame('true', $this->item(courseNavItems('reviews', $this->avail(), $this->counts()), 'feedback')['current']);
        // No survey → Feedback has no sub-row, so it IS the page.
        $this->assertSame('page', $this->item(courseNavItems('reviews', $this->avail(survey: false), $this->counts()), 'feedback')['current']);
        $this->assertSame('page', $this->item(courseNavItems('info', $this->avail(), $this->counts()), 'info')['current']);
        $this->assertNull($this->item(courseNavItems('info', $this->avail(), $this->counts()), 'classes')['current']);
    }

    public function testBadges(): void
    {
        $items = courseNavItems('info', $this->avail(), $this->counts(classes: 12, reviews: 3, activeChanges: 2));

        $this->assertSame(12, $this->item($items, 'classes')['badge']);
        $this->assertSame(3, $this->item($items, 'feedback')['badge']);
        $this->assertSame(2, $this->item($items, 'changes')['badge']);
        $this->assertNull($this->item($items, 'info')['badge']);

        $zero = courseNavItems('info', $this->avail(), $this->counts());
        $this->assertNull($this->item($zero, 'classes')['badge'], 'no badge for zero');
    }

    // ── Rendering ────────────────────────────────────────────────────────

    public function testMainRowIsNavigationNotAriaTabs(): void
    {
        $html = $this->capture(fn () => courseNavRender(
            courseNavItems('classes', $this->avail(), $this->counts(classes: 4)),
            'COURSE 1'
        ));

        $this->assertStringContainsString('<nav aria-label="Course sections">', $html);
        $this->assertStringNotContainsString('role="tab', $html);
        $this->assertStringContainsString('id="course-tab-classes"', $html);
        $this->assertStringContainsString('href="?id=COURSE+1&amp;tab=classes"', $html);
        $this->assertStringContainsString('hx-target="#course-main-tabs"', $html);
        $this->assertStringContainsString('aria-current="true"', $html);
        $this->assertSame(5, substr_count($html, 'class="nav-link'));
    }

    public function testSubRowRendersUnderlineNavWithItsOwnLabelAndTarget(): void
    {
        $html = $this->capture(fn () => courseSubNavRender('Class views', [
            ['id' => 'cl-tab-upcoming', 'label' => 'Upcoming', 'badge' => 3, 'href' => '?id=C1&tab=classes&cl_tab=upcoming', 'active' => true],
            ['id' => 'cl-tab-past', 'label' => 'Past', 'badge' => 0, 'href' => '?id=C1&tab=classes&cl_tab=past', 'active' => false],
        ], 'course-classes-tabs'));

        $this->assertStringContainsString('<nav aria-label="Class views">', $html);
        $this->assertStringContainsString('nav-underline', $html);
        $this->assertStringContainsString('hx-target="#course-classes-tabs"', $html);
        $this->assertMatchesRegularExpression('#id="cl-tab-upcoming"[^>]*aria-current="page"#', $html);
        $this->assertDoesNotMatchRegularExpression('#id="cl-tab-past"[^>]*aria-current#', $html);
        $this->assertStringContainsString('>3</span>', $html);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function item(array $items, string $key): array
    {
        foreach ($items as $item) {
            if ($item['key'] === $key) {
                return $item;
            }
        }
        $this->fail("No nav item '$key'");
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<string>
     */
    private function activeKeys(array $items): array
    {
        return array_values(array_map(
            fn ($i) => $i['key'],
            array_filter($items, fn ($i) => $i['active'])
        ));
    }

    private function capture(callable $fn): string
    {
        ob_start();
        $fn();
        return (string)ob_get_clean();
    }
}
