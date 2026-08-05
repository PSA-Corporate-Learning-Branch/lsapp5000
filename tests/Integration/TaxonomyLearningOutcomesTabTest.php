<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class TaxonomyLearningOutcomesTabTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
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
            ['tab' => 'learning_outcomes'],
            array_merge(['csrf_token' => 'valid-csrf'], $post),
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );
    }

    public function testLearningOutcomesTabRendersAndCreates(): void
    {
        $response = $this->post([
            'action' => 'create',
            'name' => 'Be privacy aware',
            'display_order' => '0',
        ]);
        $this->assertPageRenders($response);

        $row = $this->db->query("SELECT * FROM learning_outcomes WHERE name = 'Be privacy aware'")->fetch();
        $this->assertNotFalse($row);
        $this->assertSame('be-privacy-aware', $row['slug']);
    }

    public function testDeleteOutcomeBlockedWhenAttachedToCourse(): void
    {
        $this->db->exec("INSERT INTO learning_outcomes (name, slug) VALUES ('Attached outcome', 'attached-outcome')");
        $id = (int)$this->db->lastInsertId();
        $this->db->exec("INSERT INTO courses_learning_outcomes (course_id, learning_outcome_id, display_order) VALUES ('COURSE001', {$id}, 10)");

        $response = $this->post(['action' => 'delete', 'id' => (string)$id]);
        $this->assertPageRenders($response);

        $still = $this->db->query("SELECT COUNT(*) FROM learning_outcomes WHERE id = {$id}")->fetchColumn();
        $this->assertSame(1, (int)$still, 'attached outcome must not be deletable');
    }

    public function testDeleteUnusedOutcomeSucceeds(): void
    {
        $this->db->exec("INSERT INTO learning_outcomes (name, slug) VALUES ('Orphan outcome', 'orphan-outcome')");
        $id = (int)$this->db->lastInsertId();

        $response = $this->post(['action' => 'delete', 'id' => (string)$id]);
        $this->assertPageRenders($response);

        $gone = $this->db->query("SELECT COUNT(*) FROM learning_outcomes WHERE id = {$id}")->fetchColumn();
        $this->assertSame(0, (int)$gone);
    }
}
