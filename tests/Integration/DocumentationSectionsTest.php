<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class DocumentationSectionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/guides/x.md', 'x.md', 'docs/guides', 'Guide X', '# x', 'sha', 4, '2026-07-25 00:00:00')"
        );
    }

    public function testNonAdminIsForbidden(): void
    {
        $response = $this->requestPage(
            'documentation/sections.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertSame(403, $response['status']);
    }

    public function testAdminSeesSectionsAdmin(): void
    {
        $response = $this->requestPage(
            'documentation/sections.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Documentation sections', $response['body']);
        $this->assertStringContainsString('New section', $response['body']);
    }

    public function testLandingFeaturesGlobalSectionButNotOtherTeams(): void
    {
        require_once __DIR__ . '/../../includes/documentation_section_service.php';

        $global = createDocumentationSection($this->db, 'Getting Started')['id'];
        addDocumentationSectionPage($this->db, $global, 'docs/guides/x.md');

        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/guides/ops.md', 'ops.md', 'docs/guides', 'Ops Runbook', '# x', 'sha', 4, '2026-07-25 00:00:00')"
        );
        $ops = createDocumentationSection($this->db, 'Operations Only')['id'];
        addDocumentationSectionPage($this->db, $ops, 'docs/guides/ops.md');
        setDocumentationSectionTeams($this->db, $ops, ['Operations']);

        $response = $this->requestPage(
            'documentation/index.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertPageRenders($response);
        // Global section is featured for everyone.
        $this->assertStringContainsString('Getting Started', $response['body']);
        $this->assertStringContainsString('Guide X', $response['body']);
        // TEST002 is not on the Operations team, so that section is not featured.
        $this->assertStringNotContainsString('Operations Only', $response['body']);
    }

    public function testAdminCreatesSection(): void
    {
        $this->requestPage(
            'documentation/sections.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'create_section',
                'name' => 'Onboarding',
                'description' => 'Start here',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            [],
            'POST'
        );

        $row = $this->db->query("SELECT name, description FROM doc_sections WHERE name = 'Onboarding'")->fetch();
        $this->assertNotFalse($row, 'The section should have been created.');
        $this->assertSame('Start here', $row['description']);
    }
}
