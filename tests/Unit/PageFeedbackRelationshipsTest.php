<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use InvalidArgumentException;

class PageFeedbackRelationshipsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/page_feedback_service.php';
        require_once __DIR__ . '/../../includes/page_feedback_relationship_service.php';
    }

    private function makeThread(string $body = 'note'): array
    {
        return createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => $body,
        ], 'TEST001');
    }

    public function testAddParentRelationshipPersistsRow(): void
    {
        $child = $this->makeThread('child');
        $parent = $this->makeThread('parent');

        $row = addPageFeedbackRelationship($this->db, (int)$child['id'], (int)$parent['id'], 'parent', 'TEST001');

        $this->assertSame((int)$child['id'], (int)$row['source_id']);
        $this->assertSame((int)$parent['id'], (int)$row['target_id']);
        $this->assertSame('parent', $row['type']);
    }

    public function testAddBlocksRelationshipPersistsRow(): void
    {
        $blocker = $this->makeThread('blocker');
        $blocked = $this->makeThread('blocked');

        $row = addPageFeedbackRelationship($this->db, (int)$blocker['id'], (int)$blocked['id'], 'blocks', 'TEST001');

        $this->assertSame('blocks', $row['type']);
    }

    public function testCannotRelateThreadToItself(): void
    {
        $a = $this->makeThread();
        $this->expectException(InvalidArgumentException::class);
        addPageFeedbackRelationship($this->db, (int)$a['id'], (int)$a['id'], 'parent', 'TEST001');
    }

    public function testCannotAddDuplicateRelationship(): void
    {
        $a = $this->makeThread();
        $b = $this->makeThread();
        addPageFeedbackRelationship($this->db, (int)$a['id'], (int)$b['id'], 'blocks', 'TEST001');

        $this->expectException(InvalidArgumentException::class);
        addPageFeedbackRelationship($this->db, (int)$a['id'], (int)$b['id'], 'blocks', 'TEST001');
    }

    public function testThreadCanHaveOnlyOneParent(): void
    {
        $child = $this->makeThread('child');
        $parentA = $this->makeThread('parent A');
        $parentB = $this->makeThread('parent B');

        addPageFeedbackRelationship($this->db, (int)$child['id'], (int)$parentA['id'], 'parent', 'TEST001');

        $this->expectException(InvalidArgumentException::class);
        addPageFeedbackRelationship($this->db, (int)$child['id'], (int)$parentB['id'], 'parent', 'TEST001');
    }

    public function testParentChainCannotBeCircular(): void
    {
        // a -> b -> c, then attempting c -> a would close the loop.
        $a = $this->makeThread('a');
        $b = $this->makeThread('b');
        $c = $this->makeThread('c');

        addPageFeedbackRelationship($this->db, (int)$a['id'], (int)$b['id'], 'parent', 'TEST001');
        addPageFeedbackRelationship($this->db, (int)$b['id'], (int)$c['id'], 'parent', 'TEST001');

        $this->expectException(InvalidArgumentException::class);
        addPageFeedbackRelationship($this->db, (int)$c['id'], (int)$a['id'], 'parent', 'TEST001');
    }

    public function testBlocksChainCannotBeCircular(): void
    {
        // Direct mutual block: a blocks b, then b blocks a is a deadlock.
        $a = $this->makeThread('a');
        $b = $this->makeThread('b');
        addPageFeedbackRelationship($this->db, (int)$a['id'], (int)$b['id'], 'blocks', 'TEST001');
        $this->expectException(InvalidArgumentException::class);
        addPageFeedbackRelationship($this->db, (int)$b['id'], (int)$a['id'], 'blocks', 'TEST001');
    }

    public function testTransitiveBlocksCycleRejected(): void
    {
        // a blocks b, b blocks c, c blocks a closes a 3-node loop.
        $a = $this->makeThread('a');
        $b = $this->makeThread('b');
        $c = $this->makeThread('c');
        addPageFeedbackRelationship($this->db, (int)$a['id'], (int)$b['id'], 'blocks', 'TEST001');
        addPageFeedbackRelationship($this->db, (int)$b['id'], (int)$c['id'], 'blocks', 'TEST001');
        $this->expectException(InvalidArgumentException::class);
        addPageFeedbackRelationship($this->db, (int)$c['id'], (int)$a['id'], 'blocks', 'TEST001');
    }

    public function testInvalidRelationshipTypeRejected(): void
    {
        $a = $this->makeThread();
        $b = $this->makeThread();
        $this->expectException(InvalidArgumentException::class);
        addPageFeedbackRelationship($this->db, (int)$a['id'], (int)$b['id'], 'depends_on', 'TEST001');
    }

    public function testListRelationshipsReturnsParentSubIssuesBlocksAndBlockedBy(): void
    {
        $root = $this->makeThread('root');
        $childA = $this->makeThread('child A');
        $childB = $this->makeThread('child B');
        $blockedByRoot = $this->makeThread('blocked by root');
        $blocksRoot = $this->makeThread('blocks root');
        $rootParent = $this->makeThread('root parent');

        addPageFeedbackRelationship($this->db, (int)$root['id'], (int)$rootParent['id'], 'parent', 'TEST001');
        addPageFeedbackRelationship($this->db, (int)$childA['id'], (int)$root['id'], 'parent', 'TEST001');
        addPageFeedbackRelationship($this->db, (int)$childB['id'], (int)$root['id'], 'parent', 'TEST001');
        addPageFeedbackRelationship($this->db, (int)$root['id'], (int)$blockedByRoot['id'], 'blocks', 'TEST001');
        addPageFeedbackRelationship($this->db, (int)$blocksRoot['id'], (int)$root['id'], 'blocks', 'TEST001');

        $rels = listPageFeedbackRelationships($this->db, (int)$root['id']);

        $this->assertSame((int)$rootParent['id'], (int)$rels['parent']['target_id']);
        $this->assertCount(2, $rels['sub_issues']);
        $this->assertCount(1, $rels['blocks']);
        $this->assertSame((int)$blockedByRoot['id'], (int)$rels['blocks'][0]['target_id']);
        $this->assertCount(1, $rels['blocked_by']);
        $this->assertSame((int)$blocksRoot['id'], (int)$rels['blocked_by'][0]['source_id']);
    }

    public function testRemoveRelationshipDeletesRow(): void
    {
        $a = $this->makeThread();
        $b = $this->makeThread();
        $row = addPageFeedbackRelationship($this->db, (int)$a['id'], (int)$b['id'], 'blocks', 'TEST001');

        removePageFeedbackRelationship($this->db, (int)$row['id']);

        $remaining = listPageFeedbackRelationships($this->db, (int)$a['id']);
        $this->assertCount(0, $remaining['blocks']);
    }

    public function testDeletingThreadCascadesRelationships(): void
    {
        $a = $this->makeThread();
        $b = $this->makeThread();
        addPageFeedbackRelationship($this->db, (int)$a['id'], (int)$b['id'], 'parent', 'TEST001');

        $this->db->exec("DELETE FROM page_feedback_threads WHERE id = " . (int)$b['id']);

        $remaining = listPageFeedbackRelationships($this->db, (int)$a['id']);
        $this->assertNull($remaining['parent']);
    }

    public function testListReturnsThreadsWithOpenBlockedByRelationships(): void
    {
        // Used to render the "Blocked" badge on the kanban without a
        // per-card query — one JOIN-flavoured lookup, then rendering
        // checks set membership.
        $blocked = $this->makeThread('blocked');
        $blocker = $this->makeThread('blocker');
        addPageFeedbackRelationship($this->db, (int)$blocker['id'], (int)$blocked['id'], 'blocks', 'TEST001');

        $ids = listPageFeedbackBlockedThreadIds($this->db);
        $this->assertContains((int)$blocked['id'], $ids);
        $this->assertNotContains((int)$blocker['id'], $ids);
    }

    public function testSubIssueRollupCountsTotalAndDone(): void
    {
        $parent = $this->makeThread('parent');
        $childA = $this->makeThread('child A');
        $childB = $this->makeThread('child B');
        $childC = $this->makeThread('child C');
        addPageFeedbackRelationship($this->db, (int)$childA['id'], (int)$parent['id'], 'parent', 'TEST001');
        addPageFeedbackRelationship($this->db, (int)$childB['id'], (int)$parent['id'], 'parent', 'TEST001');
        addPageFeedbackRelationship($this->db, (int)$childC['id'], (int)$parent['id'], 'parent', 'TEST001');
        $this->db->exec("UPDATE page_feedback_threads SET status='closed' WHERE id IN (" . (int)$childA['id'] . ',' . (int)$childB['id'] . ")");

        $rollup = listPageFeedbackSubIssueRollup($this->db);

        $this->assertArrayHasKey((int)$parent['id'], $rollup);
        $this->assertSame(3, $rollup[(int)$parent['id']]['total']);
        $this->assertSame(2, $rollup[(int)$parent['id']]['done']);
    }

    public function testSubIssueRollupOmitsThreadsWithoutChildren(): void
    {
        $lonely = $this->makeThread('no children');
        $rollup = listPageFeedbackSubIssueRollup($this->db);
        $this->assertArrayNotHasKey((int)$lonely['id'], $rollup);
    }

    public function testClosedBlockerDoesNotMarkBlocked(): void
    {
        $blocked = $this->makeThread('blocked');
        $blocker = $this->makeThread('blocker');
        addPageFeedbackRelationship($this->db, (int)$blocker['id'], (int)$blocked['id'], 'blocks', 'TEST001');
        $this->db->exec("UPDATE page_feedback_threads SET status='closed' WHERE id=" . (int)$blocker['id']);

        $ids = listPageFeedbackBlockedThreadIds($this->db);
        $this->assertNotContains((int)$blocked['id'], $ids);
    }
}
