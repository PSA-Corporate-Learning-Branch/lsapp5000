<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class PageFeedbackAttachmentTest extends TestCase
{
    private string $storageDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        if (!defined('STORAGE_DIR')) {
            $base = sys_get_temp_dir() . '/lsapp-attach-test/';
            if (!is_dir($base)) {
                mkdir($base, 0777, true);
            }
            define('STORAGE_DIR', $base);
        }
        $this->storageDir = rtrim(STORAGE_DIR, '/') . '/';
        if (!is_dir($this->storageDir)) {
            mkdir($this->storageDir, 0777, true);
        }

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/page_feedback_service.php';
        require_once __DIR__ . '/../../includes/page_feedback_attachment_service.php';
    }

    protected function tearDown(): void
    {
        $threadDir = $this->storageDir . 'page_feedback';
        if (is_dir($threadDir)) {
            $this->rrmdir($threadDir);
        }
        parent::tearDown();
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->rrmdir($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function makeThread(): array
    {
        return createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'Dashboard issue',
            'priority' => 'normal',
        ], 'TEST001');
    }

    private static function minimalContent(string $mime): string
    {
        return match ($mime) {
            'image/png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwADhQGAWjR9awAAAABJRU5ErkJggg=='),
            'image/jpeg' => "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00",
            'image/gif' => "GIF89a\x01\x00\x01\x00\x80\x00\x00\xFF\xFF\xFF\x00\x00\x00!\xF9\x04\x00\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;",
            'image/webp' => "RIFF\x24\x00\x00\x00WEBPVP8 \x18\x00\x00\x000\x01\x00\x9D\x01\x2A\x01\x00\x01\x00\x01\x40\x25\xA4\x00\x03\x70\x00\xFE\xFB\x94\x00\x00",
            'application/pdf' => "%PDF-1.0\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n%%EOF",
            default => 'arbitrary content',
        };
    }

    private function fakeUpload(string $name, ?string $content, string $mime): array
    {
        $content ??= self::minimalContent($mime);
        $tmp = tempnam(sys_get_temp_dir(), 'pf-upload-');
        file_put_contents($tmp, $content);
        return [
            'name' => $name,
            'type' => $mime,
            'tmp_name' => $tmp,
            'error' => UPLOAD_ERR_OK,
            'size' => strlen($content),
        ];
    }

    public function testAttachPersistsMetadataAndStoresFile(): void
    {
        $thread = $this->makeThread();
        $bytes = self::minimalContent('image/png');
        $upload = $this->fakeUpload('screenshot.png', $bytes, 'image/png');

        $attachment = attachPageFeedbackFile($this->db, (int)$thread['id'], $upload, 'TEST002');

        $this->assertSame((int)$thread['id'], (int)$attachment['thread_id']);
        $this->assertSame('screenshot.png', $attachment['filename']);
        $this->assertSame('image/png', $attachment['mime_type']);
        $this->assertSame(strlen($bytes), (int)$attachment['size_bytes']);
        $this->assertSame(hash('sha256', $bytes), $attachment['sha256']);
        $this->assertFileExists($this->storageDir . $attachment['storage_path']);
        $this->assertSame($bytes, file_get_contents($this->storageDir . $attachment['storage_path']));
    }

    public function testAttachStoresFilesUnderThreadFolder(): void
    {
        $thread = $this->makeThread();
        $upload = $this->fakeUpload('shot.png', null, 'image/png');

        $attachment = attachPageFeedbackFile($this->db, (int)$thread['id'], $upload, 'TEST002');

        $this->assertStringStartsWith('page_feedback/' . (int)$thread['id'] . '/', $attachment['storage_path']);
        $this->assertStringContainsString($attachment['sha256'], $attachment['storage_path']);
    }

    public function testAttachRejectsDisallowedMime(): void
    {
        $thread = $this->makeThread();
        $upload = $this->fakeUpload('virus.exe', "MZ\x90\x00", 'application/x-msdownload');

        $this->expectException(\InvalidArgumentException::class);
        attachPageFeedbackFile($this->db, (int)$thread['id'], $upload, 'TEST002');
    }

    public function testAttachRejectsContentMismatchingClaimedMime(): void
    {
        $thread = $this->makeThread();
        $upload = $this->fakeUpload('fake.png', 'this is plain text not a PNG', 'image/png');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not allowed');
        attachPageFeedbackFile($this->db, (int)$thread['id'], $upload, 'TEST002');
    }

    public function testAttachRejectsOversizedFile(): void
    {
        $thread = $this->makeThread();
        $upload = $this->fakeUpload('huge.png', null, 'image/png');
        $upload['size'] = pageFeedbackAttachmentMaxBytes() + 1;

        $this->expectException(\InvalidArgumentException::class);
        attachPageFeedbackFile($this->db, (int)$thread['id'], $upload, 'TEST002');
    }

    public function testAttachRejectsUploadError(): void
    {
        $thread = $this->makeThread();
        $upload = $this->fakeUpload('shot.png', null, 'image/png');
        $upload['error'] = UPLOAD_ERR_PARTIAL;

        $this->expectException(\InvalidArgumentException::class);
        attachPageFeedbackFile($this->db, (int)$thread['id'], $upload, 'TEST002');
    }

    public function testAttachRejectsMissingThread(): void
    {
        $upload = $this->fakeUpload('shot.png', null, 'image/png');
        $this->expectException(\InvalidArgumentException::class);
        attachPageFeedbackFile($this->db, 999999, $upload, 'TEST002');
    }

    public function testListAttachmentsReturnsRowsForThread(): void
    {
        $thread = $this->makeThread();
        attachPageFeedbackFile($this->db, (int)$thread['id'], $this->fakeUpload('a.png', null, 'image/png'), 'TEST002');
        attachPageFeedbackFile($this->db, (int)$thread['id'], $this->fakeUpload('b.png', null, 'image/jpeg'), 'TEST002');

        $rows = listPageFeedbackAttachments($this->db, (int)$thread['id']);

        $this->assertCount(2, $rows);
        $this->assertSame(['a.png', 'b.png'], array_column($rows, 'filename'));
    }

    public function testGetAttachmentReturnsNullWhenMissing(): void
    {
        $this->assertNull(getPageFeedbackAttachment($this->db, 999999));
    }

    public function testSafeFilenameStripsPathTraversalAndSpecialChars(): void
    {
        $this->assertSame('passwd', pageFeedbackAttachmentSafeFilename('../../etc/passwd'));
        $this->assertSame('budget_2026.pdf', pageFeedbackAttachmentSafeFilename('budget 2026.pdf'));
        // basename() removes the path, then dangerous chars get coalesced to underscores.
        $this->assertSame('h_llo_rm_-rf', pageFeedbackAttachmentSafeFilename('héllo;rm -rf'));
        $this->assertSame('attachment', pageFeedbackAttachmentSafeFilename(''));
        $this->assertSame('attachment', pageFeedbackAttachmentSafeFilename('...'));
    }

    public function testDeleteAttachmentRemovesRowAndFile(): void
    {
        $thread = $this->makeThread();
        $attachment = attachPageFeedbackFile($this->db, (int)$thread['id'], $this->fakeUpload('a.png', null, 'image/png'), 'TEST002');
        $absolute = $this->storageDir . $attachment['storage_path'];
        $this->assertFileExists($absolute);

        $deleted = deletePageFeedbackAttachment($this->db, (int)$attachment['id']);

        $this->assertTrue($deleted);
        $this->assertFileDoesNotExist($absolute);
        $this->assertNull(getPageFeedbackAttachment($this->db, (int)$attachment['id']));
    }
}
