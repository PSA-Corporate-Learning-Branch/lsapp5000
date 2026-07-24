<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use ZipArchive;
use DateTimeImmutable;

/**
 * Tests for the GitHub repo index worker (#307 Phase 3, assessment A1).
 *
 * No network: the org lister and zipball fetcher are injected. Fake zipballs
 * are built with ZipArchive using GitHub's real naming convention
 * ({owner}-{repo}-{shortsha}/ top-level prefix).
 */
class RepoIndexServiceTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/repo_index_service.php';
        $GLOBALS['db'] = $this->db;
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $f) {
            if (file_exists($f)) {
                @unlink($f);
            }
        }
        parent::tearDown();
    }

    // ----- Helpers -------------------------------------------------------

    /**
     * Build a zipball with GitHub's top-level prefix convention.
     *
     * @param array<string,string> $files path => content
     */
    private function makeZip(string $prefix, array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'repo-index-test-');
        $this->tempFiles[] = $path;
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($files as $file => $content) {
            $zip->addFromString($prefix . '/' . $file, $content);
        }
        $zip->close();
        return $path;
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function repoListing(array $overrides = []): array
    {
        return array_merge([
            'id' => 1, 'name' => 'course-a', 'full_name' => 'test/course-a',
            'default_branch' => 'main', 'visibility' => 'private', 'archived' => false,
            'size' => 42, 'pushed_at' => '2026-07-20T10:00:00Z',
        ], $overrides);
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function runConfig(string $zipPath, array $listing, array $overrides = []): array
    {
        return array_merge([
            'lister'  => static fn (): array => $listing,
            'fetcher' => function (string $owner, string $name, string $dest) use ($zipPath): bool {
                copy($zipPath, $dest);
                return true;
            },
            'now' => new DateTimeImmutable('2026-07-23 12:00:00'),
            'max_seconds' => 300,
            // Engine-mechanics tests run unscoped; scope behaviour has its
            // own dedicated test below.
            'scope' => 'all',
        ], $overrides);
    }

    // ----- Inventory -------------------------------------------------------

    public function testInventorySyncAddsUpdatesAndRemoves(): void
    {
        $config = repoIndexNormalizeConfig([
            'lister' => fn (): array => [
                $this->repoListing(),
                $this->repoListing(['id' => 2, 'name' => 'course-b', 'full_name' => 'test/course-b', 'archived' => true]),
            ],
        ]);
        $sync = repoIndexSyncInventory($this->db, $config);
        $this->assertTrue($sync['ok']);
        $this->assertSame(2, $sync['seen']);
        $this->assertSame(2, (int)$this->db->query('SELECT COUNT(*) FROM github_repos')->fetchColumn());
        $this->assertSame(1, (int)$this->db->query("SELECT archived FROM github_repos WHERE full_name = 'test/course-b'")->fetchColumn());

        // A repo vanishing from a FULL listing is removed; its index rows cascade.
        $repoId = (int)$this->db->query("SELECT id FROM github_repos WHERE full_name = 'test/course-b'")->fetchColumn();
        $this->db->prepare("INSERT INTO repo_files (repo_id, path, name, extension, content, content_hash, indexed_at) VALUES (?, 'x.html', 'x.html', '.html', 'doomed', 'h', '2026-07-23 11:00:00')")
            ->execute([$repoId]);

        $config = repoIndexNormalizeConfig(['lister' => fn (): array => [$this->repoListing()]]);
        $sync = repoIndexSyncInventory($this->db, $config);
        $this->assertSame(1, $sync['removed']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM repo_files')->fetchColumn(), 'index rows cascade with the repo');

        // A failed listing changes nothing.
        $config = repoIndexNormalizeConfig(['lister' => fn () => null]);
        $sync = repoIndexSyncInventory($this->db, $config);
        $this->assertFalse($sync['ok']);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM github_repos')->fetchColumn());
    }

    // ----- End-to-end indexing -----------------------------------------------

    public function testRunOnceIndexesContentAndLinksWithIisResolution(): void
    {
        $zip = $this->makeZip('test-course-a-abc1234', [
            'index.html' => '<html><body><a href="Docs/GUIDE.md">guide</a>'
                . '<link href="css/site.css" rel="stylesheet">'
                . '<img src="missing.png">'
                . '<a href="sub/">dir link</a>'
                . '<a href="https://elsewhere.test/x">ext</a>'
                . '<p>Searchable llama prose.</p></body></html>',
            'docs/guide.md' => "# Guide\n[back](../index.html)\n",
            'css/site.css' => "body { background: url('../img/bg.png'); }",
            'sub/index.html' => '<p>sub</p>',
            'assets/app.js' => "var secret = 'shibboleth'; var p = '../lib/util.js';",
            'lib/util.js' => 'var x = 1;',
            'img/bg.png' => "\x89PNG\r\n\x1a\nnotreally",
        ]);

        $result = repoIndexRunOnce($this->db, $this->runConfig($zip, [$this->repoListing()]));
        $this->assertSame('completed', $result['action']);
        $this->assertSame(1, $result['stats']['indexed']);
        $this->assertSame(0, $result['stats']['failed']);
        $this->assertSame(0, $result['remaining']);

        $repo = $this->db->query("SELECT * FROM github_repos WHERE full_name = 'test/course-a'")->fetch();
        $this->assertSame('abc1234', $repo['indexed_ref']);
        $this->assertSame('2026-07-20T10:00:00Z', $repo['indexed_pushed_at'], 'cursor is a COPY of pushed_at');
        $this->assertNull($repo['index_error']);

        // Content: html/md/css/js indexed; png not a candidate.
        $this->assertSame(6, (int)$this->db->query('SELECT COUNT(*) FROM repo_files')->fetchColumn());

        // FTS finds prose; JS is links-only so its source is not searchable.
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM repo_files_fts WHERE repo_files_fts MATCH 'llama'")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM repo_files_fts WHERE repo_files_fts MATCH 'shibboleth'")->fetchColumn());

        $links = $this->db->query('SELECT * FROM repo_links')->fetchAll();
        $byTarget = [];
        foreach ($links as $l) {
            $byTarget[$l['raw_target']] = $l;
        }

        // Case-insensitive resolution (IIS semantics): Docs/GUIDE.md resolves.
        $this->assertSame(0, (int)$byTarget['Docs/GUIDE.md']['is_broken']);
        // Directory link resolves via default documents.
        $this->assertSame(0, (int)$byTarget['sub/']['is_broken']);
        // Relative CSS url() resolves from the CSS file's directory.
        $this->assertSame(0, (int)$byTarget['../img/bg.png']['is_broken']);
        // Markdown relative link resolves.
        $this->assertSame(0, (int)$byTarget['../index.html']['is_broken']);
        // JS literal link extracted in links_only mode and resolves.
        $this->assertSame(0, (int)$byTarget['../lib/util.js']['is_broken']);
        // Missing target is broken; absolute URL is external on this plane.
        $this->assertSame(1, (int)$byTarget['missing.png']['is_broken']);
        $this->assertSame(1, (int)$byTarget['https://elsewhere.test/x']['is_external']);

        // Byte offsets are exact positions in the stored file bytes.
        $indexHtml = '<html><body><a href="Docs/GUIDE.md">guide</a>'
            . '<link href="css/site.css" rel="stylesheet">'
            . '<img src="missing.png">'
            . '<a href="sub/">dir link</a>'
            . '<a href="https://elsewhere.test/x">ext</a>'
            . '<p>Searchable llama prose.</p></body></html>';
        $offset = (int)$byTarget['Docs/GUIDE.md']['byte_offset'];
        $this->assertSame('Docs/GUIDE.md', substr($indexHtml, $offset, strlen('Docs/GUIDE.md')));

        // Run history recorded.
        $run = $this->db->query('SELECT * FROM repo_index_runs ORDER BY id DESC LIMIT 1')->fetch();
        $this->assertSame('completed', $run['status']);
        $this->assertSame(1, (int)$run['repos_indexed']);
        $this->assertSame(1, (int)$run['repos_enumerated']);
    }

    public function testReindexHappensOnlyWhenPushedAtChanges(): void
    {
        $zip = $this->makeZip('test-course-a-abc1234', ['index.html' => '<p>v1</p>']);
        repoIndexRunOnce($this->db, $this->runConfig($zip, [$this->repoListing()]));

        // Same pushed_at: nothing due (enumeration is also inside its 24h window).
        $again = repoIndexRunOnce($this->db, $this->runConfig($zip, [$this->repoListing()]));
        $this->assertSame(0, $again['stats']['indexed']);
        $this->assertSame(0, $again['remaining']);

        // A new push re-enters the worklist; changed bytes reindex.
        $zip2 = $this->makeZip('test-course-a-def5678', ['index.html' => '<p>v2 fresh words</p>']);
        $result = repoIndexRunOnce($this->db, $this->runConfig($zip2, [$this->repoListing(['pushed_at' => '2026-07-23T09:00:00Z'])], [
            'enumerate' => true,
        ]));
        $this->assertSame(1, $result['stats']['indexed']);
        $repo = $this->db->query('SELECT indexed_ref, indexed_pushed_at FROM github_repos')->fetch();
        $this->assertSame('def5678', $repo['indexed_ref']);
        $this->assertSame('2026-07-23T09:00:00Z', $repo['indexed_pushed_at']);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM repo_files_fts WHERE repo_files_fts MATCH 'fresh'")->fetchColumn());
    }

    public function testFilesRemovedFromTheRepoArePruned(): void
    {
        $zip = $this->makeZip('test-course-a-abc1234', [
            'index.html' => '<a href="old.html">x</a>',
            'old.html' => '<p>doomed xyzzy</p>',
        ]);
        repoIndexRunOnce($this->db, $this->runConfig($zip, [$this->repoListing()]));
        $this->assertSame(2, (int)$this->db->query('SELECT COUNT(*) FROM repo_files')->fetchColumn());

        $zip2 = $this->makeZip('test-course-a-def5678', [
            'index.html' => '<a href="old.html">x</a>',
        ]);
        repoIndexRunOnce($this->db, $this->runConfig($zip2, [$this->repoListing(['pushed_at' => '2026-07-23T09:00:00Z'])], ['enumerate' => true]));

        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM repo_files')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM repo_files_fts WHERE repo_files_fts MATCH 'xyzzy'")->fetchColumn(), 'pruned file leaves the FTS index');
        // The link to the now-missing file still exists (index.html was
        // re-extracted) and is flagged broken.
        $link = $this->db->query("SELECT is_broken FROM repo_links WHERE raw_target = 'old.html'")->fetch();
        $this->assertSame(1, (int)$link['is_broken']);
    }

    public function testZipballCapRecordsFailureAndDoesNotRetryUntilNextPush(): void
    {
        // Incompressible content, so the ZIP itself exceeds the cap.
        $zip = $this->makeZip('test-course-a-abc1234', ['big.html' => random_bytes(4096)]);
        $result = repoIndexRunOnce($this->db, $this->runConfig($zip, [$this->repoListing()], [
            'max_zip_bytes' => 1024,
        ]));
        $this->assertSame(1, $result['stats']['failed']);

        $repo = $this->db->query('SELECT index_error, indexed_pushed_at FROM github_repos')->fetch();
        $this->assertStringContainsString('too large', (string)$repo['index_error']);
        $this->assertSame('2026-07-20T10:00:00Z', $repo['indexed_pushed_at'], 'cursor advances so the failure does not retry every invocation');

        $this->assertSame(0, repoIndexWorklistCount($this->db, repoIndexNormalizeConfig([])), 'not retried until the next push');
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM repo_files')->fetchColumn());
    }

    public function testJsHintLiteralsAreUnverifiableNotBrokenAndSurviveReverify(): void
    {
        // AMD module IDs / token names in vendored player JS: syntactically
        // path-like, resolve nowhere, must never count as broken.
        $files = [
            'index.html' => '<p>page</p>',
            'assets/player.js' => "define('m', ['../lib/oop']); var t = 'rparen.doc';",
        ];
        $zip = $this->makeZip('test-course-a-abc1234', $files);
        repoIndexRunOnce($this->db, $this->runConfig($zip, [$this->repoListing()]));

        $rows = $this->db->query("SELECT raw_target, is_broken, is_external FROM repo_links WHERE context = 'js.string' AND is_external = 0")->fetchAll();
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertNull($row['is_broken'], "js literal '{$row['raw_target']}' must be unverifiable, not broken");
        }

        // A later push changes the path set; the byte-identical JS file is
        // hash-skipped and its retained links pass through the re-verify —
        // which must not resurrect broken=1 for hints.
        $files['new.html'] = '<p>new</p>';
        $zip2 = $this->makeZip('test-course-a-def5678', $files);
        repoIndexRunOnce($this->db, $this->runConfig($zip2, [$this->repoListing(['pushed_at' => '2026-07-23T09:00:00Z'])], ['enumerate' => true]));

        $rows = $this->db->query("SELECT raw_target, is_broken FROM repo_links WHERE context = 'js.string' AND is_external = 0")->fetchAll();
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertNull($row['is_broken'], "re-verify must keep '{$row['raw_target']}' unverifiable");
        }
    }

    public function testWorklistSkipsArchivedAndExcludedRepos(): void
    {
        $config = repoIndexNormalizeConfig([
            'scope' => 'all',
            'lister' => fn (): array => [
                $this->repoListing(),
                $this->repoListing(['id' => 2, 'name' => 'b', 'full_name' => 'test/b', 'archived' => true]),
                $this->repoListing(['id' => 3, 'name' => 'c', 'full_name' => 'test/c']),
            ],
        ]);
        repoIndexSyncInventory($this->db, $config);
        $this->db->exec("UPDATE github_repos SET exclude_from_index = 1 WHERE full_name = 'test/c'");

        $worklist = repoIndexWorklist($this->db, $config, 10);
        $this->assertCount(1, $worklist);
        $this->assertSame('test/course-a', $worklist[0]['full_name']);
    }

    public function testScopeRestrictsIndexingToCourseAttachedAndTaggedRepos(): void
    {
        // Inventory: one repo a course references, one opted in via the
        // GitHub topic, one unrelated org repo (tooling, sandboxes, …).
        $config = repoIndexNormalizeConfig([
            'lister' => fn (): array => [
                $this->repoListing(),
                $this->repoListing(['id' => 2, 'name' => 'tagged', 'full_name' => 'test/tagged', 'topics' => ['LSApp-Index', 'docs']]),
                $this->repoListing(['id' => 3, 'name' => 'infra', 'full_name' => 'test/infra-tooling']),
            ],
        ]);
        $this->assertSame('course+topic', $config['scope'], 'scoped indexing is the default');
        repoIndexSyncInventory($this->db, $config);

        // Course attachment via repository_url — casing and .git tolerated.
        $this->db->exec("INSERT INTO courses (course_id, course_name, repository_url) VALUES ('C-SCOPE', 'Scope Course', 'https://github.com/TEST/Course-A.git')");

        $worklist = repoIndexWorklist($this->db, $config, 10);
        $names = array_column($worklist, 'full_name');
        sort($names);
        $this->assertSame(['test/course-a', 'test/tagged'], $names, 'unrelated org repos are never downloaded');
        $this->assertSame(2, repoIndexWorklistCount($this->db, $config));

        // An explicit --repo bypasses the scope (deliberate operator intent).
        $only = repoIndexNormalizeConfig(['only_repo' => 'test/infra-tooling']);
        $this->assertSame(1, repoIndexWorklistCount($this->db, $only));

        // scope=all remains available.
        $all = repoIndexNormalizeConfig(['scope' => 'all']);
        $this->assertSame(3, repoIndexWorklistCount($this->db, $all));
    }
}
