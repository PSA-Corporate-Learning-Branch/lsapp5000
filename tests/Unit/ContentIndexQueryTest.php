<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PDO;
use DateTimeImmutable;

require_once __DIR__ . '/../../includes/content_scan_service.php';
require_once __DIR__ . '/../../includes/content_index_service.php';

/**
 * Tests for the content index query layer (#307 Phase 2) —
 * contentIndexSearch / Stats / BrokenLink* / ExternalDomains / UrlLookup —
 * exercised over a real temp tree populated by the actual scanner + indexer.
 */
class ContentIndexQueryTest extends TestCase
{
    private PDO $db;
    private string $dbPath;
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dbPath = sys_get_temp_dir() . '/content_index_query_test_' . uniqid() . '.db';
        $this->db = new PDO('sqlite:' . $this->dbPath);
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('PRAGMA foreign_keys = ON');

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
                source TEXT NOT NULL, {$col} TEXT NOT NULL,
                file_count INTEGER NOT NULL, total_size_bytes INTEGER NOT NULL,
                PRIMARY KEY (source, {$col})
            )");
        }
        contentScanEnsureSchema($this->db);
        contentIndexEnsureSchema($this->db);

        $this->root = sys_get_temp_dir() . '/content_index_query_root_' . uniqid();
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
     * @return array<string,array{scan_root:string, base_url:string}>
     */
    private function sourcesRegistry(): array
    {
        return ['learning' => ['scan_root' => $this->root, 'base_url' => 'https://example.test/learning/']];
    }

    /** Scan the temp tree, then index it. */
    private function scanAndIndex(): void
    {
        $config = [
            'source' => 'learning', 'scan_root' => $this->root, 'scan_type' => 'full', 'force' => true,
            'now' => new DateTimeImmutable('2026-07-01 02:00:00'),
        ];
        $guard = 0;
        do {
            $result = contentScanRunOnce($this->db, $config);
            $config['force'] = false;
            $config['scan_type'] = 'incremental';
        } while (($result['status'] ?? '') !== 'completed' && ++$guard < 50);

        contentIndexRunOnce($this->db, [
            'source' => 'learning', 'scan_root' => $this->root, 'base_url' => 'https://example.test/learning/',
            'sources' => $this->sourcesRegistry(),
            'now' => new DateTimeImmutable('2026-07-02 03:00:00'), 'max_seconds' => 300,
        ]);
    }

    // ----- FTS query sanitization -----------------------------------------

    public function testFtsQueryNeutralizesOperatorsAndKeepsPrefix(): void
    {
        $this->assertSame('"llama" "AND" "(x""y)"', contentIndexFtsQuery('llama AND (x"y)'));
        $this->assertSame('"learn"*', contentIndexFtsQuery('learn*'));
        $this->assertSame('', contentIndexFtsQuery('   '));
        $this->assertSame('', contentIndexFtsQuery('*'));
    }

    // ----- Search -----------------------------------------------------------

    public function testFtsSearchMatchesStemsAndFilters(): void
    {
        $this->writeFile('a/course.html', '<p>Advanced llama grooming techniques for learning professionals.</p>');
        $this->writeFile('b/notes.txt', 'llamas are excellent');
        $this->writeFile('c/style.css', 'body { color: red; } /* llama */');
        $this->scanAndIndex();

        // Porter stemming: "llama" matches "llamas" too.
        $result = contentIndexSearch($this->db, ['query' => 'llama']);
        $this->assertNull($result['error']);
        $this->assertSame(3, $result['total']);
        $this->assertStringContainsString('[MARK]', (string)$result['rows'][0]['context']);

        // Extension filter narrows.
        $result = contentIndexSearch($this->db, ['query' => 'llama', 'extension' => '.html']);
        $this->assertSame(1, $result['total']);
        $this->assertSame('course.html', $result['rows'][0]['name']);

        // A stray quote must not be a syntax error.
        $result = contentIndexSearch($this->db, ['query' => 'llama " (']);
        $this->assertNull($result['error']);
    }

    public function testExactSearchIsCaseSensitiveWithContext(): void
    {
        $this->writeFile('a.html', '<p>The Llama Council convenes.</p>');
        $this->writeFile('b.html', '<p>lowercase llama here.</p>');
        $this->scanAndIndex();

        $result = contentIndexSearch($this->db, ['query' => 'Llama', 'mode' => 'exact']);
        $this->assertSame(1, $result['total']);
        $this->assertSame('a.html', $result['rows'][0]['name']);
        $this->assertStringContainsString('Llama Council', (string)$result['rows'][0]['context']);
    }

    // ----- Link reports ------------------------------------------------------

    public function testBrokenLinkTargetsGroupAndDrillDown(): void
    {
        $this->writeFile('one.html', '<a href="missing.png">x</a><a href="also-gone.css">y</a>');
        $this->writeFile('two.html', '<img src="missing.png">');
        $this->scanAndIndex();

        $grouped = contentIndexBrokenLinkTargets($this->db, '', 50, 0);
        $this->assertSame(2, $grouped['total']);
        $this->assertSame('missing.png', $grouped['rows'][0]['normalized_target'], 'most-referenced target first');
        $this->assertSame(2, $grouped['rows'][0]['occurrences']);
        $this->assertSame(2, $grouped['rows'][0]['files']);

        $drill = contentIndexBrokenLinks($this->db, ['target' => 'missing.png']);
        $this->assertSame(2, $drill['total']);
        $names = array_column($drill['rows'], 'name');
        sort($names);
        $this->assertSame(['one.html', 'two.html'], $names);
    }

    public function testDeadUrlsSplitFromMissingFilesAndJsHintsAreNeverBroken(): void
    {
        $this->writeFile('page.html', '<a href="/learning/gone.html">dead url</a><img src="missing.png">');
        $this->writeFile('player.js', "var mod = '../lib/oop'; var tok = 'string.attribute-value.xml';");
        $this->scanAndIndex();

        // The report split: address-shaped targets vs in-package paths.
        $urls = contentIndexBrokenLinkTargets($this->db, '', 50, 0, 'urls');
        $this->assertSame(1, $urls['total']);
        $this->assertSame('/learning/gone.html', $urls['rows'][0]['normalized_target']);

        $files = contentIndexBrokenLinkTargets($this->db, '', 50, 0, 'files');
        $this->assertSame(1, $files['total']);
        $this->assertSame('missing.png', $files['rows'][0]['normalized_target']);

        // JS string literals are hints: unresolved ones are UNVERIFIABLE
        // (NULL), never broken — module IDs and token names must not flood
        // the report.
        $jsRows = $this->db->query(
            "SELECT raw_target, is_broken FROM file_links WHERE context = 'js.string'"
        )->fetchAll();
        $this->assertNotEmpty($jsRows);
        foreach ($jsRows as $row) {
            $this->assertNull($row['is_broken'], "js literal '{$row['raw_target']}' must be unverifiable, not broken");
        }

        $stats = contentIndexStats($this->db);
        $this->assertSame(1, $stats['broken_urls']);
        $this->assertSame(1, $stats['broken_files']);
        $this->assertSame(2, $stats['broken'], 'js hints are excluded from every broken count');

        // Occurrence view honours the kind filter when not target-drilled.
        $occ = contentIndexBrokenLinks($this->db, ['kind' => 'urls']);
        $this->assertSame(1, $occ['total']);
        $this->assertSame('/learning/gone.html', $occ['rows'][0]['raw_target']);
    }

    public function testExternalDomainsAggregateByHost(): void
    {
        $this->writeFile('links.html', '<a href="https://a.test/x">1</a><a href="https://a.test/y">2</a>'
            . '<a href="https://A.TEST/x">dup</a><a href="mailto:z@b.test">m</a>');
        $this->scanAndIndex();

        $domains = contentIndexExternalDomains($this->db);
        $byHost = array_column($domains, null, 'host');
        $this->assertSame(3, $byHost['a.test']['links'], 'host casing collapses');
        $this->assertSame(2, $byHost['a.test']['targets']);
        $this->assertSame(1, $byHost['mailto:']['links']);
        $this->assertSame('a.test', $domains[0]['host'], 'most-linked host first');
    }

    public function testUrlLookupFindsEverySpellingOfAnInternalTarget(): void
    {
        $this->writeFile('target.html', '<p>the destination</p>');
        $this->writeFile('a/rel.html', '<a href="../target.html">rel</a>');
        $this->writeFile('root-rel.html', '<a href="/learning/target.html">root</a>');
        $this->writeFile('abs.html', '<a href="https://example.test/learning/target.html">abs</a>');
        $this->scanAndIndex();

        $lookup = contentIndexUrlLookup($this->db, 'https://example.test/learning/target.html', $this->sourcesRegistry());
        $this->assertSame('internal', $lookup['kind']);
        $this->assertNotNull($lookup['file']);
        $this->assertSame(3, $lookup['total'], 'relative, root-relative, and absolute spellings all found');

        // A bare path resolves the same way.
        $lookup = contentIndexUrlLookup($this->db, 'target.html', $this->sourcesRegistry());
        $this->assertSame('internal', $lookup['kind']);
        $this->assertSame(3, $lookup['total']);
    }

    public function testDeadTargetLookupFindsRelativeSpellings(): void
    {
        // The 2026-07-24 prod case verbatim: a copied course page links
        // ../embc/Resources/*.pdf relative to itself; no such files exist.
        // Pasting the (404ing) absolute URL must still find the page.
        $this->writeFile(
            'RL_test/EMBC/index-allan.html',
            '<a href="../embc/Resources/traveller_screening_process.pdf" download>Traveller Screening Process (pdf)</a>'
        );
        $this->scanAndIndex();

        $lookup = contentIndexUrlLookup(
            $this->db,
            'https://example.test/learning/RL_test/embc/Resources/traveller_screening_process.pdf',
            $this->sourcesRegistry()
        );
        $this->assertSame('missing', $lookup['kind'], 'a URL inside the inventory with no file is MISSING, not external');
        $this->assertSame('rl_test/embc/resources/traveller_screening_process.pdf', $lookup['resolved_path']);
        $this->assertSame(1, $lookup['total'], 'the linking page is found despite the relative spelling');
        $this->assertSame('index-allan.html', $lookup['rows'][0]['name']);
        $this->assertSame(1, (int)$lookup['rows'][0]['is_broken']);
    }

    public function testBrokenTargetsCollapseSpellingsByCanonicalIdentity(): void
    {
        // Two spellings of ONE dead target from different directories.
        $this->writeFile('a.html', '<img src="shared/gone.pdf">');
        $this->writeFile('sub/b.html', '<img src="../shared/gone.pdf">');
        $this->scanAndIndex();

        $grouped = contentIndexBrokenLinkTargets($this->db, '', 50, 0, 'files');
        $this->assertSame(1, $grouped['total'], 'spelling variants collapse into one canonical row');
        $this->assertSame('shared/gone.pdf', $grouped['rows'][0]['resolved_path']);
        $this->assertSame(2, $grouped['rows'][0]['occurrences']);
        $this->assertSame(2, $grouped['rows'][0]['files']);

        // Drill-down by canonical identity returns both occurrences.
        $drill = contentIndexBrokenLinks($this->db, [
            'resolved_source' => 'learning', 'resolved_path' => 'shared/gone.pdf',
        ]);
        $this->assertSame(2, $drill['total']);
    }

    public function testUrlLookupExternalMatchesNormalizedTarget(): void
    {
        $this->writeFile('out.html', '<a href="https://Elsewhere.test/page#frag">e</a>');
        $this->scanAndIndex();

        $lookup = contentIndexUrlLookup($this->db, 'https://elsewhere.test/page', $this->sourcesRegistry());
        $this->assertSame('external', $lookup['kind']);
        $this->assertSame(1, $lookup['total']);
        $this->assertSame('out.html', $lookup['rows'][0]['name']);
    }

    // ----- Stats --------------------------------------------------------------

    public function testStatsCountIndexLinksAndLastRun(): void
    {
        $this->writeFile('page.html', '<a href="gone.html">broken</a><a href="https://x.test/">ext</a>');
        $this->scanAndIndex();

        $stats = contentIndexStats($this->db);
        $this->assertSame(1, $stats['indexed_files']);
        $this->assertSame(2, $stats['links']);
        $this->assertSame(1, $stats['broken']);
        $this->assertSame(1, $stats['external']);
        $this->assertNotNull($stats['last_run']);
        $this->assertSame('completed', $stats['last_run']['status']);
    }
}
