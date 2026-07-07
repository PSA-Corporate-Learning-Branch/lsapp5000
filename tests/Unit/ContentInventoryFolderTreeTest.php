<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * Tests for recursive folder navigation in the content inventory: at any depth, a folder
 * shows its immediate subfolders (sized over their whole subtree) plus only the files that
 * live directly in it — never the descendant files merged into one flat list.
 */
class ContentInventoryFolderTreeTest extends TestCase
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
            depth INTEGER NOT NULL DEFAULT 0,
            is_junk INTEGER NOT NULL DEFAULT 0,
            is_dead_tech INTEGER NOT NULL DEFAULT 0,
            queue_status TEXT,
            source TEXT NOT NULL DEFAULT 'learning'
        )");

        // Tree (BASE = E:\X, root_folder = fin):
        //   fin\a.txt                 (10)   direct file of fin
        //   fin\courses\b.txt         (20)   direct file of fin\courses
        //   fin\courses\excel\c.txt   (5)    under fin\courses\excel
        //   fin\courses\excel\d.txt   (7)    under fin\courses\excel
        //   fin\courses\word\e.txt    (100)  under fin\courses\word
        //   fin\resources\f.txt       (3)    under fin\resources
        $this->add('fin', 'E:\\X\\fin', 'a.txt', 10);
        $this->add('fin', 'E:\\X\\fin\\courses', 'b.txt', 20);
        $this->add('fin', 'E:\\X\\fin\\courses\\excel', 'c.txt', 5);
        $this->add('fin', 'E:\\X\\fin\\courses\\excel', 'd.txt', 7);
        $this->add('fin', 'E:\\X\\fin\\courses\\word', 'e.txt', 100);
        $this->add('fin', 'E:\\X\\fin\\resources', 'f.txt', 3);
    }

    private function add(string $root, string $dir, string $name, int $size, string $source = 'learning'): void
    {
        $this->db->prepare("INSERT INTO files (full_path, directory, name, size_bytes, root_folder, source) VALUES (?,?,?,?,?,?)")
            ->execute([$dir . '\\' . $name, $dir, $name, $size, $root, $source]);
    }

    // ---------- directoryToRelPath ----------

    public function testDirectoryToRelPath(): void
    {
        $this->assertSame('fin', directoryToRelPath('E:\\X\\fin', 'fin'));
        $this->assertSame('fin/courses', directoryToRelPath('E:\\X\\fin\\courses', 'fin'));
        $this->assertSame('fin/courses/excel', directoryToRelPath('E:\\X\\fin\\courses\\excel', 'fin'));
    }

    // ---------- folderListing: root level ----------

    public function testRootLevelShowsImmediateSubfoldersAndDirectFiles(): void
    {
        $r = folderListing($this->db, 'fin', 'learning');
        $this->assertNotNull($r);
        $this->assertSame('fin', $r['root_folder']);
        $this->assertSame('E:\\X\\fin', $r['current_dir']);

        // immediate subfolders only: courses, resources (NOT excel/word — those are deeper)
        $subNames = array_column($r['subdirs'], 'name');
        sort($subNames);
        $this->assertSame(['courses', 'resources'], $subNames);

        // subtree sizes: courses = b(20)+c(5)+d(7)+e(100) = 132 over 4 files; resources = 3 over 1
        $byName = [];
        foreach ($r['subdirs'] as $s) {
            $byName[$s['name']] = $s;
        }
        $this->assertSame(4, (int) $byName['courses']['file_count']);
        $this->assertSame(132, (int) $byName['courses']['total_size_bytes']);
        $this->assertSame(1, (int) $byName['resources']['file_count']);

        // direct files of fin: only a.txt
        $this->assertSame(['a.txt'], array_column($r['direct_files'], 'name'));

        // totals = whole subtree (6 files, 145 bytes)
        $this->assertSame(6, (int) $r['total_files']);
        $this->assertSame(145, (int) $r['total_bytes']);
    }

    // ---------- folderListing: mid level (the bug scenario) ----------

    public function testMidLevelDoesNotMergeDescendantFiles(): void
    {
        $r = folderListing($this->db, 'fin/courses', 'learning');
        $this->assertNotNull($r);
        $this->assertSame('E:\\X\\fin\\courses', $r['current_dir']);

        // immediate subfolders: excel, word
        $subNames = array_column($r['subdirs'], 'name');
        sort($subNames);
        $this->assertSame(['excel', 'word'], $subNames);

        // CRITICAL: direct files of fin\courses is ONLY b.txt — c/d/e (in excel/word) must NOT appear
        $this->assertSame(['b.txt'], array_column($r['direct_files'], 'name'));

        // subtree totals for courses: 4 files, 132 bytes
        $this->assertSame(4, (int) $r['total_files']);
        $this->assertSame(132, (int) $r['total_bytes']);
    }

    public function testLeafLevelHasNoSubfolders(): void
    {
        $r = folderListing($this->db, 'fin/courses/excel', 'learning');
        $this->assertNotNull($r);
        $this->assertSame([], $r['subdirs']);
        // biggest first within the folder: d.txt(7) before c.txt(5)
        $this->assertSame(['d.txt', 'c.txt'], array_column($r['direct_files'], 'name'));
        $this->assertSame(2, (int) $r['total_files']);
        $this->assertSame(12, (int) $r['total_bytes']);
    }

    public function testSubdirsOrderedBySizeDescending(): void
    {
        // courses: word(100) should rank above excel(12)
        $r = folderListing($this->db, 'fin/courses', 'learning');
        $this->assertSame(['word', 'excel'], array_column($r['subdirs'], 'name'));
    }

    public function testSegmentsAndRelPathRoundTrip(): void
    {
        $r = folderListing($this->db, 'fin/courses/excel', 'learning');
        $this->assertSame(['fin', 'courses', 'excel'], $r['segments']);
        $this->assertSame('fin/courses/excel', $r['rel_path']);
    }

    public function testReportsTrueDirectFileCount(): void
    {
        // fin\courses\excel has c.txt + d.txt directly in it
        $r = folderListing($this->db, 'fin/courses/excel', 'learning');
        $this->assertSame(2, (int) $r['direct_total']);
        $this->assertCount(2, $r['direct_files']);
    }

    public function testCaseInsensitivePathResolutionKeepsDbCasing(): void
    {
        // Query with different casing than stored; should still resolve and report DB casing.
        $r = folderListing($this->db, 'FIN/Courses/EXCEL', 'learning');
        $this->assertNotNull($r);
        $this->assertSame('E:\\X\\fin\\courses\\excel', $r['current_dir']);
        $this->assertSame(2, (int) $r['total_files']);
        $this->assertSame(['d.txt', 'c.txt'], array_column($r['direct_files'], 'name'));
    }

    public function testNonexistentFolderReturnsNull(): void
    {
        $this->assertNull(folderListing($this->db, 'fin/courses/nope', 'learning'));
        $this->assertNull(folderListing($this->db, 'doesnotexist', 'learning'));
    }

    public function testSourceScoping(): void
    {
        // same-named folder in a different source must not leak in
        $this->add('fin', 'E:\\P\\fin\\courses', 'pub.txt', 999, 'public');
        $r = folderListing($this->db, 'fin/courses', 'learning');
        $this->assertNotContains('pub.txt', array_column($r['direct_files'], 'name'));
        $this->assertSame(4, (int) $r['total_files']); // unchanged by the public row
    }

    public function testUnderscoreInFolderNameIsNotALikeWildcard(): void
    {
        // a sibling whose name shares a prefix must not be swept in by naive prefix matching
        $this->add('fin', 'E:\\X\\fin\\coursesX', 'g.txt', 50);
        $r = folderListing($this->db, 'fin/courses', 'learning');
        // coursesX is a different sibling folder; its file must not count toward courses
        $this->assertSame(4, (int) $r['total_files']);
        $this->assertNotContains('g.txt', array_column($r['direct_files'], 'name'));
    }

    // ---------- case-colliding scan root (…\Learning holding a "learning" bucket) ----------

    /**
     * Mirrors production: the scan root's own last segment ("Learning") differs only by
     * casing from a root folder directly inside it ("learning").
     */
    private function addCollisionTree(): void
    {
        $this->add('learning', 'E:\\W\\Learning\\learning', 'l1.txt', 10);
        $this->add('learning', 'E:\\W\\Learning\\learning\\backup', 'l2.txt', 20);
        $this->add('other', 'E:\\W\\Learning\\other', 'o1.txt', 5);
    }

    public function testDirectoryToRelPathPrefersExactCaseSegment(): void
    {
        // Must cut at the lowercase "learning" bucket, not the scan root's "Learning".
        $this->assertSame('learning/backup', directoryToRelPath('E:\\W\\Learning\\learning\\backup', 'learning'));
        $this->assertSame('learning', directoryToRelPath('E:\\W\\Learning\\learning', 'learning'));
    }

    public function testDirectoryToRelPathFallsBackToCaseInsensitiveMatch(): void
    {
        // No exact-cased segment present: keep the old case-insensitive behavior,
        // preserving the directory's own casing in the result.
        $this->assertSame('FIN/courses', directoryToRelPath('E:\\X\\FIN\\courses', 'fin'));
    }

    public function testFolderListingResolvesBucketShadowedByScanRootCasing(): void
    {
        $this->addCollisionTree();
        $r = folderListing($this->db, 'learning/backup', 'learning');
        $this->assertNotNull($r);
        $this->assertSame('E:\\W\\Learning\\learning\\backup', $r['current_dir']);
        $this->assertSame('learning/backup', $r['rel_path']);
    }

    public function testFolderListingHealsStaleScanRootPrefix(): void
    {
        $this->addCollisionTree();
        // A stored link written under an older scan layout carries one extra
        // leading segment; it must still resolve, and the canonical rel_path must
        // drop the stale prefix so the page regenerates correct links.
        $r = folderListing($this->db, 'Learning/learning/backup', 'learning');
        $this->assertNotNull($r);
        $this->assertSame('E:\\W\\Learning\\learning\\backup', $r['current_dir']);
        $this->assertSame('learning/backup', $r['rel_path']);
    }

    // ---------- sort options ----------

    public function testSubfolderSortByName(): void
    {
        // size order is word(100), excel(12) — name order flips them
        $r = folderListing($this->db, 'fin/courses', 'learning', ['subdir_sort' => 'name']);
        $this->assertSame(['excel', 'word'], array_column($r['subdirs'], 'name'));

        $r = folderListing($this->db, 'fin/courses', 'learning', ['subdir_sort' => 'name', 'subdir_dir' => 'desc']);
        $this->assertSame(['word', 'excel'], array_column($r['subdirs'], 'name'));
    }

    public function testDirectFileSortByNameIsCaseInsensitive(): void
    {
        // binary sort would put CAPS.txt first; NOCASE slots it between c and d
        $this->add('fin', 'E:\\X\\fin\\courses\\excel', 'CAPS.txt', 1);
        $r = folderListing($this->db, 'fin/courses/excel', 'learning', ['file_sort' => 'name']);
        $this->assertSame(['c.txt', 'CAPS.txt', 'd.txt'], array_column($r['direct_files'], 'name'));

        $r = folderListing($this->db, 'fin/courses/excel', 'learning', ['file_sort' => 'name', 'file_dir' => 'desc']);
        $this->assertSame(['d.txt', 'CAPS.txt', 'c.txt'], array_column($r['direct_files'], 'name'));
    }

    public function testInvalidSortOptionsFallBackToSizeDescending(): void
    {
        $r = folderListing($this->db, 'fin/courses', 'learning', [
            'subdir_sort' => 'bogus', 'subdir_dir' => 'sideways',
            'file_sort' => "name; DROP TABLE files", 'file_dir' => '',
        ]);
        $this->assertSame(['word', 'excel'], array_column($r['subdirs'], 'name'));
        $r2 = folderListing($this->db, 'fin/courses/excel', 'learning', ['file_sort' => 'nope']);
        $this->assertSame(['d.txt', 'c.txt'], array_column($r2['direct_files'], 'name'));
    }

    public function testGenuinelyNestedSameNameFolderStillResolves(): void
    {
        // A real subfolder named like its own root folder must not confuse either helper.
        $this->add('fin', 'E:\\X\\fin\\fin', 'n.txt', 1);
        $this->assertSame('fin/fin', directoryToRelPath('E:\\X\\fin\\fin', 'fin'));
        $r = folderListing($this->db, 'fin/fin', 'learning');
        $this->assertNotNull($r);
        $this->assertSame('E:\\X\\fin\\fin', $r['current_dir']);
        $this->assertSame('fin/fin', $r['rel_path']);
    }
}
