<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/course/_overview.php';

/**
 * Course Info text panels (#509): description, abstract, prerequisites,
 * pre-work, keywords and request notes. courseOverview() is pure; the
 * renderers present what it returns.
 */
class CourseOverviewTest extends TestCase
{
    /** @return array<string, mixed> */
    private function course(array $overrides = []): array
    {
        return $overrides + [
            'course_description' => 'Learn **well**.',
            'course_abstract' => 'Short version.',
            'prerequisites' => 'Finish <Intro> first.',
            'pre_work' => 'https://example.com/pre',
            'post_work' => '',
            'keywords' => 'lead, coach;; mentor ,',
            'course_notes' => 'From the request.',
        ];
    }

    private function capture(callable $fn): string
    {
        ob_start();
        $fn();
        return (string)ob_get_clean();
    }

    public function testOverviewExtractsEachPanel(): void
    {
        $o = courseOverview($this->course());

        $this->assertSame('Learn **well**.', $o['description']);
        $this->assertSame('Short version.', $o['abstract']);
        $this->assertSame('Finish <Intro> first.', $o['prerequisites']);
        $this->assertSame('https://example.com/pre', $o['preWork']);
        $this->assertSame('', $o['postWork']);
        $this->assertSame(['lead', 'coach', 'mentor'], $o['keywords']);
        $this->assertSame('From the request.', $o['requestNotes']);
    }

    public function testAbstractIdenticalToDescriptionIsNotRepeated(): void
    {
        $o = courseOverview($this->course(['course_abstract' => 'Learn **well**.']));
        $this->assertSame('', $o['abstract']);
    }

    public function testOnlyRealLinksCountAsPreWork(): void
    {
        $o = courseOverview($this->course(['pre_work' => 'See SharePoint', 'post_work' => ' https://example.com/post ']));

        $this->assertSame('', $o['preWork'], 'imported junk is skipped');
        $this->assertSame('https://example.com/post', $o['postWork']);
        $this->assertSame('', courseOverview($this->course(['pre_work' => 'javascript:alert(1)']))['preWork']);
    }

    public function testNullFieldsBecomeEmpty(): void
    {
        $o = courseOverview(array_fill_keys(array_keys($this->course()), null));

        $this->assertSame(['description' => '', 'abstract' => '', 'prerequisites' => '', 'preWork' => '', 'postWork' => '', 'keywords' => [], 'requestNotes' => ''], $o);
    }

    public function testIntroRendersMarkdownSafely(): void
    {
        $html = $this->capture(fn () => courseOverviewIntroRender(courseOverview($this->course(['course_abstract' => '<script>x</script>']))));

        $this->assertStringContainsString('<h2 class="h6 mb-0">Description</h2>', $html);
        $this->assertStringContainsString('<strong>well</strong>', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function testDetailsRenderPrerequisitesPreWorkAndKeywordLinks(): void
    {
        $html = $this->capture(fn () => courseOverviewDetailsRender(courseOverview($this->course()), ['base' => '/lsapp']));

        $this->assertStringContainsString('Finish &lt;Intro&gt; first.', $html);
        $this->assertStringContainsString('href="https://example.com/pre"', $html);
        $this->assertStringNotContainsString('Post-work</a>', $html);
        $this->assertStringContainsString('href="/lsapp/courses.php?search=coach"', $html);
        $this->assertSame(3, substr_count($html, 'courses.php?search='));
    }

    public function testEmptyCourseRendersNoPanels(): void
    {
        $empty = courseOverview([]);
        $html = $this->capture(function () use ($empty) {
            courseOverviewIntroRender($empty);
            courseOverviewDetailsRender($empty, ['base' => '/lsapp']);
            courseRequestNotesRender($empty);
        });

        $this->assertSame('', trim($html));
    }

    public function testRequestNotesCard(): void
    {
        $html = $this->capture(fn () => courseRequestNotesRender(courseOverview($this->course())));

        $this->assertStringContainsString('<h2 class="h6 mb-0">Request Notes</h2>', $html);
        $this->assertStringContainsString('<div id="request-notes" data-show>', $html);
        $this->assertStringContainsString('From the request.', $html);
    }
}
