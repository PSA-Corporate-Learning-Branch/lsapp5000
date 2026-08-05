<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * End-to-end render + CRUD for the completion-model admin, now folded into
 * taxonomy.php?tab=completion_models (the standalone course_models_admin.php is a
 * 301 redirect). The tab handler lives in includes/taxonomy_service_tab.php.
 */
class CompletionModelsAdminTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // TEST002 must be an admin (role_level >= 1) to manage models.
        $this->db->exec("UPDATE people SET role_level = 1 WHERE IDIR = 'TEST002'");
    }

    private function admin(): array
    {
        return ['REMOTE_USER' => 'IDIR\\TEST002'];
    }

    public function testPageRendersWithSeededModels(): void
    {
        $response = $this->requestPage('taxonomy.php', ['tab' => 'completion_models'], [], $this->admin());
        $this->assertPageRenders($response);
        $this->assertStringContainsString('Completion Models', $response['body']);
        $this->assertStringContainsString('Cohort / Facilitated', $response['body']);
        $this->assertStringContainsString('Resource / Public', $response['body']);
    }

    public function testCreateModel(): void
    {
        $response = $this->requestPage(
            'taxonomy.php',
            ['tab' => 'completion_models'],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'create',
                'name' => 'Microlearning',
                'slug' => '',
                'description' => 'Bite-sized',
                'is_active' => '1',
                'enables_completion_tracking' => '1',
                'default_publish_target' => 'private',
            ],
            $this->admin(),
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertNull($response['error'] ?? null);

        $row = $this->db->query("SELECT name, default_publish_target FROM completion_models WHERE slug = 'microlearning'")->fetch();
        $this->assertSame('Microlearning', $row['name']);
        $this->assertSame('private', $row['default_publish_target']);
    }

    public function testCreateRejectsDuplicateSlug(): void
    {
        $response = $this->requestPage(
            'taxonomy.php',
            ['tab' => 'completion_models'],
            ['csrf_token' => 'valid-csrf', 'action' => 'create', 'name' => 'Cohort copy', 'slug' => 'cohort'],
            $this->admin(),
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertFlashMessage($response, 'already exists', 'danger');
        // No second 'cohort' row created.
        $this->assertSame('1', (string)$this->db->query("SELECT COUNT(*) FROM completion_models WHERE slug = 'cohort'")->fetchColumn());
    }

    public function testDeleteUnreferencedModel(): void
    {
        $this->db->exec("INSERT INTO completion_models (slug, name) VALUES ('throwaway', 'Throwaway')");
        $id = (int)$this->db->query("SELECT id FROM completion_models WHERE slug = 'throwaway'")->fetchColumn();

        $response = $this->requestPage(
            'taxonomy.php',
            ['tab' => 'completion_models'],
            ['csrf_token' => 'valid-csrf', 'action' => 'delete', 'id' => (string)$id],
            $this->admin(),
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertNull($response['error'] ?? null);
        $this->assertFalse($this->db->query("SELECT 1 FROM completion_models WHERE slug = 'throwaway'")->fetchColumn());
    }

    public function testNonAdminIsDenied(): void
    {
        $this->db->exec("UPDATE people SET role_level = 0 WHERE IDIR = 'TEST002'");
        $response = $this->requestPage('taxonomy.php', ['tab' => 'completion_models'], [], $this->admin());
        // requireAuth(1) blocks non-admins — page must not render its management UI.
        $this->assertStringNotContainsString('Add a completion model', $response['body'] ?? '');
    }
}
