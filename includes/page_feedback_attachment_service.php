<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/page_feedback_service.php';

/**
 * Maximum allowed attachment size in bytes (10 MB).
 */
function pageFeedbackAttachmentMaxBytes(): int
{
    return 10 * 1024 * 1024;
}

/**
 * Allowed MIME types for page feedback attachments.
 *
 * @return list<string>
 */
function pageFeedbackAttachmentAllowedMimes(): array
{
    return [
        'image/png',
        'image/jpeg',
        'image/gif',
        'image/webp',
        'application/pdf',
    ];
}

/**
 * Validate, store, and persist a page feedback attachment.
 *
 * Files land under STORAGE_DIR/page_feedback/<thread_id>/<sha256>-<safe-name>
 * with the database holding the relative path so STORAGE_DIR can move.
 */
function attachPageFeedbackFile(PDO $db, int $threadId, array $file, string $userId, ?int $commentId = null): array
{
    $thread = getPageFeedbackThread($db, $threadId);
    if ($thread === null) {
        throw new InvalidArgumentException('Feedback thread not found.');
    }

    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('File upload failed (code ' . $error . ').');
    }

    $tmpName = (string)($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_readable($tmpName)) {
        throw new InvalidArgumentException('Uploaded file is not readable.');
    }

    $reportedSize = (int)($file['size'] ?? 0);
    if ($reportedSize <= 0) {
        throw new InvalidArgumentException('Uploaded file is empty.');
    }
    if ($reportedSize > pageFeedbackAttachmentMaxBytes()) {
        throw new InvalidArgumentException(
            'File exceeds the maximum size of ' . pageFeedbackAttachmentMaxBytes() . ' bytes.'
        );
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = strtolower(trim((string)$finfo->file($tmpName)));
    if (!in_array($mime, pageFeedbackAttachmentAllowedMimes(), true)) {
        throw new InvalidArgumentException('File type "' . $mime . '" is not allowed.');
    }

    $sha = hash_file('sha256', $tmpName);
    if (!is_string($sha) || $sha === '') {
        throw new InvalidArgumentException('Could not hash uploaded file.');
    }

    $filename = pageFeedbackAttachmentSafeFilename((string)($file['name'] ?? 'attachment'));
    $relativeDir = 'page_feedback/' . $threadId;
    $relativePath = $relativeDir . '/' . $sha . '-' . $filename;
    $absoluteDir = rtrim(STORAGE_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relativeDir;
    $absolutePath = rtrim(STORAGE_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relativePath;

    if (!is_dir($absoluteDir) && !mkdir($absoluteDir, 0755, true) && !is_dir($absoluteDir)) {
        throw new RuntimeException('Failed to create attachment directory.');
    }

    if (!file_exists($absolutePath)) {
        if (!@move_uploaded_file($tmpName, $absolutePath)) {
            // Tests use plain temp files; copy as a fallback.
            if (!@copy($tmpName, $absolutePath)) {
                throw new RuntimeException('Failed to store uploaded file.');
            }
            @unlink($tmpName);
        }
    }
    $actualSize = (int)filesize($absolutePath);

    $stmt = $db->prepare("
        INSERT INTO page_feedback_attachments (
            thread_id, comment_id, filename, mime_type, size_bytes,
            storage_path, sha256, created_by, created_at
        ) VALUES (
            :thread_id, :comment_id, :filename, :mime_type, :size_bytes,
            :storage_path, :sha256, :created_by, :created_at
        )
    ");
    $stmt->execute([
        ':thread_id' => $threadId,
        ':comment_id' => $commentId,
        ':filename' => $filename,
        ':mime_type' => $mime,
        ':size_bytes' => $actualSize,
        ':storage_path' => $relativePath,
        ':sha256' => $sha,
        ':created_by' => $userId,
        ':created_at' => date('Y-m-d H:i:s'),
    ]);

    return getPageFeedbackAttachment($db, (int)$db->lastInsertId()) ?? [];
}

/**
 * Sanitize a user-supplied filename for safe disk storage. Strips path
 * components and any character outside [A-Za-z0-9._-]. Always returns a
 * non-empty string.
 */
function pageFeedbackAttachmentSafeFilename(string $name): string
{
    $name = basename($name);
    $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?? 'attachment';
    $name = trim($name, '._');
    if ($name === '' || $name === false) {
        $name = 'attachment';
    }
    if (strlen($name) > 120) {
        $name = substr($name, -120);
    }
    return $name;
}

/**
 * @return array<int, array<string, mixed>>
 */
function listPageFeedbackAttachments(PDO $db, int $threadId): array
{
    $stmt = $db->prepare("
        SELECT *
        FROM page_feedback_attachments
        WHERE thread_id = :thread_id
        ORDER BY created_at ASC, id ASC
    ");
    $stmt->execute([':thread_id' => $threadId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getPageFeedbackAttachment(PDO $db, int $attachmentId): ?array
{
    $stmt = $db->prepare("SELECT * FROM page_feedback_attachments WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $attachmentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function deletePageFeedbackAttachment(PDO $db, int $attachmentId): bool
{
    $attachment = getPageFeedbackAttachment($db, $attachmentId);
    if ($attachment === null) {
        return false;
    }

    $absolute = rtrim(STORAGE_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $attachment['storage_path'];
    if (file_exists($absolute)) {
        @unlink($absolute);
    }

    $stmt = $db->prepare("DELETE FROM page_feedback_attachments WHERE id = :id");
    $stmt->execute([':id' => $attachmentId]);
    return $stmt->rowCount() > 0;
}
