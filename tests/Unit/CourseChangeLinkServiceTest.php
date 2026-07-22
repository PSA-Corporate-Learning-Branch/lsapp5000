<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/includes/course_change_link_service.php';

/**
 * #294: the change-request edit form re-submits existing links in the same
 * hyperlinks[] fields as new ones, so the old "delete all + reinsert" rewrote
 * every link on every submit — logging a spurious link_added (and churning the
 * audit log) for links nobody touched. diffChangeLinks() reconciles the
 * submitted set against what's stored so only genuine adds/removes are written.
 * Pure function, no DB.
 */
class CourseChangeLinkServiceTest extends TestCase
{
    public function testUnchangedLinksProduceNoDiff(): void
    {
        $existing = [['id' => 1, 'url' => 'https://a.example/doc', 'description' => 'Design doc']];
        $submitted = [['url' => 'https://a.example/doc', 'description' => 'Design doc']];

        $diff = diffChangeLinks($existing, $submitted);

        $this->assertSame([], $diff['insert']);
        $this->assertSame([], $diff['delete']);
    }

    public function testNewLinkIsInserted(): void
    {
        $diff = diffChangeLinks([], [['url' => 'https://a.example/new', 'description' => 'New']]);

        $this->assertCount(1, $diff['insert']);
        $this->assertSame('https://a.example/new', $diff['insert'][0]['url']);
        $this->assertSame([], $diff['delete']);
    }

    public function testRemovedLinkIsDeletedWithItsId(): void
    {
        $existing = [['id' => 7, 'url' => 'https://a.example/gone', 'description' => 'Bye']];

        $diff = diffChangeLinks($existing, []);

        $this->assertSame([], $diff['insert']);
        $this->assertCount(1, $diff['delete']);
        $this->assertSame(7, $diff['delete'][0]['id']);
        $this->assertSame('https://a.example/gone', $diff['delete'][0]['url']);
    }

    public function testEntityEncodedDescriptionCountsAsUnchanged(): void
    {
        // The stored description was HTML-encoded on the way in; the pre-filled
        // form round-trips it back as the decoded text. Both must be treated as
        // the same link so it isn't churned (the encoding heart of #294).
        $existing = [['id' => 1, 'url' => 'https://a.example/x', 'description' => 'Report &amp; Analysis']];
        $submitted = [['url' => 'https://a.example/x', 'description' => 'Report & Analysis']];

        $diff = diffChangeLinks($existing, $submitted);

        $this->assertSame([], $diff['insert']);
        $this->assertSame([], $diff['delete']);
    }

    public function testEditedDescriptionIsRemoveAndAdd(): void
    {
        $existing = [['id' => 3, 'url' => 'https://a.example/x', 'description' => 'Old label']];
        $submitted = [['url' => 'https://a.example/x', 'description' => 'New label']];

        $diff = diffChangeLinks($existing, $submitted);

        $this->assertCount(1, $diff['insert']);
        $this->assertSame('New label', $diff['insert'][0]['description']);
        $this->assertCount(1, $diff['delete']);
        $this->assertSame(3, $diff['delete'][0]['id']);
    }

    public function testMixedAddKeepRemove(): void
    {
        $existing = [
            ['id' => 1, 'url' => 'https://a.example/keep', 'description' => 'Keep'],
            ['id' => 2, 'url' => 'https://a.example/drop', 'description' => 'Drop'],
        ];
        $submitted = [
            ['url' => 'https://a.example/keep', 'description' => 'Keep'],   // unchanged
            ['url' => 'https://a.example/add', 'description' => 'Add'],     // new
        ];

        $diff = diffChangeLinks($existing, $submitted);

        $this->assertCount(1, $diff['insert']);
        $this->assertSame('https://a.example/add', $diff['insert'][0]['url']);
        $this->assertCount(1, $diff['delete']);
        $this->assertSame(2, $diff['delete'][0]['id']);
    }
}
