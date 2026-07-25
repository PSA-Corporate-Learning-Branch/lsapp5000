<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use ZipArchive;

class DocumentationExportServiceTest extends TestCase
{
    private string $workRoot;

    /** @var array{command:list<string>,timeout:int,input:string}|null */
    private ?array $captured = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (!defined('APP_ENCRYPTION_KEY')) {
            define('APP_ENCRYPTION_KEY', base64_encode(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        }

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/documentation_service.php';
        require_once __DIR__ . '/../../includes/documentation_import_service.php';
        require_once __DIR__ . '/../../includes/documentation_export_service.php';

        $this->workRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR
            . 'lsapp-doc-export-' . bin2hex(random_bytes(8));
        mkdir($this->workRoot, 0777, true);

        $GLOBALS['db'] = $this->db;
        $this->captured = null;
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->workRoot);
        parent::tearDown();
    }

    public function testExportServiceFunctionsAreAvailable(): void
    {
        $this->assertTrue(function_exists('exportDocumentationDocx'));
        $this->assertTrue(function_exists('documentationExportInjectPathMarker'));
        $this->assertTrue(function_exists('documentationExportReadPathMarker'));
    }

    public function testExportsMarkdownPageToDocxWithoutAShell(): void
    {
        $this->seedDoc('docs/guides/exporting.md', 'Exporting Guide', "# Exporting Guide\n\nBody text.\n");

        $result = exportDocumentationDocx(
            $this->db,
            'docs/guides/exporting.md',
            $this->exportRunner(),
            'E:/LSAppTools/pandoc/pandoc.exe',
            $this->imageFetcher([]),
            $this->workRoot
        );

        $this->assertTrue($result['ok'], $result['message'] ?? '');
        $this->assertSame('exporting-guide.docx', $result['filename']);
        $this->assertFileExists($result['docx_path']);

        $this->assertNotNull($this->captured);
        $this->assertSame('E:/LSAppTools/pandoc/pandoc.exe', $this->captured['command'][0]);
        $this->assertContains('--from=gfm', $this->captured['command']);
        $this->assertContains('--to=docx', $this->captured['command']);
        $this->assertContains('+RTS', $this->captured['command']);
        $this->assertContains('-M512M', $this->captured['command']);
        $this->assertLessThanOrEqual(60, $this->captured['timeout']);
        // Pandoc resolves images relative to the resource path we stage into.
        $this->commandOption($this->captured['command'], '--resource-path=');
        $this->commandOption($this->captured['command'], '--output=');
    }

    public function testExportInjectsRoundTripPathMarker(): void
    {
        $this->seedDoc('docs/guides/exporting.md', 'Exporting Guide', "# Exporting Guide\n\nBody.\n");

        $result = exportDocumentationDocx(
            $this->db,
            'docs/guides/exporting.md',
            $this->exportRunner(),
            'pandoc',
            $this->imageFetcher([]),
            $this->workRoot
        );
        $this->assertTrue($result['ok'], $result['message'] ?? '');

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($result['docx_path']) === true);
        $custom = $zip->getFromName('docProps/custom.xml');
        $types = $zip->getFromName('[Content_Types].xml');
        $rels = $zip->getFromName('_rels/.rels');
        $zip->close();

        $this->assertIsString($custom);
        $this->assertStringContainsString('LSAppDocPath', $custom);
        $this->assertStringContainsString('docs/guides/exporting.md', $custom);
        $this->assertStringContainsString('docProps/custom.xml', (string)$types);
        $this->assertStringContainsString('custom-properties', (string)$rels);

        // The marker round-trips back out through the reader.
        $this->assertSame(
            'docs/guides/exporting.md',
            documentationExportReadPathMarker($result['docx_path'])
        );
    }

    public function testExportStagesRelativeImagesAndRewritesReferences(): void
    {
        $this->seedDoc(
            'docs/guides/exporting.md',
            'Exporting Guide',
            "# Exporting Guide\n\n![Process map](media/map.png)\n"
        );

        $requested = [];
        $fetcher = function (string $repoPath) use (&$requested): ?array {
            $requested[] = $repoPath;
            return ['bytes' => $this->minimalPng(), 'mime' => 'image/png'];
        };

        $result = exportDocumentationDocx(
            $this->db,
            'docs/guides/exporting.md',
            $this->exportRunner(),
            'pandoc',
            $fetcher,
            $this->workRoot
        );

        $this->assertTrue($result['ok'], $result['message'] ?? '');
        // The image was resolved against the page's directory before fetching.
        $this->assertSame(['docs/guides/media/map.png'], $requested);
        // Pandoc saw a rewritten, staged reference — not the original repo-relative path.
        $this->assertNotNull($this->captured);
        $this->assertStringNotContainsString('media/map.png', $this->captured['input']);
        $this->assertMatchesRegularExpression('/!\[Process map\]\(img[0-9]+\.png\)/', $this->captured['input']);
        // The staged bytes live on the resource path pandoc was given.
        $resourcePath = $this->commandOption($this->captured['command'], '--resource-path=');
        $staged = glob($resourcePath . '/img*.png') ?: [];
        $this->assertCount(1, $staged);
        $this->assertSame($this->minimalPng(), file_get_contents($staged[0]));
    }

    public function testExportLeavesRemoteImagesUntouched(): void
    {
        $this->seedDoc(
            'docs/guides/exporting.md',
            'Exporting Guide',
            "# Exporting Guide\n\n![Logo](https://example.com/logo.png)\n"
        );

        $fetcher = function (string $repoPath): ?array {
            $this->fail('Remote images must not be fetched: ' . $repoPath);
        };

        $result = exportDocumentationDocx(
            $this->db,
            'docs/guides/exporting.md',
            $this->exportRunner(),
            'pandoc',
            $fetcher,
            $this->workRoot
        );

        $this->assertTrue($result['ok'], $result['message'] ?? '');
        $this->assertNotNull($this->captured);
        $this->assertStringContainsString('https://example.com/logo.png', $this->captured['input']);
    }

    public function testExportWarnsWhenImageCannotBeFetched(): void
    {
        $this->seedDoc(
            'docs/guides/exporting.md',
            'Exporting Guide',
            "# Exporting Guide\n\n![Broken](media/missing.png)\n"
        );

        $fetcher = static fn (string $repoPath): ?array => null;

        $result = exportDocumentationDocx(
            $this->db,
            'docs/guides/exporting.md',
            $this->exportRunner(),
            'pandoc',
            $fetcher,
            $this->workRoot
        );

        $this->assertTrue($result['ok'], $result['message'] ?? '');
        $this->assertNotEmpty($result['warnings']);
        // Unfetchable image is left exactly as authored, so nothing is silently dropped.
        $this->assertNotNull($this->captured);
        $this->assertStringContainsString('media/missing.png', $this->captured['input']);
    }

    public function testExportReturnsNotFoundForMissingPage(): void
    {
        $result = exportDocumentationDocx(
            $this->db,
            'docs/guides/does-not-exist.md',
            $this->exportRunner(),
            'pandoc',
            $this->imageFetcher([]),
            $this->workRoot
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('not_found', $result['error']);
    }

    public function testExportReportsPandocUnavailable(): void
    {
        $this->seedDoc('docs/guides/exporting.md', 'Exporting Guide', "# Exporting Guide\n\nBody.\n");

        $runner = static fn (array $command, int $timeout): array => [
            'code' => -1,
            'stdout' => '',
            'stderr' => 'could not start process',
            'timed_out' => false,
        ];

        $result = exportDocumentationDocx(
            $this->db,
            'docs/guides/exporting.md',
            $runner,
            'pandoc',
            $this->imageFetcher([]),
            $this->workRoot
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('pandoc_unavailable', $result['error']);
    }

    /**
     * A fake Pandoc: answers --version for the health check, and for a
     * conversion writes a minimal valid DOCX to the --output path while
     * capturing the command and the Markdown pandoc was asked to convert.
     */
    private function exportRunner(): callable
    {
        return function (array $command, int $timeout): array {
            if (in_array('--version', $command, true)) {
                return [
                    'code' => 0,
                    'stdout' => "pandoc 3.10.1\nFeatures: +server\n",
                    'stderr' => '',
                    'timed_out' => false,
                ];
            }
            $output = $this->commandOption($command, '--output=');
            $input = '';
            foreach ($command as $arg) {
                if (str_ends_with($arg, '.md')) {
                    $input = (string)file_get_contents($arg);
                }
            }
            $this->captured = ['command' => $command, 'timeout' => $timeout, 'input' => $input];
            file_put_contents($output, $this->minimalDocx());
            return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        };
    }

    /**
     * @param array<string,array{bytes:string,mime:string}> $map
     */
    private function imageFetcher(array $map): callable
    {
        return static fn (string $repoPath): ?array => $map[$repoPath] ?? null;
    }

    private function seedDoc(string $path, string $title, string $content): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES (:path, :name, :dir, :title, :content, :sha, :size, :synced)'
        );
        $stmt->execute([
            ':path' => $path,
            ':name' => basename($path),
            ':dir' => dirname($path),
            ':title' => $title,
            ':content' => $content,
            ':sha' => str_repeat('a', 40),
            ':size' => strlen($content),
            ':synced' => '2026-07-25 00:00:00',
        ]);
    }

    /** @param list<string> $command */
    private function commandOption(array $command, string $prefix): string
    {
        foreach ($command as $argument) {
            if (str_starts_with($argument, $prefix)) {
                return substr($argument, strlen($prefix));
            }
        }
        $this->fail('Missing command option ' . $prefix);
    }

    private function minimalPng(): string
    {
        return base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwADhQGAWjR9awAAAABJRU5ErkJggg=='
        );
    }

    /** A minimal but structurally valid DOCX package (zip with the required parts). */
    private function minimalDocx(): string
    {
        $path = $this->workRoot . DIRECTORY_SEPARATOR . 'min-' . bin2hex(random_bytes(4)) . '.docx';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString(
            '[Content_Types].xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml"'
            . ' ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>'
        );
        $zip->addFromString(
            '_rels/.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1"'
            . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument"'
            . ' Target="word/document.xml"/>'
            . '</Relationships>'
        );
        $zip->addFromString(
            'word/document.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body><w:p><w:r><w:t>Body.</w:t></w:r></w:p></w:body></w:document>'
        );
        $zip->close();
        $bytes = (string)file_get_contents($path);
        unlink($path);
        return $bytes;
    }

    private function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($directory);
    }
}
