<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/course/_facts.php';

/**
 * Course sidebar facts (#509): scheduling facts, partners, and History.
 */
class CourseFactsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    /** @param array<string, mixed> $facts */
    private function render(callable $renderer, array $facts): string
    {
        ob_start();
        $renderer($facts, ['base' => '/lsapp']);
        return (string)ob_get_clean();
    }

    public function testSchedulingFactsOnlyWhenSomethingIsSet(): void
    {
        $this->assertNull(courseFacts([], null, null, [])['scheduling']);

        $s = courseFacts(['class_days' => '2', 'min_enroll' => 5], null, null, [])['scheduling'];
        $this->assertSame('2', $s['duration']);
        $this->assertNull($s['times']);
        $this->assertSame(['min' => 5, 'max' => 0], $s['enrollment']);

        $html = $this->render('courseSchedulingFactsRender', ['scheduling' => $s]);
        $this->assertStringContainsString('<span>2 day(s)</span>', $html);
        $this->assertStringContainsString('<span>5 &ndash; ?</span>', $html, 'an unset bound shows ?');
    }

    public function testPartnersBlock(): void
    {
        $facts = courseFacts(
            ['partner_name' => 'PSA <CLB>', 'learninghub_partner_id' => 7],
            null,
            null,
            [['id' => 1, 'name' => 'Dev One', 'status' => 'active'], ['id' => 2, 'name' => 'Dev Two', 'status' => 'inactive']]
        );

        $html = $this->render('coursePartnersRender', $facts);
        $this->assertStringContainsString('<h2 class="h6 text-body-secondary text-uppercase mt-4 mb-2">People</h2>', $html);
        $this->assertStringContainsString('href="/lsapp/partner_view.php?id=7"', $html);
        $this->assertStringContainsString('PSA &lt;CLB&gt;', $html);
        $this->assertStringContainsString('href="/lsapp/partners-development/view.php?id=2"', $html);
        $this->assertSame(1, substr_count($html, '>Inactive</span>'), 'only non-active partners get a status badge');
    }

    public function testHistoryHiddenWhenThereIsNothingToShow(): void
    {
        $this->assertNull(courseFacts([], null, null, [])['history']);
        $this->assertNull(courseFacts(['modified_at' => '2026-01-01'], null, null, [])['history'], 'a bare modified_at does not open History');
    }

    public function testImportedRequesterIsLabelledNotLinked(): void
    {
        $facts = courseFacts(['requested' => '2020-03-05'], ['idir' => 'Imported', 'name' => 'Imported'], null, []);

        $this->assertTrue($facts['history']['requested']['imported']);
        $html = $this->render('courseHistoryRender', $facts);
        $this->assertStringContainsString('Requested Mar 5, 2020', $html);
        $this->assertStringContainsString('Imported from legacy system', $html);
        $this->assertStringNotContainsString('person.php', $html);
    }

    public function testHistoryShowsBothPeopleAndTheFacts(): void
    {
        $this->db->exec("UPDATE people SET preferred_name = 'Tess', last_name = 'Two' WHERE id = 2");
        $this->db->exec("UPDATE courses SET requested_by_person_id = 1, modified_by_person_id = 2, modified_at = '2026-09-30 10:00:00', service_line = 'Leadership' WHERE course_id = 'COURSE001'");
        $course = $this->db->query("SELECT * FROM courses WHERE course_id = 'COURSE001'")->fetch(\PDO::FETCH_ASSOC);

        $facts = courseFactsLoad($this->db, $course);
        $html = $this->render('courseHistoryRender', $facts);

        $this->assertSame('TEST001', $facts['history']['requested']['person']['idir']);
        $this->assertStringContainsString('href="/lsapp/person.php?id=TEST001"', $html);
        $this->assertStringContainsString('Modified Sep 30, 2026', $html);
        $this->assertStringContainsString('Tess Two', $html);
        $this->assertStringContainsString('<span class="text-body-secondary">Service Line</span><span>Leadership</span>', $html);
    }

    public function testLoaderReadsDevelopmentPartners(): void
    {
        $this->db->exec("INSERT INTO courses_development_partners (course_id, development_partner_id) VALUES ('COURSE001', 2)");
        $course = $this->db->query("SELECT * FROM courses WHERE course_id = 'COURSE001'")->fetch(\PDO::FETCH_ASSOC);

        $this->assertSame(['Inactive Partner', 'Test Dev Partner'], array_column(courseFactsLoad($this->db, $course)['devPartners'], 'name'));
    }
}
