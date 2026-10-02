<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/course/_links.php';

/**
 * Course links section: loader and template, each exercised without
 * course.php or a session (#509). Request-level behaviour lives in
 * Integration/CourseLinksRequestTest.
 */
class CourseLinksSectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    private function insertLink(string $courseId, ?int $authorId, int $typeId, string $url, int $sortOrder = 0, ?string $description = null): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO courses_links (course_id, url, link_type_id, created_by_id, sort_order, description) VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$courseId, $url, $typeId, $authorId, $sortOrder, $description]);
        return (int)$this->db->lastInsertId();
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $ctx
     */
    private function render(array $data, array $ctx = []): string
    {
        ob_start();
        courseLinksRender($data, $ctx + [
            'base' => '/lsapp',
            'courseId' => 'COURSE001',
            'csrfToken' => 'tok-123',
            'message' => '',
            'messageType' => '',
            'draft' => null,
        ]);
        return (string)ob_get_clean();
    }

    /**
     * @return array{id: int, url: string, link_type_id: int, link_type_name: string, url_type: string, description: string, can_manage: bool}
     */
    private function link(int $id, bool $canManage, string $url = 'https://example.com/a?b=1&c=2', string $type = 'ELM Direct Link', string $urlType = 'url'): array
    {
        return [
            'id' => $id, 'url' => $url, 'link_type_id' => 1, 'link_type_name' => $type,
            'url_type' => $urlType, 'description' => 'About <this>', 'can_manage' => $canManage,
        ];
    }

    /** @return list<array{id: int, name: string, url_type: string}> */
    private function types(): array
    {
        return [['id' => 1, 'name' => 'ELM Direct Link', 'url_type' => 'url'], ['id' => 4, 'name' => 'Production Path', 'url_type' => 'path']];
    }

    // ── Loader ───────────────────────────────────────────────────────────

    public function testLoaderReturnsThisCoursesLinksInSortOrder(): void
    {
        $this->insertLink('COURSE001', 1, 4, 'X:\\b', 2);
        $this->insertLink('COURSE001', 1, 1, 'https://a.example', 1);
        $this->insertLink('COURSE002', 1, 1, 'https://other.example');

        $data = courseLinksLoad($this->db, 'COURSE001', new \Actor('TEST003', 3, 0));

        $this->assertSame(['https://a.example', 'X:\\b'], array_column($data['links'], 'url'));
        $this->assertSame(['ELM Direct Link', 'Production Path'], array_column($data['links'], 'link_type_name'));
        $this->assertSame(['url', 'path'], array_column($data['links'], 'url_type'));
    }

    public function testLoaderGrantsManageToAuthorAndAdminOnly(): void
    {
        $this->insertLink('COURSE001', 1, 1, 'https://mine.example', 1);
        $this->insertLink('COURSE001', 3, 1, 'https://theirs.example', 2);
        $this->insertLink('COURSE001', null, 1, 'https://imported.example', 3);

        $user = courseLinksLoad($this->db, 'COURSE001', new \Actor('TEST001', 1, 0));
        $admin = courseLinksLoad($this->db, 'COURSE001', new \Actor('TEST002', 2, 2));

        $this->assertSame([true, false, false], array_column($user['links'], 'can_manage'));
        $this->assertSame([true, true, true], array_column($admin['links'], 'can_manage'));
    }

    public function testLoaderListsLinkTypes(): void
    {
        $types = courseLinksLoad($this->db, 'COURSE001', new \Actor('TEST001', 1, 0))['linkTypes'];

        $this->assertSame(['id' => 1, 'name' => 'ELM Direct Link', 'url_type' => 'url'], $types[0]);
        $this->assertCount(8, $types);
    }

    // ── Template ─────────────────────────────────────────────────────────

    public function testTemplateRendersFromSuppliedDataWithoutADatabase(): void
    {
        $saved = $GLOBALS['db'] ?? null;
        $GLOBALS['db'] = null;
        try {
            $html = $this->render(['links' => [$this->link(7, false)], 'linkTypes' => $this->types()]);
        } finally {
            $GLOBALS['db'] = $saved;
        }

        $this->assertHtmlContainsOnce($html, 'id="course-links-section"');
        $this->assertStringContainsString('href="https://example.com/a?b=1&amp;c=2"', $html);
        $this->assertStringContainsString('About &lt;this&gt;', $html);
        $this->assertStringContainsString('value="tok-123"', $html);
        $this->assertStringNotContainsString('<html', $html);
    }

    public function testTemplateKeepsHtmxContract(): void
    {
        $html = $this->render(['links' => [$this->link(7, true)], 'linkTypes' => $this->types()]);

        $this->assertStringContainsString('hx-post="/lsapp/course.php?id=COURSE001"', $html);
        $this->assertStringContainsString('hx-target="#course-links-section"', $html);
        foreach (['add_link', 'edit_link', 'delete_link'] as $action) {
            $this->assertStringContainsString('name="action" value="' . $action . '"', $html);
        }
        $this->assertStringContainsString('name="link_id" value="7"', $html);
    }

    public function testTemplateShowsManageControlsOnlyWhenAllowed(): void
    {
        $html = $this->render(['links' => [$this->link(7, false)], 'linkTypes' => $this->types()]);

        $this->assertStringNotContainsString('value="edit_link"', $html);
        $this->assertStringNotContainsString('value="delete_link"', $html);
        $this->assertStringContainsString('value="add_link"', $html, 'anyone can add');
    }

    public function testTemplateEditFormWorksWithoutJavaScript(): void
    {
        $html = $this->render(['links' => [$this->link(7, true)], 'linkTypes' => $this->types()]);

        $this->assertStringNotContainsString('onclick=', $html);
        $this->assertMatchesRegularExpression('#<details[^>]*>\s*<summary[^>]*>.*?Edit link.*?</summary>.*?value="edit_link"#s', $html);
    }

    public function testTemplateShowsPathsAsTextAndNeverLinksUnsafeUrls(): void
    {
        $html = $this->render(['links' => [
            $this->link(1, false, '\\\\server\\share', 'LAN Path', 'path'),
            $this->link(2, false, 'javascript:alert(1)'),
        ], 'linkTypes' => $this->types()]);

        $this->assertStringContainsString('<code class="small text-break">\\\\server\\share</code>', $html);
        $this->assertStringNotContainsString('href="javascript:', $html);
        $this->assertStringContainsString('<code class="small text-break">javascript:alert(1)</code>', $html);
    }

    public function testTemplateShowsResultMessage(): void
    {
        $html = $this->render(['links' => [], 'linkTypes' => $this->types()], ['message' => 'Invalid URL or path for this link type.', 'messageType' => 'danger']);

        $this->assertStringContainsString('alert-danger', $html);
        $this->assertStringContainsString('role="alert"', $html);
        $this->assertStringContainsString('Invalid URL or path for this link type.', $html);
    }

    public function testTemplateKeepsARejectedAddOpenWithWhatWasTyped(): void
    {
        $html = $this->render(['links' => [], 'linkTypes' => $this->types()], [
            'draft' => ['link_id' => 0, 'link_type_id' => 4, 'url' => 'not<a>path', 'description' => 'Typed'],
        ]);

        $this->assertMatchesRegularExpression('#<details open>\s*<summary[^>]*>Add a link</summary>#', $html);
        $this->assertStringContainsString('value="not&lt;a&gt;path"', $html);
        $this->assertStringContainsString('value="Typed"', $html);
        $this->assertMatchesRegularExpression('#<option value="4" selected>Production Path</option>#', $html);
    }

    public function testTemplateKeepsARejectedEditOpenWithWhatWasTyped(): void
    {
        $html = $this->render(['links' => [$this->link(7, true), $this->link(8, true)], 'linkTypes' => $this->types()], [
            'draft' => ['link_id' => 8, 'link_type_id' => 1, 'url' => 'ftp://typed', 'description' => ''],
        ]);

        $this->assertSame(1, substr_count($html, '<details class="mt-1" open>'), 'only the rejected link opens');
        $this->assertStringContainsString('value="ftp://typed"', $html);
        $this->assertDoesNotMatchRegularExpression('#<details open>\s*<summary[^>]*>Add a link#', $html);
    }

    public function testTemplateShowsEmptyStateAndCount(): void
    {
        $this->assertStringContainsString('No links yet.', $this->render(['links' => [], 'linkTypes' => $this->types()]));

        $html = $this->render(['links' => [$this->link(1, false), $this->link(2, false)], 'linkTypes' => $this->types()]);
        $this->assertMatchesRegularExpression('#<span class="badge[^"]*">2</span>#', $html);
    }
}
