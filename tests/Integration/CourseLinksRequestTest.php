<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Course links through course.php: normal POST (PRG), htmx fragment, and the
 * full page (#509).
 */
class CourseLinksRequestTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // TEST001 (id 1) plain user, TEST002 (id 2) super, TEST003 (id 3) plain user.
    }

    private function insertLink(string $courseId, ?int $authorId, string $url = 'https://original.example'): int
    {
        $stmt = $this->db->prepare('INSERT INTO courses_links (course_id, url, link_type_id, created_by_id) VALUES (?, ?, 1, ?)');
        $stmt->execute([$courseId, $url, $authorId]);
        return (int)$this->db->lastInsertId();
    }

    private function linkUrl(int $linkId): string|false
    {
        $stmt = $this->db->prepare('SELECT url FROM courses_links WHERE id = ?');
        $stmt->execute([$linkId]);
        return $stmt->fetchColumn();
    }

    /**
     * @param array<string, string> $post
     * @return array<string, mixed>
     */
    private function post(array $post, string $user = 'TEST001', bool $htmx = false): array
    {
        $server = ['REMOTE_USER' => 'IDIR\\' . $user];
        if ($htmx) {
            $server['HTTP_HX_REQUEST'] = 'true';
        }
        return $this->requestPage(
            'course.php',
            ['id' => 'COURSE001'],
            $post + ['csrf_token' => 'valid-csrf'],
            $server,
            ['csrf_token' => 'valid-csrf']
        );
    }

    public function testAddRedirectsWithFlash(): void
    {
        $response = $this->post(['action' => 'add_link', 'link_type_id' => '1', 'url' => 'https://new.example', 'description' => '']);

        $this->assertRedirectsTo($response, '/course.php?id=COURSE001');
        $this->assertFlashMessage($response, 'Link added.', 'success');
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM courses_links')->fetchColumn());
    }

    public function testForbiddenEditRedirectsWithErrorInsteadOfSilentlyRendering(): void
    {
        $linkId = $this->insertLink('COURSE001', 3);

        $response = $this->post(['action' => 'edit_link', 'link_id' => (string)$linkId, 'link_type_id' => '1', 'url' => 'https://hijack.example']);

        $this->assertRedirectsTo($response, '/course.php?id=COURSE001');
        $this->assertFlashMessage($response, 'your own links', 'danger');
        $this->assertSame('https://original.example', $this->linkUrl($linkId));
    }

    public function testAdminCannotDeleteAnotherCoursesLinkThroughThisCourse(): void
    {
        $linkId = $this->insertLink('COURSE002', 1);

        $response = $this->post(['action' => 'delete_link', 'link_id' => (string)$linkId], 'TEST002');

        $this->assertFlashMessage($response, 'no longer exists', 'warning');
        $this->assertSame('https://original.example', $this->linkUrl($linkId));
    }

    public function testHtmxRejectedAddShowsWhyAndKeepsWhatWasTyped(): void
    {
        $response = $this->post(
            ['action' => 'add_link', 'link_type_id' => '4', 'url' => 'https://not-a-path.example', 'description' => 'Keep me'],
            'TEST001',
            true
        );

        $this->assertPageRenders($response);
        $body = $response['body'];
        $this->assertStringStartsWith('<div id="course-links-section">', trim($body));
        $this->assertHtmlContainsOnce($body, 'id="course-links-section"');
        $this->assertStringContainsString('Invalid URL or path for this link type.', $body);
        $this->assertStringContainsString('alert-danger', $body);
        $this->assertStringContainsString('value="https://not-a-path.example"', $body);
        $this->assertStringContainsString('value="Keep me"', $body);
        $this->assertStringNotContainsString('<html', $body);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM courses_links')->fetchColumn());
    }

    public function testHtmxAddReturnsUpdatedSectionWithConfirmation(): void
    {
        $response = $this->post(['action' => 'add_link', 'link_type_id' => '1', 'url' => 'https://added.example', 'description' => ''], 'TEST001', true);

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Link added.', $response['body']);
        $this->assertStringContainsString('href="https://added.example"', $response['body']);
        $this->assertArrayNotHasKey('_flash', $response['session']);
    }

    public function testAuthorSeesManageControlsOnOwnLinkOnly(): void
    {
        $mine = $this->insertLink('COURSE001', 1, 'https://mine.example');
        $theirs = $this->insertLink('COURSE001', 3, 'https://theirs.example');

        $html = $this->renderPage('course.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertHtmlContainsOnce($html, 'id="course-links-section"');
        $this->assertStringContainsString('name="link_id" value="' . $mine . '"', $html);
        $this->assertStringNotContainsString('name="link_id" value="' . $theirs . '"', $html);
    }
}
