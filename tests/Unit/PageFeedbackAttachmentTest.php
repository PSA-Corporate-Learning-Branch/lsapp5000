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

    private function fakeUpload(string $name, string $content, string $mime): array
    {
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
        $bytes = "fake-png-bytes\nfor testing";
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
        $upload = $this->fakeUpload('shot.png', 'data', 'image/png');

        $attachment = attachPageFeedbackFile($this->db, (int)$thread['id'], $upload, 'TEST002');

        $this->assertStringStartsWith('page_feedback/' . (int)$thread['id'] . '/', $attachment['storage_path']);
        $this->assertStringContainsString($attachment['sha256'], $attachment['storage_path']);
    }

    public function testAttachRejectsDisallowedMime(): void
    {
        $thread = $this->makeThread();
        $upload = $this->fakeUpload('virus.exe', 'MZ...', 'application/x-msdownload');

        $this->expectException(\InvalidArgumentException::class);
        attachPageFeedbackFile($this->db, (int)$thread['id'], $upload, 'TEST002');
    }

    public function testAttachRejectsOversizedFile(): void
    {
        $thread = $this->makeThread();
        $upload = $this->fakeUpload('huge.png', str_repeat('x', 16), 'image/png');
        $upload['size'] = pageFeedbackAttachmentMaxBytes() + 1;

        $this->expectException(\InvalidArgumentException::class);
        attachPageFeedbackFile($this->db, (int)$thread['id'], $upload, 'TEST002');
    }

    public function testAttachRejectsUploadError(): void
    {
        $thread = $this->makeThread();
        $upload = $this->fakeUpload('shot.png', 'data', 'image/png');
        $upload['error'] = UPLOAD_ERR_PARTIAL;

        $this->expectException(\InvalidArgumentException::class);
        attachPageFeedbackFile($this->db, (int)$thread['id'], $upload, 'TEST002');
    }

    public function testAttachRejectsMissingThread(): void
    {
        $upload = $this->fakeUpload('shot.png', 'data', 'image/png');
        $this->expectException(\InvalidArgumentException::class);
        attachPageFeedbackFile($this->db, 999999, $upload, 'TEST002');
    }

    public function testListAttachmentsReturnsRowsForThread(): void
    {
        $thread = $this->makeThread();
        attachPageFeedbackFile($this->db, (int)$thread['id'], $this->fakeUpload('a.png', 'A', 'image/png'), 'TEST002');
        attachPageFeedbackFile($this->db, (int)$thread['id'], $this->fakeUpload('b.png', 'BB', 'image/png'), 'TEST002');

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
        $attachment = attachPageFeedbackFile($this->db, (int)$thread['id'], $this->fakeUpload('a.png', 'A', 'image/png'), 'TEST002');
        $absolute = $this->storageDir . $attachment['storage_path'];
        $this->assertFileExists($absolute);

        $deleted = deletePageFeedbackAttachment($this->db, (int)$attachment['id']);

        $this->assertTrue($deleted);
        $this->assertFileDoesNotExist($absolute);
        $this->assertNull(getPageFeedbackAttachment($this->db, (int)$attachment['id']));
    }
}
