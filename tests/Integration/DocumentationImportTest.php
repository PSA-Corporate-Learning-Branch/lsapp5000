<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use ZipArchive;

class DocumentationImportTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    private string $storageRoot;
    private string $fakePandoc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
             VALUES ('docs/guides/existing.md', 'existing.md', 'docs/guides',
                     'Existing', '# Existing', 'sha', 10, '2026-07-24 09:00:00')"
        );
        $this->db->exec("INSERT INTO app_settings (key, value) VALUES ('documentation_write_mode', 'direct-to-main')");
        $this->db->exec("INSERT INTO app_settings (key, value) VALUES ('documentation_write_repo', 'lsapp5000')");
        $this->db->exec("INSERT INTO app_settings (key, value) VALUES ('documentation_write_rate_limit_per_hour', '30')");
        $this->db->exec(
            "INSERT INTO people (IDIR, Role, Name, Email, Status, Super, role_level)
             VALUES ('TEST004', 'Admin', 'Other Admin', 'test4@example.com', 'Active', '0', 1)"
        );

        $this->storageRoot = __DIR__ . '/../tmp/doc-import-storage-' . bin2hex(random_bytes(6));
        mkdir($this->storageRoot, 0777, true);
        $this->fakePandoc = $this->makeFakePandoc();
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->storageRoot);
        if (is_file($this->fakePandoc)) {
            unlink($this->fakePandoc);
        }
        parent::tearDown();
    }

    public function testNonAdminCannotOpenWordImport(): void
    {
        $response = $this->requestPage(
            'documentation/upload.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            [],
            $this->environment()
        );

        $this->assertSame(403, $response['status']);
    }

    public function testAdminSeesHealthyUploadForm(): void
    {
        $response = $this->requestPage(
            'documentation/upload.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            [],
            $this->environment()
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Import a Word document', $response['body']);
        $this->assertStringContainsString('Pandoc 3.10.1 is ready', $response['body']);
        // The Word-import page carries the shared docs sidebar (#370), with its
        // "Import Word" menu item highlighted as the current page.
        $this->assertStringContainsString('id="docsSidebar"', $response['body']);
        $this->assertStringContainsString('upload.php" class="list-group-item list-group-item-action active"', $response['body']);
        $this->assertStringContainsString('enctype="multipart/form-data"', $response['body']);
        $this->assertStringContainsString('accept=".docx"', $response['body']);
    }

    public function testUpdateFromWordLandingTargetsTheChosenPage(): void
    {
        $response = $this->requestPage(
            'documentation/upload.php',
            ['update' => 'docs/guides/existing.md'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            [],
            $this->environment()
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Updating', $response['body']);
        $this->assertStringContainsString('docs/guides/existing.md', $response['body']);
        // The target rides through the convert POST so the preview can offer "update".
        $this->assertStringContainsString('name="update_target"', $response['body']);
    }

    public function testWordImportLandingAdvertisesRoundTrip(): void
    {
        $response = $this->requestPage(
            'documentation/upload.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            [],
            $this->environment()
        );

        $this->assertPageRenders($response);
        // Discoverability: plain import hints that exported files can update in place.
        $this->assertStringContainsString('update that page in place', $response['body']);
    }

    public function testUpdateFromWordIgnoresUnknownTarget(): void
    {
        $response = $this->requestPage(
            'documentation/upload.php',
            ['update' => 'docs/guides/nope.md'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            [],
            $this->environment()
        );

        $this->assertPageRenders($response);
        // Unknown target is ignored — no hidden field, falls back to the generic hint.
        $this->assertStringNotContainsString('name="update_target"', $response['body']);
        $this->assertStringContainsString('update that page in place', $response['body']);
    }

    public function testMissingPandocDisablesConversionForm(): void
    {
        $environment = $this->environment();
        $environment['PANDOC_BINARY_PATH'] = $this->storageRoot . '/missing-pandoc';

        $response = $this->requestPage(
            'documentation/upload.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            [],
            $environment
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Pandoc is unavailable', $response['body']);
        $this->assertMatchesRegularExpression('/type="submit"[^>]*disabled/', $response['body']);
    }

    public function testValidDocxConversionRendersMarkdownAndMediaPreview(): void
    {
        $docx = $this->makeDocx();
        $response = $this->convertUpload($docx);

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Review converted document', $response['body']);
        $this->assertStringContainsString('Imported from Word', $response['body']);
        $this->assertStringContainsString('Process map', $response['body']);
        $this->assertStringContainsString('documentation/import-media.php', $response['body']);
        $this->assertStringContainsString('1 extracted image', $response['body']);
        $this->assertMatchesRegularExpression(
            '/name="import_id" value="[a-f0-9]{32}"/',
            $response['body']
        );
        // The commit form offers the type dropdown (folder derived from type, #367).
        $this->assertStringContainsString('name="type"', $response['body']);
        $this->assertStringContainsString('value="guides"', $response['body']);
    }

    public function testPreviewMediaEndpointServesOnlyOwnersImage(): void
    {
        $docx = $this->makeDocx();
        $preview = $this->convertUpload($docx);
        $id = $this->extractImportId($preview['body']);

        $ownerResponse = $this->requestPage(
            'documentation/import-media.php',
            ['id' => $id, 'file' => 'media/media/image1.png'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            [],
            $this->environment()
        );
        $otherResponse = $this->requestPage(
            'documentation/import-media.php',
            ['id' => $id, 'file' => 'media/media/image1.png'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST004'],
            [],
            $this->environment()
        );

        $this->assertSame(200, $ownerResponse['status']);
        $this->assertStringStartsWith("\x89PNG", $ownerResponse['body']);
        $this->assertSame(404, $otherResponse['status']);
    }

    public function testConfirmCommitsImageAndMarkdownThenRedirectsToPage(): void
    {
        $docx = $this->makeDocx();
        $preview = $this->convertUpload($docx);
        $id = $this->extractImportId($preview['body']);
        $githubQueue = [
            ['status' => 404, 'body' => ['message' => 'Not Found']],
            ['status' => 404, 'body' => ['message' => 'Not Found']],
            ['status' => 201, 'body' => [
                'content' => ['sha' => 'media-sha', 'html_url' => ''],
                'commit' => ['sha' => 'media-commit', 'html_url' => ''],
            ]],
            ['status' => 201, 'body' => [
                'content' => ['sha' => 'doc-sha', 'html_url' => ''],
                'commit' => ['sha' => 'doc-commit', 'html_url' => ''],
            ]],
        ];
        $environment = $this->environment();
        $environment['LSAPP_TEST_GITHUB_QUEUE'] = base64_encode(json_encode($githubQueue));

        $response = $this->requestPage(
            'documentation/upload.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'commit',
                'import_id' => $id,
                'type' => 'guides',
                'filename' => 'word-import.md',
                'title' => 'Word Import',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            $environment
        );

        $this->assertSame(302, $response['status']);
        $this->assertSame('Word document imported.', $response['session']['_flash']['message'] ?? '');

        $row = $this->db->query(
            "SELECT title, content, sha FROM github_docs WHERE path = 'docs/guides/word-import.md'"
        )->fetch();
        $this->assertNotFalse($row);
        $this->assertSame('Word Import', $row['title']);
        $this->assertSame('doc-sha', $row['sha']);
        $this->assertStringContainsString('](media/word-import-', $row['content']);
    }

    public function testIndexOffersWordImportBesideNewPage(): void
    {
        $response = $this->requestPage(
            'documentation/index.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            [],
            $this->environment()
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('documentation/upload.php', $response['body']);
        $this->assertStringContainsString('Import Word', $response['body']);
    }

    public function testGithubSettingsReportsConfiguredPandocHealth(): void
    {
        $response = $this->requestPage(
            'settings/github.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            [],
            $this->environment()
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Word document imports', $response['body']);
        $this->assertStringContainsString('Pandoc 3.10.1 is ready', $response['body']);
        $this->assertStringContainsString(
            htmlspecialchars($this->fakePandoc, ENT_QUOTES),
            $response['body']
        );
    }

    public function testConvertHtmlEndpointRequiresAdmin(): void
    {
        $response = $this->requestPage(
            'documentation/convert-html.php',
            [],
            ['csrf_token' => 'valid-csrf', 'html' => '<p>hi</p>'],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf'],
            $this->environment(),
            'POST'
        );

        $this->assertSame(403, $response['status']);
    }

    public function testConvertHtmlEndpointReturnsMarkdown(): void
    {
        $response = $this->requestPage(
            'documentation/convert-html.php',
            [],
            ['csrf_token' => 'valid-csrf', 'html' => '<h2>Heading</h2><p>Some <b>bold</b>.</p>'],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            $this->environment(),
            'POST'
        );

        $this->assertSame(200, $response['status']);
        $data = json_decode($response['body'], true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('markdown', $data);
        $this->assertStringContainsString('## Converted heading', $data['markdown']);
    }

    /**
     * @return array<string,string>
     */
    private function environment(): array
    {
        return [
            'STORAGE_DIR' => $this->storageRoot,
            'PANDOC_BINARY_PATH' => $this->fakePandoc,
        ];
    }

    private function convertUpload(string $docx): array
    {
        return $this->requestPage(
            'documentation/upload.php',
            ['dir' => 'docs/guides'],
            [
                'csrf_token' => 'valid-csrf',
                'action' => 'convert',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            $this->environment(),
            'POST',
            null,
            [
                'docx_file' => [
                    'name' => 'Imported from Word.docx',
                    'type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'tmp_name' => $docx,
                    'error' => UPLOAD_ERR_OK,
                    'size' => filesize($docx),
                ],
            ]
        );
    }

    private function extractImportId(string $body): string
    {
        $matched = preg_match('/name="import_id" value="([a-f0-9]{32})"/', $body, $matches);
        $this->assertSame(1, $matched, 'Preview did not contain an import id.');
        return $matches[1];
    }

    private function makeDocx(): string
    {
        $path = $this->storageRoot . DIRECTORY_SEPARATOR . 'upload-' . bin2hex(random_bytes(5)) . '.docx';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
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
            . '<w:body><w:p><w:r><w:t>Imported from Word</w:t></w:r></w:p></w:body></w:document>'
        );
        $zip->close();
        return $path;
    }

    private function makeFakePandoc(): string
    {
        $path = __DIR__ . '/../tmp/fake-pandoc-' . bin2hex(random_bytes(6));
        $script = '#!' . PHP_BINARY . "\n" . <<<'PHP'
<?php
if (in_array('--version', $argv, true)) {
    echo "pandoc 3.10.1\nFeatures: +server +lua\n";
    exit(0);
}
if (in_array('--from=html', $argv, true)) {
    echo "## Converted heading\n\nConverted **paste** body.\n";
    exit(0);
}
$output = '';
$media = '';
foreach ($argv as $argument) {
    if (str_starts_with($argument, '--output=')) {
        $output = substr($argument, strlen('--output='));
    }
    if (str_starts_with($argument, '--extract-media=')) {
        $media = substr($argument, strlen('--extract-media='));
    }
}
if ($output === '' || $media === '') {
    fwrite(STDERR, "missing output arguments\n");
    exit(2);
}
mkdir($media . DIRECTORY_SEPARATOR . 'media', 0777, true);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwADhQGAWjR9awAAAABJRU5ErkJggg==');
file_put_contents($media . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'image1.png', $png);
// Pandoc rewrites image references using the --extract-media value exactly as
// it was given, so an absolute argument comes back as an absolute src (#434).
file_put_contents(
    $output,
    "# Imported from Word\n\n"
    . '<img src="' . $media . '/media/image1.png" style="width:2in" alt="Process map" />'
    . "\n\nConverted body.\n"
);
PHP;
        file_put_contents($path, $script);
        chmod($path, 0755);
        return $path;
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
