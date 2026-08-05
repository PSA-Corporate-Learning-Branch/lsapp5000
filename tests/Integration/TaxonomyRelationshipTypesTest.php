<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class TaxonomyRelationshipTypesTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // Taxonomy management requires admin; TEST002 is already role_level 2.
        $this->db->exec("UPDATE people SET role_level = 2, Super = '1' WHERE IDIR = 'TEST002'");
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function post(array $post): array
    {
        return $this->requestPage(
            'taxonomy.php',
            ['tab' => 'relationship_types'],
            array_merge(['csrf_token' => 'valid-csrf'], $post),
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );
    }

    public function testCreateDirectionalTypePersistsInverseLabel(): void
    {
        $response = $this->post([
            'action' => 'create',
            'name' => 'Corequisite',
            'inverse_name' => 'Corequisite of',
            'directionality' => 'directional',
            'slug' => 'corequisite',
            'display_order' => '30',
        ]);
        $this->assertPageRenders($response);

        $row = $this->db->query("SELECT * FROM relationship_types WHERE slug = 'corequisite'")->fetch();
        $this->assertNotFalse($row);
        $this->assertSame('Corequisite', $row['name']);
        $this->assertSame('Corequisite of', $row['inverse_name']);
        $this->assertSame('directional', $row['directionality']);
    }

    public function testCreateSymmetricTypeStoresNullInverse(): void
    {
        $this->post([
            'action' => 'create',
            'name' => 'Companion',
            'inverse_name' => 'ignored when symmetric',
            'directionality' => 'symmetric',
        ]);
        $row = $this->db->query("SELECT * FROM relationship_types WHERE name = 'Companion'")->fetch();
        $this->assertNotFalse($row);
        $this->assertNull($row['inverse_name']);
        $this->assertSame('symmetric', $row['directionality']);
    }

    public function testCreateRejectsBlankName(): void
    {
        $before = (int)$this->db->query("SELECT COUNT(*) FROM relationship_types")->fetchColumn();
        $response = $this->post(['action' => 'create', 'name' => '', 'directionality' => 'directional']);
        $this->assertPageRenders($response);
        $after = (int)$this->db->query("SELECT COUNT(*) FROM relationship_types")->fetchColumn();
        $this->assertSame($before, $after);
    }

    public function testDuplicateNameRejected(): void
    {
        $this->post(['action' => 'create', 'name' => 'Prerequisite', 'directionality' => 'directional']);
        $count = (int)$this->db->query("SELECT COUNT(*) FROM relationship_types WHERE name = 'Prerequisite'")->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testDeleteBlockedWhenTypeInUse(): void
    {
        $prereqId = (int)$this->db->query("SELECT id FROM relationship_types WHERE slug = 'prerequisite'")->fetchColumn();
        $this->db->exec("INSERT INTO courses_related_courses (course_id, related_course_id, relationship_type_id) VALUES ('COURSE001', 'COURSE002', $prereqId)");

        $response = $this->post(['action' => 'delete', 'id' => (string)$prereqId]);
        $this->assertPageRenders($response);

        $stillThere = (int)$this->db->query("SELECT COUNT(*) FROM relationship_types WHERE id = $prereqId")->fetchColumn();
        $this->assertSame(1, $stillThere);
    }

    public function testDeleteUnusedTypeSucceeds(): void
    {
        $seriesId = (int)$this->db->query("SELECT id FROM relationship_types WHERE slug = 'series'")->fetchColumn();
        $response = $this->post(['action' => 'delete', 'id' => (string)$seriesId]);
        $this->assertPageRenders($response);
        $gone = (int)$this->db->query("SELECT COUNT(*) FROM relationship_types WHERE id = $seriesId")->fetchColumn();
        $this->assertSame(0, $gone);
    }
}
