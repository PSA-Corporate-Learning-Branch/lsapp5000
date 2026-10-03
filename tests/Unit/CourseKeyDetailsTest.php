<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/course/_key_details.php';

/**
 * Course Info "Key Details" grid (#509): the card model is a pure function of
 * the course row, its completion model and its technologies; one renderer
 * draws every card.
 */
class CourseKeyDetailsTest extends TestCase
{
    /** @return array<string, mixed> */
    private function course(array $overrides = []): array
    {
        return $overrides + [
            'platform' => 'PSA Learning System',
            'platform_name' => 'PSA Learning System',
            'platform_description' => 'The ELM.',
            'item_code' => 'ITEM-1',
            'elm_course_id' => '4242',
            'delivery_method_name' => 'Webinar',
            'delivery_method_slug' => 'webinar',
            'delivery_method_description' => 'Live online.',
            'topic' => 'Leadership',
            'topic_description' => 'Leading people.',
            'audience' => 'All Employees',
            'audience_description' => 'Everyone.',
        ];
    }

    /** @return array<string, mixed> */
    private function model(string $slug = 'cohort'): array
    {
        return ['slug' => $slug, 'name' => ucfirst($slug), 'description' => 'How it completes.'];
    }

    /**
     * @param list<array<string, mixed>> $cards
     * @return array<string, mixed>
     */
    private function card(array $cards, string $key): array
    {
        foreach ($cards as $card) {
            if ($card['key'] === $key) {
                return $card;
            }
        }
        $this->fail("No card '$key'");
    }

    public function testCardsInDisplayOrder(): void
    {
        $cards = courseKeyDetailsCards($this->course(), $this->model(), []);

        $this->assertSame(['registration', 'delivery', 'completion', 'technologies', 'topic', 'audience'], array_column($cards, 'key'));
        $this->assertSame(['Registration', 'Delivery', 'Completion', 'Technologies', 'Topic', 'Audience'], array_column($cards, 'label'));
    }

    public function testFullySetCourseWarnsOnlyAboutMissingTechnologies(): void
    {
        $cards = courseKeyDetailsCards($this->course(), $this->model(), []);

        $warned = array_column(array_filter($cards, fn ($c) => $c['warn']), 'key');
        $this->assertSame(['technologies'], array_values($warned), 'a webinar needs a course technology');
    }

    public function testEveryBlankTermWarnsWithNotSet(): void
    {
        $blank = ['platform' => null, 'platform_name' => null, 'delivery_method_name' => null, 'delivery_method_slug' => null, 'topic' => null, 'audience' => null];
        $cards = courseKeyDetailsCards($this->course($blank), null, []);

        foreach ($cards as $card) {
            $this->assertTrue($card['warn'], $card['key']);
            $this->assertSame('Not set', $card['empty']['title'], $card['key']);
            $this->assertSame('warning', $card['empty']['tone'], $card['key']);
        }
        $this->assertSame('No topic recorded.', $this->card($cards, 'topic')['empty']['text']);
    }

    public function testUndefinedCompletionModelShowsItsNameButWarns(): void
    {
        $card = $this->card(courseKeyDetailsCards($this->course(), $this->model('undefined'), []), 'completion');

        $this->assertTrue($card['warn']);
        $this->assertNull($card['empty']);
        $this->assertSame('Undefined', $card['values'][0]['name']);
        $this->assertSame('warning', $card['values'][0]['tone']);
    }

    public function testClassroomCourseNeedsNoTechnology(): void
    {
        $card = $this->card(courseKeyDetailsCards($this->course(['delivery_method_slug' => 'classroom']), $this->model(), []), 'technologies');

        $this->assertFalse($card['warn']);
        $this->assertSame(['title' => '—', 'text' => 'Not typically used for classroom delivery.', 'tone' => 'muted'], $card['empty']);
    }

    public function testTechnologiesListEachEntry(): void
    {
        $techs = [['name' => 'Zoom', 'description' => 'Video.'], ['name' => 'Kahoot', 'description' => '']];
        $card = $this->card(courseKeyDetailsCards($this->course(), $this->model(), $techs), 'technologies');

        $this->assertFalse($card['warn']);
        $this->assertSame(['Zoom', 'Kahoot'], array_column($card['values'], 'name'));
    }

    public function testTermsLinkToTheirCatalogFilter(): void
    {
        $cards = courseKeyDetailsCards($this->course(['topic' => 'Health & Safety']), $this->model(), []);

        $this->assertSame('courses.php?platforms[]=PSA+Learning+System', $this->card($cards, 'registration')['values'][0]['href']);
        $this->assertSame('courses.php?delivery[]=Webinar', $this->card($cards, 'delivery')['values'][0]['href']);
        $this->assertSame('courses.php?topics[]=Health+%26+Safety', $this->card($cards, 'topic')['values'][0]['href']);
        $this->assertNull($this->card($cards, 'completion')['values'][0]['href']);
    }

    public function testPsalsRegistrationCarriesItsIdentifiers(): void
    {
        $codes = $this->card(courseKeyDetailsCards($this->course(['elm_course_id' => '']), $this->model(), []), 'registration')['codes'];

        $this->assertSame([
            ['label' => null, 'value' => 'ITEM-1', 'copyLabel' => 'Copy item code'],
            ['label' => 'Course ID', 'value' => null, 'copyLabel' => 'Copy course ID'],
        ], $codes);
    }

    public function testOtherPlatformsCarryNoIdentifiers(): void
    {
        $card = $this->card(courseKeyDetailsCards($this->course(['platform' => 'LearningHUB', 'platform_name' => 'LearningHUB']), $this->model(), []), 'registration');

        $this->assertSame([], $card['codes']);
    }

    public function testRendersEveryCardFromTheModel(): void
    {
        $cards = courseKeyDetailsCards($this->course(['topic' => null]), $this->model('undefined'), []);
        ob_start();
        courseKeyDetailsRender($cards, ['base' => '/lsapp']);
        $html = (string)ob_get_clean();

        $this->assertStringStartsWith('<div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-2 mb-3" data-pf-anchor="course-key-details">', trim($html));
        $this->assertSame(6, substr_count($html, '<div class="col">'));
        $this->assertStringContainsString('href="/lsapp/courses.php?delivery[]=Webinar"', $html);
        $this->assertStringContainsString('<code class="text-body-emphasis">ITEM-1</code>', $html);
        $this->assertStringContainsString('<copy-text copy-value="ITEM-1" aria-label="Copy item code"></copy-text>', $html);
        $this->assertStringContainsString('No topic recorded.', $html);
        $this->assertStringContainsString('<div class="fw-semibold mb-1 text-warning-emphasis">Undefined</div>', $html);
        $this->assertStringContainsString('About completion models', $html, 'Completion keeps its help icon');
    }

    public function testEveryCardRendersItsDescriptionOnce(): void
    {
        $cards = courseKeyDetailsCards($this->course(), $this->model('cohort'), []);
        ob_start();
        courseKeyDetailsRender($cards, ['base' => '/lsapp']);
        $html = (string)ob_get_clean();

        // One per layout: registration, link (Delivery/Topic/Audience), plain (Completion).
        foreach (['The ELM.', 'Live online.', 'Leading people.', 'Everyone.', 'How it completes.'] as $description) {
            $this->assertSame(1, substr_count($html, $description), $description);
        }
    }
}
