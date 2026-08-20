<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use ZipArchive;

class DocumentationImportServiceTest extends TestCase
{
    private string $workRoot;

    /** @var array<int, array{method:string,url:string,body:?string}> */
    private array $capturedRequests = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!defined('APP_ENCRYPTION_KEY')) {
            define('APP_ENCRYPTION_KEY', base64_encode(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        }

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/app_settings.php';
        require_once __DIR__ . '/../../includes/github_client.php';
        require_once __DIR__ . '/../../includes/documentation_service.php';

        $service = __DIR__ . '/../../includes/documentation_import_service.php';
        if (is_file($service)) {
            require_once $service;
        }
        require_once __DIR__ . '/../../includes/documentation_export_service.php';

        $this->workRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR
            . 'lsapp-doc-import-' . bin2hex(random_bytes(8));
        mkdir($this->workRoot, 0777, true);

        $GLOBALS['db'] = $this->db;
        setAppSetting('github_api_token_encrypted', 'fake-test-token');
        setAppSetting('github_org', 'PSA-Corporate-Learning-Branch');
        setAppSetting('documentation_write_mode', 'direct-to-main');
        setAppSetting('documentation_write_repo', 'lsapp-docs-test');
        setAppSetting('documentation_write_rate_limit_per_hour', '30');

        $GLOBALS['__github_http_hook'] = null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['__github_http_hook'] = null;
        $this->removeTree($this->workRoot);
        parent::tearDown();
    }

    public function testImportServiceFunctionsAreAvailable(): void
    {
        $this->assertTrue(function_exists('validateDocumentationDocxUpload'));
        $this->assertTrue(function_exists('documentationPandocHealthCheck'));
        $this->assertTrue(function_exists('createDocumentationImport'));
        $this->assertTrue(function_exists('loadDocumentationImport'));
        $this->assertTrue(function_exists('commitDocumentationImport'));
    }

    public function testAcceptsARealDocxPackage(): void
    {
        $path = $this->makeDocx();
        $result = validateDocumentationDocxUpload($this->uploadFor($path, 'guide.docx'));

        $this->assertTrue($result['ok']);
        $this->assertSame(filesize($path), $result['size']);
    }

    public function testRejectsZipThatIsNotADocxPackage(): void
    {
        $path = $this->workRoot . DIRECTORY_SEPARATOR . 'fake.docx';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('notes.txt', 'not a Word document');
        $zip->close();

        $result = validateDocumentationDocxUpload($this->uploadFor($path, 'fake.docx'));

        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_docx', $result['error']);
    }

    public function testRejectsLegacyDocExtension(): void
    {
        $path = $this->makeDocx();
        $result = validateDocumentationDocxUpload($this->uploadFor($path, 'legacy.doc'));

        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_extension', $result['error']);
    }

    public function testRejectsUploadAboveTenMegabytesBeforeConversion(): void
    {
        $path = $this->makeDocx();
        $upload = $this->uploadFor($path, 'large.docx');
        $upload['size'] = 10 * 1024 * 1024 + 1;

        $result = validateDocumentationDocxUpload($upload);

        $this->assertFalse($result['ok']);
        $this->assertSame('too_large', $result['error']);
    }

    public function testHealthCheckUsesConfiguredBinaryWithoutAShell(): void
    {
        $captured = [];
        $runner = function (array $command, int $timeout) use (&$captured): array {
            $captured = ['command' => $command, 'timeout' => $timeout];
            return [
                'code' => 0,
                'stdout' => "pandoc 3.10.1\nFeatures: +server +lua\n",
                'stderr' => '',
                'timed_out' => false,
            ];
        };

        $result = documentationPandocHealthCheck('E:/LSAppTools/pandoc/pandoc.exe', $runner);

        $this->assertTrue($result['ok']);
        $this->assertSame('3.10.1', $result['version']);
        $this->assertSame(
            ['E:/LSAppTools/pandoc/pandoc.exe', '--version'],
            $captured['command']
        );
        $this->assertLessThanOrEqual(10, $captured['timeout']);
    }

    public function testHealthCheckSurfacesMissingBinary(): void
    {
        $runner = static fn (array $command, int $timeout): array => [
            'code' => -1,
            'stdout' => '',
            'stderr' => 'could not start process',
            'timed_out' => false,
        ];

        $result = documentationPandocHealthCheck('E:/missing/pandoc.exe', $runner);

        $this->assertFalse($result['ok']);
        $this->assertSame('unavailable', $result['error']);
    }

    public function testHealthCheckRejectsMissingAbsoluteBinaryBeforeStartingAProcess(): void
    {
        $missing = $this->workRoot . DIRECTORY_SEPARATOR . 'missing-pandoc';

        $result = documentationPandocHealthCheck($missing);

        $this->assertFalse($result['ok']);
        $this->assertSame('unavailable', $result['error']);
        $this->assertStringContainsString('does not exist', $result['message']);
    }

    public function testCreateImportRunsSandboxedConversionAndNormalizesImages(): void
    {
        $docx = $this->makeDocx();
        $captured = [];
        $runner = function (array $command, int $timeout) use (&$captured): array {
            $captured = ['command' => $command, 'timeout' => $timeout];
            $outputArg = $this->commandOption($command, '--output=');
            $mediaArg = $this->commandOption($command, '--extract-media=');
            mkdir($mediaArg . DIRECTORY_SEPARATOR . 'media', 0777, true);
            file_put_contents(
                $mediaArg . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'image1.png',
                $this->minimalPng()
            );
            // Pandoc rewrites the reference using the --extract-media value
            // exactly as it was given, so an absolute argument comes back as
            // an absolute src. Anything else is a fiction (#434).
            file_put_contents(
                $outputArg,
                "# Imported Guide\r\n\r\n"
                . '<img src="' . $mediaArg . '/media/image1.png" style="width:2in" alt="Process map" />'
                . "\r\n\r\n\r\nBody.\r\n"
            );
            return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        };

        $result = createDocumentationImport(
            $this->uploadFor($docx, 'Imported Guide.docx'),
            'IDIR\\TEST001',
            $this->workRoot,
            'E:/LSAppTools/pandoc/pandoc.exe',
            $runner
        );

        $this->assertTrue($result['ok']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $result['id']);
        $this->assertSame('Imported Guide', $result['title']);
        $this->assertStringContainsString('![Process map](media/media/image1.png)', $result['markdown']);
        $this->assertStringNotContainsString($this->workRoot, $result['markdown']);
        $this->assertStringNotContainsString('<img', $result['markdown']);
        $this->assertStringNotContainsString("\r", $result['markdown']);
        $this->assertStringNotContainsString("\n\n\n", $result['markdown']);
        $this->assertCount(1, $result['media']);
        $this->assertSame('media/media/image1.png', $result['media'][0]['relative_path']);
        $this->assertFileDoesNotExist(
            $this->workRoot . DIRECTORY_SEPARATOR . $result['id'] . DIRECTORY_SEPARATOR . 'source.docx',
            'The original Word upload is no longer needed after successful conversion.'
        );

        $this->assertSame('E:/LSAppTools/pandoc/pandoc.exe', $captured['command'][0]);
        $this->assertContains('--sandbox', $captured['command']);
        $this->assertContains('--from=docx', $captured['command']);
        $this->assertContains('--to=gfm', $captured['command']);
        $this->assertContains('--wrap=none', $captured['command']);
        $this->assertContains('--track-changes=accept', $captured['command']);
        $this->assertContains('+RTS', $captured['command']);
        $this->assertContains('-M512M', $captured['command']);
        $this->assertLessThanOrEqual(60, $captured['timeout']);
    }

    /**
     * #434: pandoc echoes the `--extract-media` path back into every image
     * reference verbatim. We hand it an absolute path, so the conversion host's
     * own filesystem layout used to leak into the committed Markdown — the
     * uploaded page rendered ten broken images pointing at
     * `E:\WebSites\...\docs-conversion\<id>\media\...`.
     */
    public function testAbsoluteExtractMediaPathNeverReachesThePreviewOrTheCommit(): void
    {
        $docx = $this->makeDocx();
        $png = $this->minimalPng();
        $runner = function (array $command, int $timeout) use ($png): array {
            $outputArg = $this->commandOption($command, '--output=');
            $mediaArg = $this->commandOption($command, '--extract-media=');
            mkdir($mediaArg . DIRECTORY_SEPARATOR . 'media', 0777, true);
            file_put_contents(
                $mediaArg . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'image1.png',
                $png
            );
            file_put_contents(
                $outputArg,
                "# Before Your Class\n\n" . '![](' . $mediaArg . '/media/image1.png)' . "\n"
            );
            return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        };

        $import = createDocumentationImport(
            $this->uploadFor($docx, 'Before Your Class.docx'),
            'IDIR\\TEST001',
            $this->workRoot,
            'E:/LSAppTools/pandoc/pandoc.exe',
            $runner
        );

        $this->assertTrue($import['ok']);
        $this->assertSame("# Before Your Class\n\n![](media/media/image1.png)\n", $import['markdown']);

        $preview = documentationImportPreviewMarkdown(
            (string)$import['markdown'],
            (string)$import['id'],
            $import['media'],
            '/lsapp'
        );
        $this->assertStringContainsString(
            '](/lsapp/documentation/import-media.php?id=' . $import['id'],
            $preview
        );
        $this->assertStringNotContainsString($this->workRoot, $preview);

        $rewritten = rewriteDocumentationImportMedia(
            (string)$import['markdown'],
            $import['media'],
            'docs/guides',
            'before-your-class'
        );

        $expected = 'media/before-your-class-' . substr(hash('sha256', $png), 0, 12) . '.png';
        $this->assertTrue($rewritten['ok']);
        $this->assertSame("# Before Your Class\n\n![](" . $expected . ")\n", $rewritten['markdown']);
        $this->assertStringNotContainsString($this->workRoot, $rewritten['markdown']);
        $this->assertSame('docs/guides/' . $expected, $rewritten['files'][0]['repo_path']);
    }

    /**
     * The production host is Windows, so the work directory reaches pandoc with
     * backslashes while pandoc joins its own trailing segments with forward
     * slashes — the mixed spelling that shipped the broken links in #434. Every
     * other test here runs on POSIX paths and would never see it.
     */
    public function testWindowsWorkPathsAreStrippedFromPandocOutput(): void
    {
        $work = 'E:\\WebSites\\keplerlms-data\\storage\\uploads\\docs-conversion'
            . '\\28fce896cd40f757b9afc8c1ba05e6c3';

        $this->assertSame(
            "![](media/media/image1.png)\n",
            documentationImportStripWorkPaths('![](' . $work . '\\media/media/image1.png)' . "\n", $work)
        );
        $this->assertSame(
            "![](media/media/image1.png)\n",
            documentationImportStripWorkPaths(
                '![](' . str_replace('\\', '/', $work) . '/media/media/image1.png)' . "\n",
                $work
            )
        );
    }

    public function testCreateImportRemovesWorkDirectoryWhenPandocFails(): void
    {
        $docx = $this->makeDocx();
        $runner = static fn (array $command, int $timeout): array => [
            'code' => 4,
            'stdout' => '',
            'stderr' => 'could not parse docx',
            'timed_out' => false,
        ];

        $result = createDocumentationImport(
            $this->uploadFor($docx, 'bad.docx'),
            'IDIR\\TEST001',
            $this->workRoot,
            'pandoc',
            $runner
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('conversion_failed', $result['error']);
        $entries = array_values(array_filter(
            array_diff(scandir($this->workRoot), ['.', '..']),
            static fn (string $entry): bool => preg_match('/^[a-f0-9]{32}$/', $entry) === 1
        ));
        $this->assertSame([], $entries, 'Failed conversions must not leave UUID work directories.');
    }

    public function testLoadImportRequiresSameOwnerAndRejectsTraversalId(): void
    {
        $import = $this->makeCompletedImport(
            "# Guide\n\nBody.\n",
            [],
            'IDIR\\TEST001'
        );

        $owned = loadDocumentationImport($import['id'], 'IDIR\\TEST001', $this->workRoot);
        $other = loadDocumentationImport($import['id'], 'IDIR\\OTHER', $this->workRoot);
        $traversal = loadDocumentationImport('../' . $import['id'], 'IDIR\\TEST001', $this->workRoot);

        $this->assertTrue($owned['ok']);
        $this->assertFalse($other['ok']);
        $this->assertSame('forbidden', $other['error']);
        $this->assertFalse($traversal['ok']);
        $this->assertSame('not_found', $traversal['error']);
    }

    public function testExpiredImportIsRejectedAndRemoved(): void
    {
        $import = $this->makeCompletedImport("# Guide\n", [], 'IDIR\\TEST001');
        $metadataPath = $import['directory'] . DIRECTORY_SEPARATOR . 'metadata.json';
        $metadata = json_decode((string)file_get_contents($metadataPath), true);
        $metadata['created_at'] = time() - DOCUMENTATION_IMPORT_MAX_AGE_SECONDS - 1;
        file_put_contents($metadataPath, json_encode($metadata));

        $result = loadDocumentationImport($import['id'], 'IDIR\\TEST001', $this->workRoot);

        $this->assertFalse($result['ok']);
        $this->assertSame('expired', $result['error']);
        $this->assertDirectoryDoesNotExist($import['directory']);
    }

    public function testMediaPathsAreDeterministicAndRelativeToTargetPage(): void
    {
        $png = $this->minimalPng();
        $source = $this->workRoot . DIRECTORY_SEPARATOR . 'image1.png';
        file_put_contents($source, $png);
        $media = [[
            'relative_path' => 'media/media/image1.png',
            'absolute_path' => $source,
            'mime' => 'image/png',
            'size' => strlen($png),
            'sha256' => hash('sha256', $png),
        ]];

        $result = rewriteDocumentationImportMedia(
            "![Process](media/media/image1.png)\n",
            $media,
            'docs/guides',
            'new-guide'
        );

        $expectedName = 'new-guide-' . substr(hash('sha256', $png), 0, 12) . '.png';
        $this->assertTrue($result['ok']);
        $this->assertSame("![Process](media/{$expectedName})\n", $result['markdown']);
        $this->assertSame('docs/guides/media/' . $expectedName, $result['files'][0]['repo_path']);
    }

    public function testIdenticalExtractedImagesShareOneGitHubFile(): void
    {
        $png = $this->minimalPng();
        $first = $this->workRoot . DIRECTORY_SEPARATOR . 'image1.png';
        $second = $this->workRoot . DIRECTORY_SEPARATOR . 'image2.png';
        file_put_contents($first, $png);
        file_put_contents($second, $png);
        $sha = hash('sha256', $png);
        $media = [
            [
                'relative_path' => 'media/media/image1.png',
                'absolute_path' => $first,
                'mime' => 'image/png',
                'size' => strlen($png),
                'sha256' => $sha,
            ],
            [
                'relative_path' => 'media/media/image2.png',
                'absolute_path' => $second,
                'mime' => 'image/png',
                'size' => strlen($png),
                'sha256' => $sha,
            ],
        ];

        $result = rewriteDocumentationImportMedia(
            "![First](media/media/image1.png)\n\n![Second](media/media/image2.png)\n",
            $media,
            'docs/guides',
            'duplicate-images'
        );

        $this->assertTrue($result['ok']);
        $this->assertCount(1, $result['files']);
        $this->assertSame(
            2,
            substr_count($result['markdown'], '](media/duplicate-images-' . substr($sha, 0, 12) . '.png)')
        );
    }

    public function testCommitImportUploadsMediaThenCreatesMarkdownAndCountsBothWrites(): void
    {
        $png = $this->minimalPng();
        $import = $this->makeCompletedImport(
            "# Imported Guide\n\n![Process](media/media/image1.png)\n",
            ['media/media/image1.png' => $png],
            'IDIR\\TEST001'
        );
        $this->installHook([
            // Preflight media collision.
            ['status' => 404, 'body' => ['message' => 'Not Found']],
            // Preflight page collision before any file is committed.
            ['status' => 404, 'body' => ['message' => 'Not Found']],
            // Media write.
            ['status' => 201, 'body' => [
                'content' => ['sha' => 'media-sha', 'html_url' => ''],
                'commit' => ['sha' => 'media-commit', 'html_url' => ''],
            ]],
            // Markdown write.
            ['status' => 201, 'body' => [
                'content' => ['sha' => 'doc-sha', 'html_url' => ''],
                'commit' => ['sha' => 'doc-commit', 'html_url' => ''],
            ]],
        ]);

        $result = commitDocumentationImport(
            $this->db,
            $import['id'],
            'docs/guides',
            'imported-guide.md',
            'Imported Guide',
            [
                'idir' => 'IDIR\\TEST001',
                'displayName' => 'Test Admin',
                'role_level' => 1,
            ],
            $this->workRoot
        );

        $this->assertTrue($result['ok']);
        $this->assertSame('docs/guides/imported-guide.md', $result['path']);
        $this->assertCount(4, $this->capturedRequests);
        $this->assertSame('PUT', $this->capturedRequests[2]['method']);
        $this->assertStringContainsString('/docs/guides/media/imported-guide-', $this->capturedRequests[2]['url']);
        $this->assertSame('PUT', $this->capturedRequests[3]['method']);
        $this->assertStringContainsString('/docs/guides/imported-guide.md', $this->capturedRequests[3]['url']);

        $row = $this->db->query(
            "SELECT content, sha FROM github_docs WHERE path = 'docs/guides/imported-guide.md'"
        )->fetch();
        $this->assertNotFalse($row);
        $this->assertStringContainsString('](media/imported-guide-', $row['content']);
        $this->assertSame('doc-sha', $row['sha']);

        $usage = checkDocumentationRateLimit($this->db, 'IDIR\\TEST001');
        $this->assertSame(2, $usage['used']);
        $this->assertDirectoryDoesNotExist($this->workRoot . DIRECTORY_SEPARATOR . $import['id']);
    }

    public function testCreateImportCapturesRoundTripMarker(): void
    {
        $docx = $this->makeMarkedDocx('docs/guides/exporting.md');
        $runner = function (array $command, int $timeout): array {
            file_put_contents($this->commandOption($command, '--output='), "# Exporting Guide\n\nBody.\n");
            return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        };

        $result = createDocumentationImport(
            $this->uploadFor($docx, 'Exporting Guide.docx'),
            'IDIR\\TEST001',
            $this->workRoot,
            'E:/LSAppTools/pandoc/pandoc.exe',
            $runner
        );

        $this->assertTrue($result['ok'], $result['message'] ?? '');
        $this->assertSame('docs/guides/exporting.md', $result['source_path']);

        $loaded = loadDocumentationImport($result['id'], 'IDIR\\TEST001', $this->workRoot);
        $this->assertSame('docs/guides/exporting.md', $loaded['source_path']);
    }

    public function testCreateImportWithoutMarkerHasNullSourcePath(): void
    {
        $docx = $this->makeDocx();
        $runner = function (array $command, int $timeout): array {
            file_put_contents($this->commandOption($command, '--output='), "# Guide\n\nBody.\n");
            return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        };

        $result = createDocumentationImport(
            $this->uploadFor($docx, 'Plain.docx'),
            'IDIR\\TEST001',
            $this->workRoot,
            'E:/LSAppTools/pandoc/pandoc.exe',
            $runner
        );

        $this->assertTrue($result['ok'], $result['message'] ?? '');
        $this->assertNull($result['source_path']);
    }

    public function testCommitUpdatesExistingPageInPlaceWhenGivenAnUpdatePath(): void
    {
        $import = $this->makeCompletedImport("# Exporting Guide\n\nEdited in Word.\n", [], 'IDIR\\TEST001');
        $this->installHook([
            // Page existence GET → the live page and its sha.
            ['status' => 200, 'body' => ['content' => base64_encode('# old'), 'sha' => 'OLDSHA']],
            // Page PUT (update) → new sha.
            ['status' => 200, 'body' => [
                'content' => ['sha' => 'NEWSHA', 'html_url' => ''],
                'commit' => ['sha' => 'COMMIT1', 'html_url' => ''],
            ]],
        ]);

        $result = commitDocumentationImport(
            $this->db,
            $import['id'],
            '',
            '',
            'Exporting Guide',
            ['idir' => 'IDIR\\TEST001', 'displayName' => 'Tester', 'role_level' => 1],
            $this->workRoot,
            'docs/guides/exporting.md'
        );

        $this->assertTrue($result['ok'], $result['message'] ?? '');
        $this->assertSame('update', $result['mode']);
        $this->assertSame('docs/guides/exporting.md', $result['path']);
        $this->assertCount(2, $this->capturedRequests);

        // The PUT carried the existing sha (update, not create) and an "update" message.
        $put = $this->capturedRequests[1];
        $this->assertSame('PUT', $put['method']);
        $putBody = json_decode((string)$put['body'], true);
        $this->assertSame('OLDSHA', $putBody['sha'] ?? null);
        $this->assertStringContainsString(
            'docs: update docs/guides/exporting.md',
            (string)($putBody['message'] ?? '')
        );

        $row = $this->db->query(
            "SELECT content, sha FROM github_docs WHERE path = 'docs/guides/exporting.md'"
        )->fetch();
        $this->assertNotFalse($row);
        $this->assertStringContainsString('Edited in Word.', $row['content']);
        $this->assertSame('NEWSHA', $row['sha']);
    }

    public function testCommitReportsMissingTargetWhenUpdatePageIsGone(): void
    {
        $import = $this->makeCompletedImport("# Guide\n", [], 'IDIR\\TEST001');
        $this->installHook([
            ['status' => 404, 'body' => ['message' => 'Not Found']],
        ]);

        $result = commitDocumentationImport(
            $this->db,
            $import['id'],
            '',
            '',
            'Guide',
            ['idir' => 'IDIR\\TEST001', 'displayName' => 'Tester', 'role_level' => 1],
            $this->workRoot,
            'docs/guides/gone.md'
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('update_target_missing', $result['error']);
    }

    public function testUpdateSkipsMediaThatAlreadyExists(): void
    {
        $png = $this->minimalPng();
        $import = $this->makeCompletedImport(
            "# Exporting Guide\n\n![Process](media/media/image1.png)\n",
            ['media/media/image1.png' => $png],
            'IDIR\\TEST001'
        );
        $this->installHook([
            // Media GET → already exists (same content-hash name) → skipped, not re-uploaded.
            ['status' => 200, 'body' => ['content' => base64_encode($png), 'sha' => 'MEDIASHA']],
            // Page GET → exists.
            ['status' => 200, 'body' => ['content' => base64_encode('# old'), 'sha' => 'OLDSHA']],
            // Page PUT → ok.
            ['status' => 200, 'body' => [
                'content' => ['sha' => 'NEWSHA', 'html_url' => ''],
                'commit' => ['sha' => 'C', 'html_url' => ''],
            ]],
        ]);

        $result = commitDocumentationImport(
            $this->db,
            $import['id'],
            '',
            '',
            'Exporting Guide',
            ['idir' => 'IDIR\\TEST001', 'displayName' => 'Tester', 'role_level' => 1],
            $this->workRoot,
            'docs/guides/exporting.md'
        );

        $this->assertTrue($result['ok'], $result['message'] ?? '');
        $this->assertSame('update', $result['mode']);
        $this->assertSame([], $result['media_paths']);
        // media GET, page GET, page PUT — no media PUT.
        $this->assertCount(3, $this->capturedRequests);
        $this->assertSame('PUT', $this->capturedRequests[2]['method']);
        $this->assertStringContainsString('/docs/guides/exporting.md', $this->capturedRequests[2]['url']);
    }

    public function testConvertsHtmlToMarkdown(): void
    {
        $captured = [];
        $runner = function (array $command, int $timeout) use (&$captured): array {
            if (in_array('--version', $command, true)) {
                return ['code' => 0, 'stdout' => "pandoc 3.10.1\n", 'stderr' => '', 'timed_out' => false];
            }
            $captured = $command;
            return ['code' => 0, 'stdout' => "## Heading\n\nSome **bold** text.\n", 'stderr' => '', 'timed_out' => false];
        };

        $result = convertDocumentationHtmlToMarkdown(
            '<h2>Heading</h2><p>Some <b>bold</b> text.</p>',
            $runner,
            'pandoc'
        );

        $this->assertTrue($result['ok'], $result['message'] ?? '');
        $this->assertStringContainsString('## Heading', $result['markdown']);
        $this->assertContains('--from=html', $captured);
        $this->assertContains('--to=gfm-raw_html', $captured);
        $this->assertContains('--sandbox', $captured);
    }

    public function testSanitizePastedHtmlUnwrapsLayoutAndStripsAttributes(): void
    {
        $html = '<div class="metric"><span class="value">84</span> <span>Rows</span></div>';
        $out = documentationSanitizePastedHtml($html);

        $this->assertStringNotContainsString('<div', $out);
        $this->assertStringNotContainsString('<span', $out);
        $this->assertStringNotContainsString('class=', $out);
        $this->assertStringContainsString('84', $out);
        $this->assertStringContainsString('Rows', $out);
    }

    public function testSanitizePastedHtmlKeepsTablesAndLinksButDropsPresentation(): void
    {
        $html = '<table class="score-table"><colgroup><col style="width:33%"/></colgroup>'
            . '<tr><th>Area</th></tr>'
            . '<tr><td><div class="bar"><span style="width:90%"></span></div>Deep</td></tr></table>'
            . '<a href="https://x.test" class="link">go</a>';
        $out = documentationSanitizePastedHtml($html);

        $this->assertStringContainsString('<table>', $out);
        $this->assertStringContainsString('<th>Area</th>', $out);
        $this->assertStringContainsString('Deep', $out);
        $this->assertStringNotContainsString('colgroup', $out);
        $this->assertStringNotContainsString('class=', $out);
        $this->assertStringNotContainsString('style=', $out);
        $this->assertStringContainsString('href="https://x.test"', $out);
    }

    public function testSanitizePastedHtmlRemovesScriptsAndUnsafeUrls(): void
    {
        $html = '<p>hi</p><script>alert(1)</script>'
            . '<a href="javascript:alert(1)">x</a>'
            . '<img src="vbscript:foo" alt="bad">';
        $out = documentationSanitizePastedHtml($html);

        $this->assertStringNotContainsString('<script', $out);
        $this->assertStringNotContainsString('alert(1)', $out);
        $this->assertStringNotContainsString('javascript:', $out);
        $this->assertStringNotContainsString('vbscript:', $out);
        $this->assertStringContainsString('hi', $out);
    }

    public function testConvertsEmptyHtmlToEmptyMarkdownWithoutRunningPandoc(): void
    {
        $called = false;
        $runner = function (array $command, int $timeout) use (&$called): array {
            $called = true;
            return ['code' => 0, 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        };

        $result = convertDocumentationHtmlToMarkdown('   ', $runner, 'pandoc');

        $this->assertTrue($result['ok']);
        $this->assertSame('', $result['markdown']);
        $this->assertFalse($called, 'Empty HTML should not invoke Pandoc.');
    }

    public function testRejectsOversizeHtmlPaste(): void
    {
        $runner = static fn (array $c, int $t): array =>
            ['code' => 0, 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        $big = str_repeat('a', DOCUMENTATION_HTML_PASTE_MAX_BYTES + 1);

        $result = convertDocumentationHtmlToMarkdown($big, $runner, 'pandoc');

        $this->assertFalse($result['ok']);
        $this->assertSame('too_large', $result['error']);
    }

    public function testHtmlConversionReportsPandocUnavailable(): void
    {
        $runner = static fn (array $c, int $t): array =>
            ['code' => -1, 'stdout' => '', 'stderr' => 'no pandoc', 'timed_out' => false];

        $result = convertDocumentationHtmlToMarkdown('<p>hi</p>', $runner, 'pandoc');

        $this->assertFalse($result['ok']);
        $this->assertSame('pandoc_unavailable', $result['error']);
    }

    private function makeMarkedDocx(string $docPath): string
    {
        $path = $this->workRoot . DIRECTORY_SEPARATOR . bin2hex(random_bytes(5)) . '.docx';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString(
            '[Content_Types].xml',
            '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" '
            . 'ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>'
        );
        $zip->addFromString(
            '_rels/.rels',
            '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" '
            . 'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" '
            . 'Target="word/document.xml"/>'
            . '</Relationships>'
        );
        $zip->addFromString(
            'word/document.xml',
            '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body><w:p><w:r><w:t>Guide</w:t></w:r></w:p></w:body></w:document>'
        );
        $zip->close();
        $this->assertTrue(documentationExportInjectPathMarker($path, $docPath));
        return $path;
    }

    /**
     * @param array<int, array{status:int,body:array|string|null}> $responses
     */
    private function installHook(array $responses): void
    {
        $i = 0;
        $captured = &$this->capturedRequests;
        $GLOBALS['__github_http_hook'] = function (
            string $method,
            string $url,
            array $headers,
            ?string $body
        ) use (
            &$i,
            $responses,
            &$captured
        ): array {
            $captured[] = ['method' => $method, 'url' => $url, 'body' => $body];
            $response = $responses[$i] ?? end($responses);
            $i++;
            $responseBody = $response['body'];
            if (is_array($responseBody)) {
                $responseBody = json_encode($responseBody);
            }
            return [
                'status' => $response['status'],
                'body' => $responseBody ?? '',
                'curl_errno' => 0,
            ];
        };
    }

    private function makeDocx(): string
    {
        $path = $this->workRoot . DIRECTORY_SEPARATOR . bin2hex(random_bytes(5)) . '.docx';
        $zip = new ZipArchive();
        $opened = $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $this->assertTrue($opened);
        $zip->addFromString(
            '[Content_Types].xml',
            '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Override PartName="/word/document.xml" '
            . 'ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>'
        );
        $zip->addFromString(
            'word/document.xml',
            '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body><w:p><w:r><w:t>Guide</w:t></w:r></w:p></w:body></w:document>'
        );
        $zip->close();
        return $path;
    }

    /**
     * @return array{name:string,type:string,tmp_name:string,error:int,size:int}
     */
    private function uploadFor(string $path, string $name): array
    {
        return [
            'name' => $name,
            'type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'tmp_name' => $path,
            'error' => UPLOAD_ERR_OK,
            'size' => (int)filesize($path),
        ];
    }

    /**
     * @param array<string,string> $mediaFiles
     * @return array{id:string,directory:string}
     */
    private function makeCompletedImport(string $markdown, array $mediaFiles, string $owner): array
    {
        $id = bin2hex(random_bytes(16));
        $directory = $this->workRoot . DIRECTORY_SEPARATOR . $id;
        mkdir($directory . DIRECTORY_SEPARATOR . 'media', 0777, true);
        file_put_contents($directory . DIRECTORY_SEPARATOR . 'output.md', $markdown);

        $media = [];
        foreach ($mediaFiles as $relative => $bytes) {
            $absolute = $directory . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $parent = dirname($absolute);
            if (!is_dir($parent)) {
                mkdir($parent, 0777, true);
            }
            file_put_contents($absolute, $bytes);
            $media[] = [
                'relative_path' => $relative,
                'mime' => 'image/png',
                'size' => strlen($bytes),
                'sha256' => hash('sha256', $bytes),
            ];
        }

        file_put_contents($directory . DIRECTORY_SEPARATOR . 'metadata.json', json_encode([
            'id' => $id,
            'owner' => $owner,
            'source_name' => 'Imported Guide.docx',
            'created_at' => time(),
            'title' => 'Imported Guide',
            'media' => $media,
        ], JSON_PRETTY_PRINT));

        return ['id' => $id, 'directory' => $directory];
    }

    /**
     * @param list<string> $command
     */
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
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
