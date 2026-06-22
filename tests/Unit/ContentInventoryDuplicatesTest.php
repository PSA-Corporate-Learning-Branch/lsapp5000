<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * Tests for the content-inventory duplicate-detection service.
 *
 * Duplicates are keyed by (source, name, size_bytes): two files with the same
 * filename AND the same byte size are treated as identical content (there is no
 * content hash in the inventory). "Wasted" space for a group of N copies is
 * (N - 1) * size_bytes — what could be reclaimed if all but one copy were removed.
 */
class ContentInventoryDuplicatesTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        parent::setUp();

        require_once __DIR__ . '/../../includes/content_inventory_service.php';

        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $this->db->exec("CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            full_path TEXT NOT NULL UNIQUE,
            directory TEXT NOT NULL,
            name TEXT NOT NULL,
            extension TEXT,
            size_bytes INTEGER NOT NULL DEFAULT 0,
            modified_at TEXT,
            root_folder TEXT,
            queue_status TEXT,
            source TEXT NOT NULL DEFAULT 'learning'
        )");
    }

    /**
     * @param array<string,mixed> $o
     */
    private function add(array $o): void
    {
        $d = array_merge([
            'full_path' => 'E:\\X\\' . ($o['name'] ?? 'f') . '_' . uniqid('', true),
            'directory' => 'E:\\X\\dirA',
            'name' => 'file.txt',
            'extension' => '.txt',
            'size_bytes' => 100,
            'modified_at' => '2024-01-01 00:00:00',
            'root_folder' => 'course',
            'queue_status' => null,
            'source' => 'learning',
        ], $o);

        $this->db->prepare("INSERT INTO files
            (full_path, directory, name, extension, size_bytes, modified_at, root_folder, queue_status, source)
            VALUES (:full_path, :directory, :name, :extension, :size_bytes, :modified_at, :root_folder, :queue_status, :source)")
            ->execute($d);
    }

    // ---------- findDuplicateGroups ----------

    public function testFindsGroupAndComputesWastedSpace(): void
    {
        // 3 identical copies of captivate.css @ 50 bytes
        $this->add(['name' => 'captivate.css', 'extension' => '.css', 'size_bytes' => 50, 'directory' => 'E:\\X\\a']);
        $this->add(['name' => 'captivate.css', 'extension' => '.css', 'size_bytes' => 50, 'directory' => 'E:\\X\\b']);
        $this->add(['name' => 'captivate.css', 'extension' => '.css', 'size_bytes' => 50, 'directory' => 'E:\\X\\c']);

        $res = findDuplicateGroups($this->db);

        $this->assertCount(1, $res['groups']);
        $g = $res['groups'][0];
        $this->assertSame('captivate.css', $g['name']);
        $this->assertSame(50, (int) $g['size_bytes']);
        $this->assertSame(3, (int) $g['copies']);
        $this->assertSame(100, (int) $g['wasted_bytes']);   // (3-1)*50
        $this->assertSame(150, (int) $g['total_bytes']);     // 3*50
        $this->assertSame(3, (int) $g['folder_count']);      // 3 distinct directories
        $this->assertSame(1, (int) $res['total_groups']);
        $this->assertSame(100, (int) $res['total_wasted_bytes']);
    }

    public function testUniqueFilesAreNotDuplicates(): void
    {
        $this->add(['name' => 'unique-a.txt', 'directory' => 'E:\\X\\a']);
        $this->add(['name' => 'unique-b.txt', 'directory' => 'E:\\X\\b']);

        $res = findDuplicateGroups($this->db);
        $this->assertCount(0, $res['groups']);
        $this->assertSame(0, (int) $res['total_groups']);
    }

    public function testSameNameDifferentSizeAreDistinctGroups(): void
    {
        // captivate.css exists at two different sizes — these are different files,
        // each must be its own group (and only ones with >=2 copies count).
        $this->add(['name' => 'captivate.css', 'size_bytes' => 44, 'directory' => 'E:\\X\\a']);
        $this->add(['name' => 'captivate.css', 'size_bytes' => 44, 'directory' => 'E:\\X\\b']);
        $this->add(['name' => 'captivate.css', 'size_bytes' => 151, 'directory' => 'E:\\X\\c']); // unique size -> not a dup

        $res = findDuplicateGroups($this->db);
        $this->assertCount(1, $res['groups']);
        $this->assertSame(44, (int) $res['groups'][0]['size_bytes']);
        $this->assertSame(2, (int) $res['groups'][0]['copies']);
    }

    public function testGroupsAreScopedPerSource(): void
    {
        // same name+size in two sources -> two separate groups
        $this->add(['name' => 'logo.png', 'size_bytes' => 10, 'source' => 'learning', 'directory' => 'E:\\L\\a']);
        $this->add(['name' => 'logo.png', 'size_bytes' => 10, 'source' => 'learning', 'directory' => 'E:\\L\\b']);
        $this->add(['name' => 'logo.png', 'size_bytes' => 10, 'source' => 'public', 'directory' => 'E:\\P\\a']);
        $this->add(['name' => 'logo.png', 'size_bytes' => 10, 'source' => 'public', 'directory' => 'E:\\P\\b']);

        $all = findDuplicateGroups($this->db);
        $this->assertSame(2, (int) $all['total_groups']);

        $learningOnly = findDuplicateGroups($this->db, ['source' => 'learning']);
        $this->assertCount(1, $learningOnly['groups']);
        $this->assertSame('learning', $learningOnly['groups'][0]['source']);
        $this->assertSame(2, (int) $learningOnly['groups'][0]['copies']);
    }

    public function testRootFolderScopeCountsOnlyWithinFolder(): void
    {
        // 2 copies inside folder "time-leave", 1 elsewhere — folder-scoped query
        // must see only the 2 inside the folder.
        $this->add(['name' => 'img_trans.gif', 'size_bytes' => 43, 'root_folder' => 'time-leave', 'directory' => 'E:\\X\\time-leave\\a']);
        $this->add(['name' => 'img_trans.gif', 'size_bytes' => 43, 'root_folder' => 'time-leave', 'directory' => 'E:\\X\\time-leave\\b']);
        $this->add(['name' => 'img_trans.gif', 'size_bytes' => 43, 'root_folder' => 'other', 'directory' => 'E:\\X\\other\\a']);

        $scoped = findDuplicateGroups($this->db, ['root_folder' => 'time-leave']);
        $this->assertCount(1, $scoped['groups']);
        $this->assertSame(2, (int) $scoped['groups'][0]['copies']);

        $global = findDuplicateGroups($this->db);
        $this->assertSame(3, (int) $global['groups'][0]['copies']);
    }

    public function testExtensionFilter(): void
    {
        $this->add(['name' => 'a.css', 'extension' => '.css', 'size_bytes' => 10, 'directory' => 'E:\\X\\a']);
        $this->add(['name' => 'a.css', 'extension' => '.css', 'size_bytes' => 10, 'directory' => 'E:\\X\\b']);
        $this->add(['name' => 'b.gif', 'extension' => '.gif', 'size_bytes' => 10, 'directory' => 'E:\\X\\a']);
        $this->add(['name' => 'b.gif', 'extension' => '.gif', 'size_bytes' => 10, 'directory' => 'E:\\X\\b']);

        $css = findDuplicateGroups($this->db, ['extension' => '.css']);
        $this->assertCount(1, $css['groups']);
        $this->assertSame('a.css', $css['groups'][0]['name']);
    }

    public function testMinCopiesThreshold(): void
    {
        $this->add(['name' => 'pair.txt', 'size_bytes' => 5, 'directory' => 'E:\\X\\a']);
        $this->add(['name' => 'pair.txt', 'size_bytes' => 5, 'directory' => 'E:\\X\\b']);
        $this->add(['name' => 'trio.txt', 'size_bytes' => 5, 'directory' => 'E:\\X\\a']);
        $this->add(['name' => 'trio.txt', 'size_bytes' => 5, 'directory' => 'E:\\X\\b']);
        $this->add(['name' => 'trio.txt', 'size_bytes' => 5, 'directory' => 'E:\\X\\c']);

        $res = findDuplicateGroups($this->db, ['min_copies' => 3]);
        $this->assertCount(1, $res['groups']);
        $this->assertSame('trio.txt', $res['groups'][0]['name']);
    }

    public function testSortByWastedDescendingIsDefault(): void
    {
        // small group of big files vs big group of tiny files
        $this->add(['name' => 'big.mp4', 'size_bytes' => 1000, 'directory' => 'E:\\X\\a']);
        $this->add(['name' => 'big.mp4', 'size_bytes' => 1000, 'directory' => 'E:\\X\\b']); // wasted 1000
        for ($i = 0; $i < 5; $i++) {
            $this->add(['name' => 'tiny.gif', 'size_bytes' => 100, 'directory' => 'E:\\X\\d' . $i]); // wasted 400
        }

        $res = findDuplicateGroups($this->db);
        $this->assertSame('big.mp4', $res['groups'][0]['name']);
        $this->assertSame('tiny.gif', $res['groups'][1]['name']);

        $byCopies = findDuplicateGroups($this->db, ['sort' => 'copies_desc']);
        $this->assertSame('tiny.gif', $byCopies['groups'][0]['name']);
    }

    public function testPaginationLimitsGroupsButTotalsReflectAll(): void
    {
        for ($g = 0; $g < 5; $g++) {
            $this->add(['name' => "dup$g.txt", 'size_bytes' => 10 * ($g + 1), 'directory' => 'E:\\X\\a']);
            $this->add(['name' => "dup$g.txt", 'size_bytes' => 10 * ($g + 1), 'directory' => 'E:\\X\\b']);
        }

        $page = findDuplicateGroups($this->db, ['limit' => 2, 'offset' => 0]);
        $this->assertCount(2, $page['groups']);
        $this->assertSame(5, (int) $page['total_groups']);

        $page2 = findDuplicateGroups($this->db, ['limit' => 2, 'offset' => 4]);
        $this->assertCount(1, $page2['groups']);
    }

    public function testTrashedCopiesAreExcludedFromDuplicateDetection(): void
    {
        // 3 live copies + 2 already-trashed (queue_status='completed') copies of the same file.
        // Trashed rows linger in the table until purge, but they no longer occupy the live
        // tree, so they must not inflate copy counts or reclaimable totals.
        for ($i = 0; $i < 3; $i++) {
            $this->add(['name' => 'c.css', 'size_bytes' => 10, 'source' => 'public', 'directory' => "E:\\X\\live$i", 'full_path' => "E:\\X\\live$i\\c.css"]);
        }
        for ($i = 0; $i < 2; $i++) {
            $this->add(['name' => 'c.css', 'size_bytes' => 10, 'source' => 'public', 'queue_status' => 'completed', 'directory' => "E:\\X\\trash$i", 'full_path' => "E:\\X\\trash$i\\c.css"]);
        }

        $res = findDuplicateGroups($this->db, ['source' => 'public']);
        $this->assertCount(1, $res['groups']);
        $this->assertSame(3, (int) $res['groups'][0]['copies']);        // live only, not 5
        $this->assertSame(20, (int) $res['groups'][0]['wasted_bytes']); // (3-1)*10
        $this->assertSame(20, (int) $res['total_wasted_bytes']);

        $live = $this->db->query("SELECT name, size_bytes, source FROM files WHERE queue_status IS NULL")->fetchAll();
        $map = duplicateCountsForFiles($this->db, $live);
        $this->assertSame(3, $map[duplicateGroupKey('c.css', 10, 'public')]);

        $loc = duplicateLocations($this->db, 'c.css', 10, 'public');
        $this->assertSame(3, (int) $loc['total']);
        $this->assertCount(3, $loc['files']);
    }

    public function testInFlightFlaggedCopiesStillCountAsDuplicates(): void
    {
        // pending/approved copies are flagged but NOT yet trashed — they still occupy disk,
        // so they remain real duplicates and must keep counting.
        $this->add(['name' => 'd.css', 'size_bytes' => 5, 'source' => 'public', 'queue_status' => null, 'directory' => 'E:\\X\\a', 'full_path' => 'E:\\X\\a\\d.css']);
        $this->add(['name' => 'd.css', 'size_bytes' => 5, 'source' => 'public', 'queue_status' => 'pending', 'directory' => 'E:\\X\\b', 'full_path' => 'E:\\X\\b\\d.css']);
        $this->add(['name' => 'd.css', 'size_bytes' => 5, 'source' => 'public', 'queue_status' => 'approved', 'directory' => 'E:\\X\\c', 'full_path' => 'E:\\X\\c\\d.css']);

        $res = findDuplicateGroups($this->db, ['source' => 'public']);
        $this->assertSame(3, (int) $res['groups'][0]['copies']);
    }

    // ---------- duplicateCountsForFiles ----------

    public function testDuplicateCountsForFilesMapsOnlyDuplicates(): void
    {
        $this->add(['name' => 'shared.css', 'size_bytes' => 20, 'source' => 'public', 'directory' => 'E:\\X\\a']);
        $this->add(['name' => 'shared.css', 'size_bytes' => 20, 'source' => 'public', 'directory' => 'E:\\X\\b']);
        $this->add(['name' => 'shared.css', 'size_bytes' => 20, 'source' => 'public', 'directory' => 'E:\\X\\c']);
        $this->add(['name' => 'lonely.txt', 'size_bytes' => 99, 'source' => 'public', 'directory' => 'E:\\X\\a']);

        $files = $this->db->query("SELECT name, size_bytes, source FROM files")->fetchAll();
        $map = duplicateCountsForFiles($this->db, $files);

        $sharedKey = duplicateGroupKey('shared.css', 20, 'public');
        $lonelyKey = duplicateGroupKey('lonely.txt', 99, 'public');

        $this->assertArrayHasKey($sharedKey, $map);
        $this->assertSame(3, $map[$sharedKey]);
        // unique files are absent (caller treats absent as 1 / no badge)
        $this->assertArrayNotHasKey($lonelyKey, $map);
    }

    public function testDuplicateCountsForFilesEmptyInput(): void
    {
        $this->assertSame([], duplicateCountsForFiles($this->db, []));
    }

    public function testDuplicateCountsDistinguishSizeAndSource(): void
    {
        $this->add(['name' => 'x.js', 'size_bytes' => 10, 'source' => 'public', 'directory' => 'E:\\X\\a']);
        $this->add(['name' => 'x.js', 'size_bytes' => 10, 'source' => 'public', 'directory' => 'E:\\X\\b']);
        $this->add(['name' => 'x.js', 'size_bytes' => 99, 'source' => 'public', 'directory' => 'E:\\X\\c']); // different size

        $files = $this->db->query("SELECT name, size_bytes, source FROM files")->fetchAll();
        $map = duplicateCountsForFiles($this->db, $files);

        $this->assertSame(2, $map[duplicateGroupKey('x.js', 10, 'public')]);
        $this->assertArrayNotHasKey(duplicateGroupKey('x.js', 99, 'public'), $map);
    }

    // ---------- duplicateLocations ----------

    public function testDuplicateLocationsReturnsAllCopies(): void
    {
        $this->add(['name' => 'boiler.css', 'size_bytes' => 30, 'source' => 'public', 'directory' => 'E:\\X\\a', 'full_path' => 'E:\\X\\a\\boiler.css']);
        $this->add(['name' => 'boiler.css', 'size_bytes' => 30, 'source' => 'public', 'directory' => 'E:\\X\\b', 'full_path' => 'E:\\X\\b\\boiler.css']);
        // decoys that must NOT match
        $this->add(['name' => 'boiler.css', 'size_bytes' => 99, 'source' => 'public', 'directory' => 'E:\\X\\c', 'full_path' => 'E:\\X\\c\\boiler.css']);
        $this->add(['name' => 'boiler.css', 'size_bytes' => 30, 'source' => 'learning', 'directory' => 'E:\\L\\a', 'full_path' => 'E:\\L\\a\\boiler.css']);

        $res = duplicateLocations($this->db, 'boiler.css', 30, 'public');
        $this->assertSame(2, (int) $res['total']);
        $this->assertCount(2, $res['files']);
        $paths = array_column($res['files'], 'full_path');
        $this->assertContains('E:\\X\\a\\boiler.css', $paths);
        $this->assertContains('E:\\X\\b\\boiler.css', $paths);
    }

    public function testDuplicateLocationsCanScopeToRootFolder(): void
    {
        $this->add(['name' => 'q.css', 'size_bytes' => 8, 'source' => 'public', 'root_folder' => 'fa', 'directory' => 'E:\\X\\fa\\a', 'full_path' => 'E:\\X\\fa\\a\\q.css']);
        $this->add(['name' => 'q.css', 'size_bytes' => 8, 'source' => 'public', 'root_folder' => 'fa', 'directory' => 'E:\\X\\fa\\b', 'full_path' => 'E:\\X\\fa\\b\\q.css']);
        $this->add(['name' => 'q.css', 'size_bytes' => 8, 'source' => 'public', 'root_folder' => 'fb', 'directory' => 'E:\\X\\fb\\a', 'full_path' => 'E:\\X\\fb\\a\\q.css']);

        $scoped = duplicateLocations($this->db, 'q.css', 8, 'public', ['root_folder' => 'fa']);
        $this->assertSame(2, (int) $scoped['total']);
        $this->assertCount(2, $scoped['files']);

        $unscoped = duplicateLocations($this->db, 'q.css', 8, 'public');
        $this->assertSame(3, (int) $unscoped['total']);
    }

    public function testDuplicateLocationsPaginates(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->add(['name' => 'p.gif', 'size_bytes' => 7, 'source' => 'public', 'directory' => "E:\\X\\d$i", 'full_path' => "E:\\X\\d$i\\p.gif"]);
        }
        $res = duplicateLocations($this->db, 'p.gif', 7, 'public', ['limit' => 2, 'offset' => 0]);
        $this->assertSame(5, (int) $res['total']);
        $this->assertCount(2, $res['files']);
    }
}
