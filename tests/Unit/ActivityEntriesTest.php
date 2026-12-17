<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The shared timeline entry: the activity feed's posts and the course and
 * change-request timelines all render through renderActivityEntries().
 */
class ActivityEntriesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/activity_feed_service.php';
        require_once __DIR__ . '/../../includes/activity_feed_render.php';
    }

    /**
     * A post as activityFeedLoad() returns it.
     *
     * @param list<array<string, mixed>> $subjects
     * @return array<string, mixed>
     */
    private function post(array $subjects, string $verb = 'status', ?string $value = 'Active', bool $human = true): array
    {
        return [
            'id' => 'test001-course-1',
            'kind' => 'course',
            'human' => $human,
            'actor_key' => $human ? 'test001' : 'elm-course-sync',
            'actor' => ['label' => $human ? 'Test User 1' : 'ELM course sync', 'idir' => null, 'url' => null, 'image' => null, 'initials' => 'TU'],
            'first_at' => '2026-11-24 09:00:00',
            'last_at' => '2026-11-24 09:10:00',
            'verb' => $verb,
            'verb_value' => $value,
            'phrase' => activityVerbPhrase($verb, 'course', $value, count($subjects)),
            'change_count' => 1,
            'subjects' => $subjects,
            'link' => null,
            'audit_url' => '/lsapp/audit/index.php?actor=test001',
        ];
    }

    /** @return array<string, mixed> */
    private function subject(string $id, string $title): array
    {
        return ['id' => $id, 'title' => $title, 'url' => '/lsapp/course.php?id=' . $id, 'events' => [['label' => 'Status: Draft → Active', 'count' => 1]]];
    }

    /** @param list<array<string, mixed>> $entries */
    private function html(array $entries): string
    {
        ob_start();
        renderActivityEntries($entries, ['now' => (int)strtotime('2026-11-24 12:00:00')]);
        return (string)ob_get_clean();
    }

    public function testAFeedPostNamesItsSubject(): void
    {
        $entry = activityPostEntry($this->post([$this->subject('C1', 'Course One')]));

        $this->assertSame([
            ['text' => 'changed the status of'],
            ['text' => 'course'],
            ['text' => 'Course One', 'url' => '/lsapp/course.php?id=C1'],
            ['text' => 'to Active'],
        ], $entry['headline']);
        $this->assertSame('Test User 1', $entry['actor']['label']);
        $this->assertSame((int)strtotime('2026-11-24 09:10:00'), $entry['last_ts']);
        $this->assertSame([], $entry['links'], 'no audit link unless the viewer is an admin');
        $this->assertSame('Audit rows', activityPostEntry($this->post([$this->subject('C1', 'Course One')]), ['is_admin' => true])['links'][0]['label']);
    }

    public function testOnTheSubjectsOwnPageThePostSaysThis(): void
    {
        $entry = activityPostEntry(
            $this->post([$this->subject('C1', 'Course One')]),
            ['this' => ['id' => 'C1', 'text' => 'this course']]
        );

        $this->assertSame([['text' => 'changed the status of'], ['text' => 'this course'], ['text' => 'to Active']], $entry['headline']);
    }

    public function testAMultiSubjectPostCountsAndListsItsSubjects(): void
    {
        $subjects = [];
        foreach (range(1, 5) as $n) {
            $subjects[] = $this->subject('C' . $n, 'Course ' . $n);
        }
        $entry = activityPostEntry($this->post($subjects, 'updated', null), ['inline' => 3, 'detail_limit' => 4]);

        $this->assertSame(['text' => '5 courses', 'strong' => true], $entry['headline'][1]);
        $this->assertSame(['Course 1', 'Course 2', 'Course 3'], array_column($entry['also']['items'], 'text'));
        $this->assertSame(2, $entry['also']['more']);
        $this->assertCount(4, $entry['details']['groups']);
        $this->assertSame('and 1 more course', $entry['details']['more']);
    }

    public function testRenderEscapesEverythingOnce(): void
    {
        $html = $this->html([[
            'id' => 'e<1>',
            'actor' => ['label' => 'A&B', 'url' => '/p?a=1&b=2', 'image' => null, 'initials' => 'AB', 'human' => true, 'key' => 'ab'],
            'headline' => [['text' => 'commented on'], ['text' => 'R&D <request>', 'url' => '/x?id=1&y=2']],
            'also' => null,
            'quote' => "<script>alert(1)</script>\nsecond line",
            'icon' => 'bi-chat-text',
            'first_ts' => (int)strtotime('2026-11-24 09:00:00'),
            'last_ts' => (int)strtotime('2026-11-24 09:00:00'),
            'links' => [],
            'details' => null,
        ]]);

        $this->assertStringContainsString('A&amp;B', $html);
        $this->assertStringContainsString('href="/x?id=1&amp;y=2">R&amp;D &lt;request&gt;</a>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('id="activity-e&lt;1&gt;"', $html);
        $this->assertStringNotContainsString('<details', $html, 'no disclosure without details');
        $this->assertStringContainsString('3 h ago', $html);
    }

    public function testRenderShowsAutomatedActorsAndDetails(): void
    {
        $html = $this->html([activityPostEntry($this->post([$this->subject('C1', 'Course One')], 'updated', null, false))]);

        $this->assertStringContainsString('automated', $html);
        $this->assertStringContainsString('bi-arrow-repeat', $html, 'a sync gets the sync icon');
        $this->assertStringContainsString('<details', $html);
        $this->assertStringContainsString('Status: Draft → Active', $html);
    }

    /**
     * The vendored Bootstrap Icons is 1.10.5: newer names (bi-terminal,
     * bi-database-gear) render as an empty circle.
     */
    public function testEveryIconUsedExistsInTheVendoredFont(): void
    {
        $css = (string)file_get_contents(__DIR__ . '/../../assets/vendor/bootstrap-icons/font/bootstrap-icons.css');
        $icons = array_column(activitySubjectKinds(), 'icon');
        foreach (['elm-enrolment-sync', 'migrate_x', 'import:y', 'cli', 'cli:z', 'scheduler', 'something-else'] as $key) {
            $icons[] = activityActorIcon($key);
        }
        $unknownKind = ['kind' => 'nonsense'] + $this->post([$this->subject('C1', 'Course One')]);
        $icons[] = activityPostEntry($unknownKind)['icon'];

        foreach (array_unique($icons) as $icon) {
            $this->assertStringContainsString('.' . $icon . '::before', $css, $icon . ' is not in the vendored font');
        }
    }
}
