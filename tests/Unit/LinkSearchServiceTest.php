<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * Tests for the unified link search (#307 Phase 4) — the service-layer merge
 * of file_links (content DB) and repo_links (main DB) over two PDO handles.
 */
class LinkSearchServiceTest extends TestCase
{
    /** Opens the database by path (CLI tool or second connection), so needs a file (#387). */
    protected bool $usesFileDatabase = true;

    private PDO $contentDb;
    private string $contentDbPath;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/link_search_service.php';
        $GLOBALS['db'] = $this->db;

        // Minimal content DB with just the pieces the FS lookup touches.
        $this->contentDbPath = sys_get_temp_dir() . '/link_search_test_' . uniqid() . '.db';
        $this->contentDb = new PDO('sqlite:' . $this->contentDbPath);
        $this->contentDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->contentDb->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->contentDb->exec("CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            full_path TEXT NOT NULL UNIQUE,
            directory TEXT NOT NULL DEFAULT '',
            name TEXT NOT NULL DEFAULT '',
            extension TEXT,
            size_bytes INTEGER NOT NULL DEFAULT 0,
            modified_at TEXT,
            source TEXT NOT NULL DEFAULT 'learning',
            queue_status TEXT,
            root_folder TEXT
        )");
        contentIndexEnsureSchema($this->contentDb);
    }

    protected function tearDown(): void
    {
        unset($this->contentDb);
        foreach ([$this->contentDbPath, $this->contentDbPath . '-wal', $this->contentDbPath . '-shm'] as $f) {
            if (file_exists($f)) {
                @unlink($f);
            }
        }
        parent::tearDown();
    }

    /**
     * @return array<string,array{scan_root:string, base_url:string}>
     */
    private function sources(): array
    {
        return [
            'learning' => ['scan_root' => 'E:/Sites/Learning', 'base_url' => 'https://gww.example.ca/learning/'],
            'public'   => ['scan_root' => 'E:/Sites/Public', 'base_url' => 'https://learn.example.ca/'],
        ];
    }

    private function seedRepoLink(string $normalizedTarget, string $repo = 'test/course-a', string $path = 'index.html'): void
    {
        $repoId = $this->db->query("SELECT id FROM github_repos WHERE full_name = " . $this->db->quote($repo))->fetchColumn();
        if ($repoId === false) {
            $this->db->prepare("INSERT INTO github_repos (full_name, name, default_branch, enumerated_at) VALUES (?, ?, 'main', '2026-07-23 12:00:00')")
                ->execute([$repo, substr($repo, (int)strpos($repo, '/') + 1)]);
            $repoId = $this->db->lastInsertId();
        }
        $fileId = $this->db->query("SELECT id FROM repo_files WHERE repo_id = " . (int)$repoId . " AND path = " . $this->db->quote($path))->fetchColumn();
        if ($fileId === false) {
            $this->db->prepare("INSERT INTO repo_files (repo_id, path, name, extension, indexed_at) VALUES (?, ?, ?, '.html', '2026-07-23 12:00:00')")
                ->execute([(int)$repoId, $path, basename($path)]);
            $fileId = $this->db->lastInsertId();
        }
        $this->db->prepare(
            "INSERT INTO repo_links (repo_id, repo_file_id, path, raw_target, normalized_target, link_type, context, is_external, byte_offset, line_number, extracted_at)
             VALUES (?, ?, ?, ?, ?, 'href', 'a.href', 1, 100, 7, '2026-07-23 12:00:00')"
        )->execute([(int)$repoId, (int)$fileId, $path, $normalizedTarget, $normalizedTarget]);
    }

    // ----- Spelling forms ---------------------------------------------------

    public function testNormalizedFormsCoverTheSpellingsContentActuallyUses(): void
    {
        $forms = linkSearchNormalizedForms('HTTPS://GWW.Example.CA/learning/old/course.html#top', $this->sources());
        $this->assertContains('https://gww.example.ca/learning/old/course.html', $forms);
        $this->assertContains('http://gww.example.ca/learning/old/course.html', $forms, 'scheme variant');
        $this->assertContains('/learning/old/course.html', $forms, 'root-relative path form');
        $this->assertContains('//gww.example.ca/learning/old/course.html', $forms, 'protocol-relative form');

        // Root-relative input under a source's base path gains absolute forms.
        $forms = linkSearchNormalizedForms('/learning/old/course.html', $this->sources());
        $this->assertContains('https://gww.example.ca/learning/old/course.html', $forms);
        $this->assertContains('/learning/old/course.html', $forms);

        // A foreign host stays a single spelling (+scheme variant only).
        $forms = linkSearchNormalizedForms('https://elsewhere.test/x', $this->sources());
        $this->assertNotContains('/x', $forms);

        $this->assertSame([], linkSearchNormalizedForms('   ', $this->sources()));
    }

    // ----- Repo plane ---------------------------------------------------------

    public function testRepoOccurrencesMatchEverySpelling(): void
    {
        $this->seedRepoLink('https://gww.example.ca/learning/old/course.html', 'test/course-a', 'index.html');
        $this->seedRepoLink('/learning/old/course.html', 'test/course-b', 'pages/deep.html');
        $this->seedRepoLink('http://gww.example.ca/learning/old/course.html', 'test/course-c', 'notes.md');
        $this->seedRepoLink('https://gww.example.ca/learning/other.html', 'test/course-a', 'other.html');

        $forms = linkSearchNormalizedForms('https://gww.example.ca/learning/old/course.html', $this->sources());
        $result = linkSearchRepoOccurrences($this->db, $forms);

        $this->assertSame(3, $result['total'], 'absolute, scheme-variant, and root-relative spellings all match');
        $repos = array_column($result['rows'], 'full_name');
        $this->assertSame(['test/course-a', 'test/course-b', 'test/course-c'], $repos);

        $blob = linkSearchRepoBlobUrl($result['rows'][1]);
        $this->assertSame('https://github.com/test/course-b/blob/main/pages/deep.html#L7', $blob);
    }

    // ----- Unified merge -------------------------------------------------------

    public function testLookupMergesBothPlanes(): void
    {
        // FS side: a real file row + an inbound link found via resolution.
        $this->contentDb->prepare("INSERT INTO files (full_path, directory, name, extension, source) VALUES ('E:/Sites/Learning/old/course.html', 'E:/Sites/Learning/old', 'course.html', '.html', 'learning')")->execute();
        $targetId = (int)$this->contentDb->lastInsertId();
        $this->contentDb->prepare("INSERT INTO files (full_path, directory, name, extension, source) VALUES ('E:/Sites/Learning/linker.html', 'E:/Sites/Learning', 'linker.html', '.html', 'learning')")->execute();
        $linkerId = (int)$this->contentDb->lastInsertId();
        $this->contentDb->prepare(
            "INSERT INTO file_links (source_file_id, raw_target, normalized_target, target_file_id, link_type, context, is_external, is_broken, byte_offset, line_number, extracted_at)
             VALUES (?, 'old/course.html', 'old/course.html', ?, 'href', 'a.href', 0, 0, 42, 3, '2026-07-23 12:00:00')"
        )->execute([$linkerId, $targetId]);

        // Repo side: a course repo links the same page by absolute URL.
        $this->seedRepoLink('https://gww.example.ca/learning/old/course.html');

        $result = linkSearchLookup($this->db, $this->contentDb, 'https://gww.example.ca/learning/old/course.html', $this->sources());

        $this->assertSame('internal', $result['fs']['kind'], 'FS side resolves the URL to the inventory file');
        $this->assertSame(1, $result['fs']['total']);
        $this->assertSame('linker.html', $result['fs']['rows'][0]['name']);

        $this->assertSame(1, $result['repos']['total']);
        $this->assertSame('test/course-a', $result['repos']['rows'][0]['full_name']);
    }

    public function testLookupSurvivesMissingPlanes(): void
    {
        // A content DB with no index tables at all.
        $bare = new PDO('sqlite::memory:');
        $bare->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $result = linkSearchLookup($this->db, $bare, 'https://gww.example.ca/learning/x.html', $this->sources());
        $this->assertSame(0, $result['fs']['total']);
        $this->assertSame(0, $result['repos']['total']);
    }
}
