<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PDO;
use DateTimeImmutable;

require_once __DIR__ . '/../../includes/content_scan_service.php';
require_once __DIR__ . '/../../includes/content_index_service.php';

/**
 * Tests for the content index engine (includes/content_index_service.php).
 *
 * Each test builds a throwaway SQLite database mirroring the content inventory
 * schema (the same bootstrap ContentScanServiceTest uses) plus the index
 * engine's own tables, and — for the end-to-end tests — a temporary directory
 * tree that is first populated into `files` by the real scanner engine, the
 * way production does it.
 *
 * The FTS trigger form, the denormalized `name` column, and the
 * cascade-delete→FTS pin test all guard the empirically-verified findings in
 * the 2026-07-16 implementation plan: external-content FTS5 must use the
 * 'delete'-command trigger form (courses_fts pattern), every FTS column must
 * exist on the content table, and ON DELETE CASCADE must fire the content
 * table's delete trigger on the deployed PHP build's SQLite.
 */
class ContentIndexServiceTest extends TestCase
{
    private PDO $db;
    private string $dbPath;
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dbPath = sys_get_temp_dir() . '/content_index_test_' . uniqid() . '.db';
        $this->db = new PDO('sqlite:' . $this->dbPath);
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec('PRAGMA journal_mode = WAL');
        // Mirror getSecondaryDb(): production content-DB connections run with
        // foreign keys ON, which the file_contents CASCADE design relies on.
        $this->db->exec('PRAGMA foreign_keys = ON');

        $this->createBaseSchema();
        contentScanEnsureSchema($this->db);
        contentIndexEnsureSchema($this->db);

        $this->root = sys_get_temp_dir() . '/content_index_root_' . uniqid();
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        unset($this->db);
        foreach ([$this->dbPath, $this->dbPath . '-wal', $this->dbPath . '-shm'] as $f) {
            if (file_exists($f)) {
                @unlink($f);
            }
        }
        $this->rmrf($this->root);
        parent::tearDown();
    }

    // ----- Helpers -------------------------------------------------------

    private function createBaseSchema(): void
    {
        // Mirrors the existing content inventory schema (same bootstrap as
        // ContentScanServiceTest); the ensure functions layer the rest on top.
        $this->db->exec("CREATE TABLE files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            full_path TEXT NOT NULL UNIQUE,
            directory TEXT NOT NULL,
            name TEXT NOT NULL,
            extension TEXT,
            size_bytes INTEGER NOT NULL DEFAULT 0,
            created_at TEXT,
            modified_at TEXT,
            accessed_at TEXT,
            root_folder TEXT,
            depth INTEGER NOT NULL DEFAULT 0,
            is_junk INTEGER NOT NULL DEFAULT 0,
            is_dead_tech INTEGER NOT NULL DEFAULT 0,
            first_seen_at TEXT NOT NULL DEFAULT (datetime('now')),
            last_scanned_at TEXT NOT NULL DEFAULT (datetime('now')),
            source TEXT NOT NULL DEFAULT 'learning',
            queue_status TEXT
        )");
        $this->db->exec("CREATE INDEX idx_files_directory ON files(directory)");

        $this->db->exec("CREATE TABLE scan_runs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            started_at TEXT NOT NULL,
            completed_at TEXT,
            scan_type TEXT NOT NULL DEFAULT 'incremental',
            files_scanned INTEGER DEFAULT 0,
            files_added INTEGER DEFAULT 0,
            files_updated INTEGER DEFAULT 0,
            files_removed INTEGER DEFAULT 0,
            total_files INTEGER DEFAULT 0,
            total_size_bytes INTEGER DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'running',
            error_message TEXT,
            scan_root TEXT,
            source TEXT
        )");

        foreach (['summary_by_extension' => 'extension', 'summary_by_folder' => 'root_folder',
                  'summary_by_modified_year' => 'modified_year', 'summary_by_accessed_year' => 'accessed_year'] as $table => $col) {
            $this->db->exec("CREATE TABLE {$table} (
                source TEXT NOT NULL,
                {$col} TEXT NOT NULL,
                file_count INTEGER NOT NULL,
                total_size_bytes INTEGER NOT NULL,
                PRIMARY KEY (source, {$col})
            )");
        }
    }

    /**
     * @param array<string,mixed> $overrides
     */
    private function seedFileRow(array $overrides = []): int
    {
        $defaults = [
            'full_path'   => $this->root . '/page.html',
            'directory'   => $this->root,
            'name'        => 'page.html',
            'extension'   => '.html',
            'size_bytes'  => 100,
            'modified_at' => '2026-07-01 10:00:00',
            'source'      => 'learning',
            'queue_status' => null,
        ];
        $row = array_merge($defaults, $overrides);
        $stmt = $this->db->prepare(
            "INSERT INTO files (full_path, directory, name, extension, size_bytes, modified_at, source, queue_status)
             VALUES (:full_path, :directory, :name, :extension, :size_bytes, :modified_at, :source, :queue_status)"
        );
        $stmt->execute($row);
        return (int)$this->db->lastInsertId();
    }

    private function seedCompletedScanRun(string $source = 'learning'): void
    {
        $this->db->prepare(
            "INSERT INTO scan_runs (started_at, completed_at, status, source, scan_root)
             VALUES ('2026-07-01 02:00:00', '2026-07-01 02:30:00', 'completed', ?, ?)"
        )->execute([$source, $this->root]);
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function indexConfig(array $overrides = []): array
    {
        return array_merge([
            'source'    => 'learning',
            'scan_root' => $this->root,
            'base_url'  => 'https://example.test/learning/',
            'sources'   => [
                'learning' => ['scan_root' => $this->root, 'base_url' => 'https://example.test/learning/'],
                'public'   => ['scan_root' => $this->root . '-public', 'base_url' => 'https://public.example.test/'],
            ],
            'now'         => new DateTimeImmutable('2026-07-02 03:00:00'),
            'max_seconds' => 300,
        ], $overrides);
    }

    /**
     * Run the real scanner over $this->root so `files` is populated exactly the
     * way production populates it.
     */
    private function runScanner(string $source = 'learning'): void
    {
        $config = [
            'source'    => $source,
            'scan_root' => $this->root,
            'scan_type' => 'full',
            'force'     => true,
            'now'       => new DateTimeImmutable('2026-07-01 02:00:00'),
        ];
        $guard = 0;
        do {
            $result = contentScanRunOnce($this->db, $config);
            $config['force'] = false;
            $config['scan_type'] = 'incremental';
        } while (($result['status'] ?? '') !== 'completed' && ++$guard < 50);
        $this->assertSame('completed', $result['status'] ?? '', 'scanner must complete');
    }

    private function writeFile(string $relPath, string $content): string
    {
        $path = $this->root . '/' . ltrim($relPath, '/');
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($path, $content);
        return $path;
    }

    private function rmrf(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->rmrf($path . '/' . $entry);
                }
            }
            rmdir($path);
        } else {
            unlink($path);
        }
    }

    /**
     * @param list<array{raw_target:string,link_type:string,context:string,byte_offset:int,line_number:int}> $links
     * @return array<string,array{raw_target:string,link_type:string,context:string,byte_offset:int,line_number:int}>
     */
    private function linksByTarget(array $links): array
    {
        $byTarget = [];
        foreach ($links as $link) {
            $byTarget[$link['raw_target']] = $link;
        }
        return $byTarget;
    }

    // ----- Schema --------------------------------------------------------

    public function testEnsureSchemaCreatesObjectsAndIsIdempotent(): void
    {
        contentIndexEnsureSchema($this->db); // second call must not throw

        foreach (['file_contents', 'file_links', 'content_change_log', 'content_index_runs'] as $table) {
            $found = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='$table'")->fetchColumn();
            $this->assertSame($table, $found, "$table must exist");
        }
        $fts = $this->db->query("SELECT name FROM sqlite_master WHERE name='file_contents_fts'")->fetchColumn();
        $this->assertSame('file_contents_fts', $fts);

        foreach (['file_contents_fts_insert', 'file_contents_fts_update', 'file_contents_fts_delete'] as $trigger) {
            $found = $this->db->query("SELECT name FROM sqlite_master WHERE type='trigger' AND name='$trigger'")->fetchColumn();
            $this->assertSame($trigger, $found, "$trigger must exist");
        }
    }

    // ----- Worklist ------------------------------------------------------

    public function testWorklistSelectsOnlyIndexableCandidates(): void
    {
        $htmlId = $this->seedFileRow(['full_path' => $this->root . '/a.html', 'name' => 'a.html']);
        $this->seedFileRow(['full_path' => $this->root . '/b.exe', 'name' => 'b.exe', 'extension' => '.exe']);
        $this->seedFileRow(['full_path' => $this->root . '/big.html', 'name' => 'big.html', 'size_bytes' => 99999999]);
        $this->seedFileRow(['full_path' => $this->root . '/trashed.html', 'name' => 'trashed.html', 'queue_status' => 'flagged']);
        $jsId = $this->seedFileRow(['full_path' => $this->root . '/app.js', 'name' => 'app.js', 'extension' => '.js']);
        $this->seedFileRow(['full_path' => $this->root . '/other.html', 'name' => 'other.html', 'source' => 'public']);

        $config = contentIndexNormalizeConfig($this->indexConfig());
        $rows = contentIndexWorklist($this->db, $config, 100);
        $ids = array_column($rows, 'id');
        sort($ids);
        $this->assertSame([$htmlId, $jsId], $ids);
        $this->assertSame(2, contentIndexWorklistCount($this->db, $config));
    }

    public function testWorklistSkipsFilesWhoseMtimeMatchesTheIndexedCopy(): void
    {
        $path = $this->writeFile('a.html', '<p>hello</p>');
        $this->seedFileRow(['full_path' => $path, 'directory' => dirname($path), 'name' => 'a.html', 'size_bytes' => filesize($path)]);
        $this->seedCompletedScanRun();

        $result = contentIndexRunOnce($this->db, $this->indexConfig());
        $this->assertSame(1, $result['stats']['indexed']);

        $config = contentIndexNormalizeConfig($this->indexConfig());
        $this->assertSame(0, contentIndexWorklistCount($this->db, $config), 'indexed file must leave the worklist');

        // A changed mtime re-enters the worklist (string equality, not >).
        $this->db->exec("UPDATE files SET modified_at = '2026-06-01 09:00:00'");
        $this->assertSame(1, contentIndexWorklistCount($this->db, $config), 'any mtime change re-enters the worklist');
    }

    // ----- Extraction: HTML ---------------------------------------------

    public function testHtmlExtractionFindsAttributesWithExactByteOffsets(): void
    {
        $html = "<html>\n<head><link rel=\"stylesheet\" href=\"css/site.css\"></head>\n"
            . "<body>\n"
            . "<a href='../up/page.html'>up</a>\n"
            . "<img src=logo.png alt=\"x\">\n"
            . "<img srcset=\"small.png 480w, large.png 1080w\">\n"
            . "<form action=\"/learning/submit.php\"><input formaction=\"alt.php\"></form>\n"
            . "<object data=\"movie.mp4\"></object>\n"
            . "<img data-src=\"lazy.png\">\n"
            . "</body></html>\n";

        $links = contentIndexExtractLinks($html, '.html');
        $byTarget = $this->linksByTarget($links);

        $expected = [
            'css/site.css'         => ['link_type' => 'href', 'context' => 'link.href', 'line' => 2],
            '../up/page.html'      => ['link_type' => 'href', 'context' => 'a.href', 'line' => 4],
            'logo.png'             => ['link_type' => 'src', 'context' => 'img.src', 'line' => 5],
            'small.png'            => ['link_type' => 'srcset', 'context' => 'img.srcset', 'line' => 6],
            'large.png'            => ['link_type' => 'srcset', 'context' => 'img.srcset', 'line' => 6],
            '/learning/submit.php' => ['link_type' => 'action', 'context' => 'form.action', 'line' => 7],
            'alt.php'              => ['link_type' => 'formaction', 'context' => 'input.formaction', 'line' => 7],
            'movie.mp4'            => ['link_type' => 'data', 'context' => 'object.data', 'line' => 8],
            'lazy.png'             => ['link_type' => 'data-src', 'context' => 'img.data-src', 'line' => 9],
        ];
        foreach ($expected as $target => $meta) {
            $this->assertArrayHasKey($target, $byTarget, "target '$target' must be extracted");
            $link = $byTarget[$target];
            $this->assertSame($meta['link_type'], $link['link_type'], "link_type for '$target'");
            $this->assertSame($meta['context'], $link['context'], "context for '$target'");
            $this->assertSame($meta['line'], $link['line_number'], "line_number for '$target'");
            // The byte-offset contract: the recorded offset must point at the
            // raw target's exact bytes in the file (future fixer relies on it).
            $this->assertSame(
                $target,
                substr($html, $link['byte_offset'], strlen($target)),
                "byte_offset for '$target' must locate the raw bytes"
            );
        }
    }

    public function testHtmlExtractionHandlesMetaRefreshAndEntities(): void
    {
        $html = '<meta http-equiv="refresh" content="5;url=/learning/next.html">'
            . '<a href="page.php?a=1&amp;b=2">q</a>';

        $links = contentIndexExtractLinks($html, '.html');
        $byTarget = $this->linksByTarget($links);

        $this->assertArrayHasKey('/learning/next.html', $byTarget);
        $this->assertSame('refresh', $byTarget['/learning/next.html']['link_type']);
        $refresh = $byTarget['/learning/next.html'];
        $this->assertSame('/learning/next.html', substr($html, $refresh['byte_offset'], strlen('/learning/next.html')));

        // raw_target preserves the bytes as written; normalization decodes.
        $this->assertArrayHasKey('page.php?a=1&amp;b=2', $byTarget);
        $this->assertSame('page.php?a=1&b=2', contentIndexNormalizeTarget(html_entity_decode('page.php?a=1&amp;b=2', ENT_QUOTES | ENT_HTML5)));
    }

    // ----- Extraction: CSS / JS / text ----------------------------------

    public function testCssExtractionFindsUrlAndImport(): void
    {
        $css = "@import \"reset.css\";\nbody { background: url('../img/bg.png') no-repeat; }\n"
            . ".x { src: url(fonts/site.woff2); }\n";

        $links = contentIndexExtractLinks($css, '.css');
        $byTarget = $this->linksByTarget($links);

        $this->assertSame('import', $byTarget['reset.css']['link_type'] ?? null);
        $this->assertSame('url', $byTarget['../img/bg.png']['link_type'] ?? null);
        $this->assertSame('url', $byTarget['fonts/site.woff2']['link_type'] ?? null);
        foreach (['reset.css', '../img/bg.png', 'fonts/site.woff2'] as $target) {
            $this->assertSame($target, substr($css, $byTarget[$target]['byte_offset'], strlen($target)));
        }
    }

    public function testJsExtractionFindsUrlAndPathLiteralsOnly(): void
    {
        $js = "const api = \"https://api.example.test/v1\";\n"
            . "const tpl = './views/home.html';\n"
            . "var img = \"assets/logo.png\";\n"
            . "var cdn = \"//cdn.example.test/lib.js\";\n"
            . "let plain = \"hello world\";\n"
            . "let date = '2026-07-23';\n";

        $links = contentIndexExtractLinks($js, '.js');
        $targets = array_column($links, 'raw_target');
        sort($targets);
        $this->assertSame(
            ['./views/home.html', '//cdn.example.test/lib.js', 'assets/logo.png', 'https://api.example.test/v1'],
            $targets
        );
        foreach ($links as $link) {
            $this->assertSame($link['raw_target'], substr($js, $link['byte_offset'], strlen($link['raw_target'])));
        }
    }

    public function testMarkdownExtractionFindsLinksImagesReferencesAutolinks(): void
    {
        $md = "# Title\n\nSee [the guide](docs/guide.md) and ![logo](assets/logo.png \"Logo\").\n"
            . "Bracketed: [odd](<my file.html>)\n"
            . "[ref]: https://example.test/ref-target\n"
            . "Auto: <https://example.test/auto>\n"
            . "Inline HTML too: <a href=\"raw.html\">raw</a>\n";

        $links = contentIndexExtractLinks($md, '.md');
        $byTarget = $this->linksByTarget($links);

        $expected = [
            'docs/guide.md'                   => 'link',
            'assets/logo.png'                 => 'image',
            'my file.html'                    => 'link',
            'https://example.test/ref-target' => 'reference',
            'https://example.test/auto'       => 'autolink',
            'raw.html'                        => 'href',
        ];
        foreach ($expected as $target => $type) {
            $this->assertArrayHasKey($target, $byTarget, "'$target' must be extracted");
            $this->assertSame($type, $byTarget[$target]['link_type'], "link_type for '$target'");
            $this->assertSame(
                $target,
                substr($md, $byTarget[$target]['byte_offset'], strlen($target)),
                "byte_offset for '$target' must locate the raw bytes"
            );
        }
    }

    public function testPlainTextExtractionFindsBareUrls(): void
    {
        $txt = "See https://example.test/learning/guide.html for details.\nNothing else here.\n";
        $links = contentIndexExtractLinks($txt, '.txt');
        $this->assertCount(1, $links);
        $this->assertSame('https://example.test/learning/guide.html', $links[0]['raw_target']);
    }

    // ----- Normalization and skip rules ----------------------------------

    public function testNormalizeTargetLowersSchemeHostStripsFragmentFixesSlashes(): void
    {
        $this->assertSame(
            'https://gww.example.ca/Learning/Foo.html',
            contentIndexNormalizeTarget('HTTPS://GWW.Example.CA/Learning/Foo.html#top')
        );
        $this->assertSame('path/to/File.html', contentIndexNormalizeTarget('path\\to\\File.html'));
        $this->assertSame('/x.css', contentIndexNormalizeTarget('  /x.css '));
        $this->assertSame('//cdn.example.test/lib.js', contentIndexNormalizeTarget('//CDN.Example.Test/lib.js'));
        $this->assertSame('page.php?a=1&b=2', contentIndexNormalizeTarget('page.php?a=1&b=2#frag'));
    }

    public function testSkipTargetsAreFilteredOut(): void
    {
        foreach (['', '   ', '#', '#section', 'javascript:void(0)', 'data:image/png;base64,xyz', 'about:blank'] as $target) {
            $this->assertTrue(contentIndexShouldSkipTarget($target), "'$target' must be skipped");
        }
        foreach (['page.html', '/x/y.css', 'https://a.test/', 'mailto:x@y.test'] as $target) {
            $this->assertFalse(contentIndexShouldSkipTarget($target), "'$target' must not be skipped");
        }
    }

    // ----- Resolution -----------------------------------------------------

    public function testResolveRelativeLinksCaseInsensitivelyWithDefaultDocs(): void
    {
        $sourceId = $this->seedFileRow([
            'full_path' => $this->root . '/a/index.html', 'directory' => $this->root . '/a', 'name' => 'index.html',
        ]);
        $cssId = $this->seedFileRow([
            'full_path' => $this->root . '/css/Site.css', 'directory' => $this->root . '/css',
            'name' => 'Site.css', 'extension' => '.css',
        ]);
        $subId = $this->seedFileRow([
            'full_path' => $this->root . '/a/sub/index.html', 'directory' => $this->root . '/a/sub', 'name' => 'index.html',
        ]);

        $config = contentIndexNormalizeConfig($this->indexConfig());
        $sourceFile = ['id' => $sourceId, 'full_path' => $this->root . '/a/index.html', 'source' => 'learning'];

        // ../ traversal + case-insensitive match (NTFS semantics).
        $resolved = contentIndexResolveTarget($this->db, $sourceFile, '../CSS/site.css', $config);
        $this->assertSame(0, $resolved['is_external']);
        $this->assertSame($cssId, $resolved['target_file_id']);
        $this->assertSame(0, $resolved['is_broken']);

        // Directory link resolves via default documents.
        $resolved = contentIndexResolveTarget($this->db, $sourceFile, 'sub/', $config);
        $this->assertSame($subId, $resolved['target_file_id']);
        $this->assertSame(0, $resolved['is_broken']);

        // Query strings are ignored for resolution.
        $resolved = contentIndexResolveTarget($this->db, $sourceFile, '../css/Site.css?v=3', $config);
        $this->assertSame($cssId, $resolved['target_file_id']);

        // Missing internal target is broken.
        $resolved = contentIndexResolveTarget($this->db, $sourceFile, 'missing.png', $config);
        $this->assertSame(0, $resolved['is_external']);
        $this->assertNull($resolved['target_file_id']);
        $this->assertSame(1, $resolved['is_broken']);
    }

    public function testResolveWindowsStyleStoredPaths(): void
    {
        // Stored paths on prod are Windows-native; targets are URLs.
        $this->seedFileRow([
            'full_path' => 'E:\\Sites\\Learning\\a\\index.html', 'directory' => 'E:\\Sites\\Learning\\a', 'name' => 'index.html',
        ]);
        $cssId = $this->seedFileRow([
            'full_path' => 'E:\\Sites\\Learning\\css\\site.css', 'directory' => 'E:\\Sites\\Learning\\css',
            'name' => 'site.css', 'extension' => '.css',
        ]);

        $config = contentIndexNormalizeConfig($this->indexConfig([
            'scan_root' => 'E:\\Sites\\Learning',
            'sources'   => ['learning' => ['scan_root' => 'E:\\Sites\\Learning', 'base_url' => 'https://example.test/learning/']],
        ]));
        $sourceFile = ['full_path' => 'E:\\Sites\\Learning\\a\\index.html', 'source' => 'learning'];

        $resolved = contentIndexResolveTarget($this->db, $sourceFile, '../css/site.css', $config);
        $this->assertSame($cssId, $resolved['target_file_id']);
        $this->assertSame(0, $resolved['is_broken']);
    }

    public function testResolveAbsoluteRootRelativeAndCrossSource(): void
    {
        $sourceId = $this->seedFileRow([
            'full_path' => $this->root . '/a/index.html', 'directory' => $this->root . '/a', 'name' => 'index.html',
        ]);
        $docId = $this->seedFileRow([
            'full_path' => $this->root . '/docs/guide.html', 'directory' => $this->root . '/docs', 'name' => 'guide.html',
        ]);
        $publicId = $this->seedFileRow([
            'full_path' => $this->root . '-public/open/course.html', 'directory' => $this->root . '-public/open',
            'name' => 'course.html', 'source' => 'public',
        ]);

        $config = contentIndexNormalizeConfig($this->indexConfig());
        $sourceFile = ['id' => $sourceId, 'full_path' => $this->root . '/a/index.html', 'source' => 'learning'];

        // Absolute URL into our own base_url (host case-insensitive, http scheme tolerated).
        $resolved = contentIndexResolveTarget($this->db, $sourceFile, 'http://EXAMPLE.test/learning/docs/guide.html', $config);
        $this->assertSame(0, $resolved['is_external']);
        $this->assertSame($docId, $resolved['target_file_id']);

        // Root-relative under the base path prefix.
        $resolved = contentIndexResolveTarget($this->db, $sourceFile, '/learning/docs/guide.html', $config);
        $this->assertSame($docId, $resolved['target_file_id']);

        // Root-relative OUTSIDE the base path prefix: not in the inventory.
        $resolved = contentIndexResolveTarget($this->db, $sourceFile, '/hr/policies.html', $config);
        $this->assertSame(1, $resolved['is_external']);
        $this->assertNull($resolved['is_broken']);

        // Absolute URL into ANOTHER configured source resolves cross-source.
        $resolved = contentIndexResolveTarget($this->db, $sourceFile, 'https://public.example.test/open/course.html', $config);
        $this->assertSame(0, $resolved['is_external']);
        $this->assertSame($publicId, $resolved['target_file_id']);

        // Foreign host is external; mailto is external.
        $resolved = contentIndexResolveTarget($this->db, $sourceFile, 'https://elsewhere.test/x.html', $config);
        $this->assertSame(1, $resolved['is_external']);
        $this->assertNull($resolved['is_broken']);
        $resolved = contentIndexResolveTarget($this->db, $sourceFile, 'mailto:someone@example.test', $config);
        $this->assertSame(1, $resolved['is_external']);
    }

    // ----- Reading and encoding ------------------------------------------

    public function testReadFileDetectsEncodingAndStripsBom(): void
    {
        $bomPath = $this->writeFile('bom.html', "\xEF\xBB\xBF<p>hello</p>");
        $read = contentIndexReadFile($bomPath, 1048576);
        $this->assertSame('ok', $read['status']);
        $this->assertSame('UTF-8', $read['encoding']);
        $this->assertSame('<p>hello</p>', $read['text']);
        $this->assertSame(hash('sha256', "\xEF\xBB\xBF<p>hello</p>"), $read['hash'], 'hash covers the raw bytes');

        // Windows-1252 smart quotes convert to UTF-8.
        $cp1252 = "<p>\x93quoted\x94</p>";
        $qPath = $this->writeFile('quotes.html', $cp1252);
        $read = contentIndexReadFile($qPath, 1048576);
        $this->assertSame('ok', $read['status']);
        $this->assertStringContainsString("\u{201C}quoted\u{201D}", $read['text']);
    }

    public function testReadFileClassifiesBinaryByNulByte(): void
    {
        $path = $this->writeFile('fake.txt', "PK\x03\x04\x00\x00binary");
        $read = contentIndexReadFile($path, 1048576);
        $this->assertSame('binary', $read['status']);
        $this->assertSame('', $read['text']);
    }

    // ----- Run gating ------------------------------------------------------

    public function testRunOnceNoopsUntilACompletedScanExists(): void
    {
        $this->writeFile('a.html', '<p>x</p>');
        $result = contentIndexRunOnce($this->db, $this->indexConfig());
        $this->assertSame('noop', $result['action']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM file_contents')->fetchColumn());
    }

    // ----- End-to-end ------------------------------------------------------

    public function testRunOnceIndexesTreeExtractsLinksAndIsIdempotent(): void
    {
        $this->writeFile('index.html', "<html><body>\n<a href=\"docs/guide.html\">guide</a>\n"
            . "<link href=\"css/site.css\" rel=\"stylesheet\">\n"
            . "<img src=\"missing.png\">\n"
            . "<a href=\"https://elsewhere.test/x\">ext</a>\n"
            . "<p>Findable prose about llamas.</p></body></html>");
        $this->writeFile('docs/guide.html', '<html><body>A guide.</body></html>');
        $this->writeFile('css/site.css', "body { background: url('../img/bg.png'); }");
        $this->writeFile('img/bg.png', "\x89PNG\r\n\x1a\nnotreally");
        $this->writeFile('app.js', "var page = './index.html'; var junk = 'no link';");

        $this->runScanner();
        $result = contentIndexRunOnce($this->db, $this->indexConfig());

        $this->assertSame('completed', $result['action']);
        // index.html, guide.html, site.css, app.js — not the png.
        $this->assertSame(4, $result['stats']['indexed']);
        $this->assertSame(0, $result['remaining']);

        // FTS finds page content and returns a snippet on the name column too
        // (guards the denormalized-name defect from the plan).
        $hit = $this->db->query(
            "SELECT fc.file_id, snippet(file_contents_fts, 1, '[', ']', '…', 8) AS name_snip
             FROM file_contents_fts JOIN file_contents fc ON fc.id = file_contents_fts.rowid
             WHERE file_contents_fts MATCH 'llamas'"
        )->fetch();
        $this->assertNotFalse($hit, 'FTS must find indexed prose');

        // Links: resolved internal, broken internal, external, CSS url, JS literal.
        $links = $this->db->query(
            "SELECT f.name AS source_name, l.raw_target, l.is_external, l.is_broken,
                    l.target_file_id, tf.name AS target_name
             FROM file_links l
             JOIN files f ON f.id = l.source_file_id
             LEFT JOIN files tf ON tf.id = l.target_file_id"
        )->fetchAll();
        $byTarget = [];
        foreach ($links as $link) {
            $byTarget[$link['raw_target']] = $link;
        }

        $this->assertSame('guide.html', $byTarget['docs/guide.html']['target_name']);
        $this->assertSame(0, (int)$byTarget['docs/guide.html']['is_broken']);
        $this->assertSame('site.css', $byTarget['css/site.css']['target_name']);
        $this->assertSame(1, (int)$byTarget['missing.png']['is_broken']);
        $this->assertSame(1, (int)$byTarget['https://elsewhere.test/x']['is_external']);
        $this->assertSame('bg.png', $byTarget['../img/bg.png']['target_name'], 'CSS url() resolves relative to the CSS file');
        $this->assertSame('index.html', $byTarget['./index.html']['target_name'], 'JS literal resolves');

        // Second run: nothing to do.
        $again = contentIndexRunOnce($this->db, $this->indexConfig());
        $this->assertSame(0, $again['stats']['indexed']);
        $this->assertSame(0, $again['stats']['updated']);

        // Run history rows recorded.
        $runs = (int)$this->db->query('SELECT COUNT(*) FROM content_index_runs')->fetchColumn();
        $this->assertSame(2, $runs);
    }

    public function testJsLinksOnlyModeStoresLinksButNoContent(): void
    {
        $this->writeFile('app.js', "var secretContent = 'shibboleth'; var page = './target.html';");
        $this->writeFile('target.html', '<p>t</p>');
        $this->runScanner();

        contentIndexRunOnce($this->db, $this->indexConfig());

        $row = $this->db->query(
            "SELECT fc.content, fc.name FROM file_contents fc JOIN files f ON f.id = fc.file_id WHERE f.name = 'app.js'"
        )->fetch();
        $this->assertSame('', $row['content'], 'links_only mode must not store JS source');

        $ftsHit = $this->db->query("SELECT COUNT(*) FROM file_contents_fts WHERE file_contents_fts MATCH 'shibboleth'")->fetchColumn();
        $this->assertSame(0, (int)$ftsHit, 'JS source must not be searchable in links_only mode');

        $link = $this->db->query("SELECT raw_target FROM file_links WHERE raw_target = './target.html'")->fetchColumn();
        $this->assertSame('./target.html', $link, 'links must still be extracted from JS');
    }

    public function testJsFullModeStoresContent(): void
    {
        $this->writeFile('app.js', "var secretContent = 'shibboleth';");
        $this->runScanner();

        contentIndexRunOnce($this->db, $this->indexConfig(['js_mode' => 'full']));

        $ftsHit = $this->db->query("SELECT COUNT(*) FROM file_contents_fts WHERE file_contents_fts MATCH 'shibboleth'")->fetchColumn();
        $this->assertSame(1, (int)$ftsHit);
    }

    public function testContentChangeUpdatesFtsAndWritesChangeLog(): void
    {
        $path = $this->writeFile('page.html', '<p>original wording</p>');
        $this->runScanner();
        contentIndexRunOnce($this->db, $this->indexConfig());

        $originalHash = $this->db->query('SELECT content_hash FROM file_contents')->fetchColumn();

        // Content changes on disk; the scanner would refresh modified_at.
        file_put_contents($path, '<p>replacement text</p>');
        $this->db->exec("UPDATE files SET modified_at = '2026-07-02 12:00:00' WHERE name = 'page.html'");

        $result = contentIndexRunOnce($this->db, $this->indexConfig());
        $this->assertSame(1, $result['stats']['updated']);

        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM file_contents_fts WHERE file_contents_fts MATCH 'original'")->fetchColumn());
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM file_contents_fts WHERE file_contents_fts MATCH 'replacement'")->fetchColumn());

        $log = $this->db->query('SELECT * FROM content_change_log')->fetch();
        $this->assertNotFalse($log, 'a content change must be logged');
        $this->assertSame($originalHash, $log['previous_hash']);
        $this->assertNotSame($log['previous_hash'], $log['new_hash']);
    }

    public function testMtimeOnlyChangeReindexesWithoutChangeLog(): void
    {
        $this->writeFile('page.html', '<p>stable</p>');
        $this->runScanner();
        contentIndexRunOnce($this->db, $this->indexConfig());

        // mtime changed, bytes identical (e.g. a re-copied file).
        $this->db->exec("UPDATE files SET modified_at = '2026-07-02 12:00:00' WHERE name = 'page.html'");
        $result = contentIndexRunOnce($this->db, $this->indexConfig());

        $this->assertSame(1, $result['stats']['unchanged']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM content_change_log')->fetchColumn());
        // And the worklist is empty again (mtime_at_index refreshed).
        $config = contentIndexNormalizeConfig($this->indexConfig());
        $this->assertSame(0, contentIndexWorklistCount($this->db, $config));
    }

    // ----- The empirical pins ---------------------------------------------

    public function testCascadeDeleteRemovesContentAndKeepsFtsConsistent(): void
    {
        $this->writeFile('page.html', '<p>doomed content xyzzy</p>');
        $this->runScanner();
        contentIndexRunOnce($this->db, $this->indexConfig());

        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM file_contents_fts WHERE file_contents_fts MATCH 'xyzzy'")->fetchColumn());

        // The scanner's orphan removal deletes files rows directly; the cascade
        // must delete file_contents AND fire the FTS delete trigger.
        $this->db->exec("DELETE FROM files WHERE name = 'page.html'");

        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM file_contents')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM file_contents_fts WHERE file_contents_fts MATCH 'xyzzy'")->fetchColumn());

        $verify = contentIndexVerifyFts($this->db, false);
        $this->assertTrue($verify['ok'], 'FTS integrity-check must pass after a cascade delete');
    }

    public function testDeletingATargetFileFlagsItsInboundLinksBroken(): void
    {
        $this->writeFile('index.html', '<a href="docs/guide.html">g</a>');
        $this->writeFile('docs/guide.html', '<p>g</p>');
        $this->runScanner();
        contentIndexRunOnce($this->db, $this->indexConfig());

        $this->assertSame(0, (int)$this->db->query("SELECT is_broken FROM file_links WHERE raw_target = 'docs/guide.html'")->fetchColumn());

        $this->db->exec("DELETE FROM files WHERE name = 'guide.html'");

        $link = $this->db->query("SELECT target_file_id, is_broken FROM file_links WHERE raw_target = 'docs/guide.html'")->fetch();
        $this->assertNotFalse($link);
        $this->assertNull($link['target_file_id'], 'FK must SET NULL');
        $this->assertSame(1, (int)$link['is_broken'], 'inbound links must be re-flagged broken');
    }

    public function testVerifyFtsPassesOnHealthyIndexAndCanRebuild(): void
    {
        $this->writeFile('page.html', '<p>content</p>');
        $this->runScanner();
        contentIndexRunOnce($this->db, $this->indexConfig());

        $verify = contentIndexVerifyFts($this->db, false);
        $this->assertTrue($verify['ok']);
        $this->assertFalse($verify['rebuilt']);

        $verify = contentIndexVerifyFts($this->db, true);
        $this->assertTrue($verify['ok']);
    }

    // ----- Dry run ---------------------------------------------------------

    public function testDryRunReportsWithoutWriting(): void
    {
        $this->writeFile('a.html', '<p>x</p>');
        $this->runScanner();

        $result = contentIndexRunOnce($this->db, $this->indexConfig(['dry_run' => true]));
        $this->assertSame('dry_run', $result['action']);
        $this->assertSame(1, $result['candidates']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM file_contents')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM content_index_runs')->fetchColumn());
    }

    // ----- Review-pass regression pins (2026-07-23) ------------------------

    public function testFullModeReindexesByteIdenticalFiles(): void
    {
        // Default pass: JS is links-only.
        $this->writeFile('app.js', "var secretContent = 'shibboleth'; var page = './target.html';");
        $this->writeFile('target.html', '<p>t</p>');
        $this->runScanner();
        contentIndexRunOnce($this->db, $this->indexConfig());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM file_contents_fts WHERE file_contents_fts MATCH 'shibboleth'")->fetchColumn());

        // Simulate lost/corrupt link rows — the documented recovery is --full.
        $this->db->exec('DELETE FROM file_links');

        // A full run must re-extract links AND apply the new js_mode to
        // byte-identical files, not fast-path them as 'unchanged'. (Later
        // clock: the full-mode cursor is indexed_at < run start.)
        $result = contentIndexRunOnce($this->db, $this->indexConfig([
            'full' => true, 'js_mode' => 'full', 'now' => new DateTimeImmutable('2026-07-02 04:00:00'),
        ]));
        $this->assertSame(0, $result['stats']['unchanged'], 'full mode must not fast-path unchanged hashes');

        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM file_contents_fts WHERE file_contents_fts MATCH 'shibboleth'")->fetchColumn(), 'js_mode=full must reach byte-identical files via --full');
        $link = $this->db->query("SELECT COUNT(*) FROM file_links WHERE raw_target = './target.html'")->fetchColumn();
        $this->assertSame(1, (int)$link, 'full mode must repopulate file_links');
    }

    public function testChangeLogRecordsSentinelTransitions(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('chmod-based unreadable simulation needs a non-root user');
        }
        $path = $this->writeFile('page.html', '<p>version one</p>');
        $this->runScanner();
        contentIndexRunOnce($this->db, $this->indexConfig());
        $h1 = (string)$this->db->query('SELECT content_hash FROM file_contents')->fetchColumn();

        // File becomes unreadable: H1 -> '' sentinel must be logged.
        chmod($path, 0000);
        $this->db->exec("UPDATE files SET modified_at = '2026-07-02 12:00:00'");
        contentIndexRunOnce($this->db, $this->indexConfig());

        // File comes back with different content: '' -> H2 must be logged.
        chmod($path, 0644);
        file_put_contents($path, '<p>version two</p>');
        $this->db->exec("UPDATE files SET modified_at = '2026-07-02 13:00:00'");
        contentIndexRunOnce($this->db, $this->indexConfig());

        $rows = $this->db->query('SELECT previous_hash, new_hash FROM content_change_log ORDER BY id')->fetchAll();
        $this->assertCount(2, $rows, 'both sentinel transitions must be logged');
        $this->assertSame($h1, $rows[0]['previous_hash']);
        $this->assertSame('', $rows[0]['new_hash']);
        $this->assertSame('', $rows[1]['previous_hash']);
        $this->assertNotSame('', $rows[1]['new_hash']);
    }

    public function testCommentedOutLinksAreNotExtracted(): void
    {
        // Ordinary comment, a comment larger than PCRE backtrack limits, and
        // an unterminated comment — the blanking must survive all three
        // (the old regex blanking silently gave up on the big one).
        $bigComment = '<!-- ' . str_repeat('x', 1200000) . ' <a href="ghost2.html">g</a> -->';
        $html = '<!-- <a href="ghost.html">g</a> -->' . "\n"
            . $bigComment . "\n"
            . '<a href="live.html">live</a>' . "\n"
            . '<!-- unterminated <a href="ghost3.html">';
        $links = contentIndexExtractLinks($html, '.html');
        $targets = array_column($links, 'raw_target');
        $this->assertSame(['live.html'], $targets);
        $this->assertSame('live.html', substr($html, $links[0]['byte_offset'], strlen('live.html')), 'offsets stay exact after blanking');

        $css = "/* url('ghost.png') */\nbody { background: url('real.png'); }";
        $cssLinks = contentIndexExtractLinks($css, '.css');
        $this->assertSame(['real.png'], array_column($cssLinks, 'raw_target'));
    }

    public function testMalformedHtmlWithUnpairedQuoteStillExtractsLinks(): void
    {
        // A single unpaired quote in a ~140 KB file blew the PCRE JIT stack
        // under the backtracking tag pattern — and false was treated as
        // "no links". The atomic pattern must extract everything.
        $html = '<a href="start.html">a</a>' . "\n<span class=\"un closed\n"
            . str_repeat("<div class=\"row\"><a href=\"p.html\">x</a></div>\n", 3000);
        $error = null;
        $links = contentIndexExtractLinks($html, '.html', $error);
        $this->assertNull($error);
        $this->assertGreaterThan(3000, count($links));
    }

    public function testMetaRefreshPaddedUrlKeepsByteOffsetContract(): void
    {
        $html = "<meta http-equiv='refresh' content=\"0;url= padded.html\">";
        $links = contentIndexExtractLinks($html, '.html');
        $this->assertCount(1, $links);
        $this->assertSame('padded.html', $links[0]['raw_target']);
        $this->assertSame('padded.html', substr($html, $links[0]['byte_offset'], strlen('padded.html')));
    }

    public function testExtractionOffsetsAreRawByteOffsetsOnConvertedFiles(): void
    {
        // BOM + Windows-1252 smart quotes before the link: the stored UTF-8
        // text has different byte positions than the raw file — offsets must
        // be into the RAW bytes (the future byte-surgical fixer's contract).
        $raw = "\xEF\xBB\xBF<p>\x93quoted\x94 prose</p><a href=\"deep/page.html\">x</a>";
        $path = $this->writeFile('legacy.html', $raw);
        $this->seedFileRow(['full_path' => $path, 'directory' => dirname($path), 'name' => 'legacy.html', 'size_bytes' => strlen($raw)]);
        $this->seedCompletedScanRun();
        contentIndexRunOnce($this->db, $this->indexConfig());

        $link = $this->db->query("SELECT byte_offset, raw_target FROM file_links WHERE raw_target = 'deep/page.html'")->fetch();
        $this->assertNotFalse($link, 'link must be extracted from a converted file');
        $this->assertSame(
            'deep/page.html',
            substr($raw, (int)$link['byte_offset'], strlen('deep/page.html')),
            'byte_offset must locate the target in the RAW bytes, not the converted text'
        );
    }

    public function testDotSegmentsAndDefaultPortsResolveInternally(): void
    {
        $sourceId = $this->seedFileRow([
            'full_path' => $this->root . '/a/index.html', 'directory' => $this->root . '/a', 'name' => 'index.html',
        ]);
        $docId = $this->seedFileRow([
            'full_path' => $this->root . '/docs/guide.html', 'directory' => $this->root . '/docs', 'name' => 'guide.html',
        ]);
        $config = contentIndexNormalizeConfig($this->indexConfig());
        $sourceFile = ['id' => $sourceId, 'full_path' => $this->root . '/a/index.html', 'source' => 'learning'];

        // Dot segments in root-relative and absolute internal URLs collapse.
        $resolved = contentIndexResolveTarget($this->db, $sourceFile, '/learning/a/../docs/./guide.html', $config);
        $this->assertSame($docId, $resolved['target_file_id']);
        $resolved = contentIndexResolveTarget($this->db, $sourceFile, 'https://example.test/learning/x/../docs/guide.html', $config);
        $this->assertSame($docId, $resolved['target_file_id']);

        // Escaping the base prefix via .. is outside the inventory.
        $resolved = contentIndexResolveTarget($this->db, $sourceFile, '/learning/../hr/x.html', $config);
        $this->assertSame(1, $resolved['is_external']);

        // A default port on our own host is still internal.
        $resolved = contentIndexResolveTarget($this->db, $sourceFile, 'https://example.test:443/learning/docs/guide.html', $config);
        $this->assertSame($docId, $resolved['target_file_id']);
    }

    public function testEnsureSchemaUpgradesLegacyFileLinksTable(): void
    {
        // Installs created before resolved_source/resolved_path existed must
        // gain the columns via the guarded ALTERs (CREATE IF NOT EXISTS
        // cannot add columns to an existing table).
        $legacyPath = sys_get_temp_dir() . '/content_index_legacy_' . uniqid() . '.db';
        $legacy = new PDO('sqlite:' . $legacyPath);
        $legacy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        try {
            $legacy->exec('CREATE TABLE files (id INTEGER PRIMARY KEY AUTOINCREMENT, full_path TEXT NOT NULL UNIQUE)');
            $legacy->exec("CREATE TABLE file_links (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                source_file_id INTEGER NOT NULL,
                raw_target TEXT NOT NULL,
                normalized_target TEXT NOT NULL,
                target_file_id INTEGER,
                link_type TEXT NOT NULL,
                context TEXT,
                is_external INTEGER NOT NULL DEFAULT 0,
                is_broken INTEGER,
                byte_offset INTEGER,
                line_number INTEGER,
                extracted_at TEXT NOT NULL
            )");
            contentIndexEnsureSchema($legacy);
            $cols = array_column($legacy->query('PRAGMA table_info(file_links)')->fetchAll(PDO::FETCH_ASSOC), 'name');
            $this->assertContains('resolved_source', $cols);
            $this->assertContains('resolved_path', $cols);
        } finally {
            unset($legacy);
            foreach ([$legacyPath, $legacyPath . '-wal', $legacyPath . '-shm'] as $f) {
                if (file_exists($f)) {
                    @unlink($f);
                }
            }
        }
    }

    public function testProbePrefersSmallestNonEmptyFile(): void
    {
        $emptyPath = $this->writeFile('empty.css', '');
        $tinyPath = $this->writeFile('tiny.css', 'a{}');
        $this->seedFileRow(['full_path' => $emptyPath, 'directory' => dirname($emptyPath), 'name' => 'empty.css', 'extension' => '.css', 'size_bytes' => 0]);
        $this->seedFileRow(['full_path' => $tinyPath, 'directory' => dirname($tinyPath), 'name' => 'tiny.css', 'extension' => '.css', 'size_bytes' => 3]);

        $probe = contentIndexProbe($this->db, contentIndexNormalizeConfig($this->indexConfig()));
        $this->assertTrue($probe['ok']);
        $this->assertSame($tinyPath, $probe['path'], 'a zero-byte file proves less than a real read');
        $this->assertSame(3, $probe['bytes']);

        // With ONLY empty candidates, the probe still runs (ACL check at open).
        $this->db->exec('DELETE FROM files WHERE size_bytes > 0');
        $probe = contentIndexProbe($this->db, contentIndexNormalizeConfig($this->indexConfig()));
        $this->assertTrue($probe['ok']);
        $this->assertSame($emptyPath, $probe['path']);
    }

    public function testOrphanSweepCleansAfterForeignKeysOffDelete(): void
    {
        $this->writeFile('index.html', '<a href="docs/guide.html">g</a><p>sweepable xyzzy</p>');
        $this->writeFile('docs/guide.html', '<p>target</p>');
        $this->runScanner();
        contentIndexRunOnce($this->db, $this->indexConfig());

        // Simulate the standalone scanner (or an ad-hoc sqlite3 session)
        // deleting files rows on a connection WITHOUT foreign_keys = ON:
        // no cascades fire, index rows are orphaned.
        $rogue = new PDO('sqlite:' . $this->dbPath);
        $rogue->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $rogue->exec('DELETE FROM files');
        unset($rogue);
        $this->assertGreaterThan(0, (int)$this->db->query('SELECT COUNT(*) FROM file_contents')->fetchColumn(), 'precondition: rows were orphaned');

        // The next indexer invocation sweeps them and keeps FTS consistent.
        contentIndexRunOnce($this->db, $this->indexConfig());
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM file_contents')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM file_links')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM file_contents_fts WHERE file_contents_fts MATCH 'xyzzy'")->fetchColumn());
        $this->assertTrue(contentIndexVerifyFts($this->db, false)['ok']);
    }
}
