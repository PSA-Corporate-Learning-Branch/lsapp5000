<?php

/**
 * Course change-request attachments (#439, #440, #446).
 *
 * Uploads for change requests were handled inline in course-changes/controller.php
 * and course-changes/create.php, and the two disagreed: the wizard's step 6 moved
 * ANY file into a temp dir with no validation at all and listed it as accepted,
 * while the controller re-validated at final submit and threw — inside the open
 * transaction, so the whole request (description, links, comment) rolled back.
 * This file is the single source of truth for what may be attached, where it
 * lives, and how it is removed.
 *
 * Service functions return data or throw; they never redirect, exit, or echo —
 * callers own flash/redirect and timeline logging.
 */

/**
 * Per-file cap. Kept here so the wizard and the controller cannot drift.
 */
const CHANGE_FILE_MAX_BYTES = 10 * 1024 * 1024;

/**
 * Allowed extension => MIME types finfo may report for it.
 *
 * The MIME list is per-extension on purpose. A blanket allowlist would let a
 * .txt through on `application/zip`; scoping it means an OOXML container is only
 * acceptable when the extension already claimed to be one.
 *
 * The OLE compound-file entries (application/CDFV2*, application/x-ole-storage)
 * are not padding — libmagic reports those instead of the specific Office type
 * on several versions, including the one shipped with PHP on Windows. Sniffing
 * real files under lsapp-legacy gives application/vnd.ms-outlook for .msg here,
 * but that is one libmagic build; prod is another.
 *
 * @return array<string, list<string>>
 */
function changeFileAllowedTypes(): array
{
    $ole = ['application/CDFV2', 'application/CDFV2-corrupt', 'application/x-ole-storage'];

    return [
        'pdf'  => ['application/pdf'],
        'doc'  => array_merge(['application/msword'], $ole),
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls'  => array_merge(['application/vnd.ms-excel'], $ole),
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'ppt'  => array_merge(['application/vnd.ms-powerpoint'], $ole),
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
        'csv'  => ['text/csv', 'text/plain', 'application/csv'],
        'txt'  => ['text/plain'],
        // Uploaded HTML is never rendered by the app — download-file.php forces
        // it to download as an opaque octet-stream — so accepting it does not
        // create a stored-XSS surface. See changeFileForcesDownload().
        'html' => ['text/html', 'text/plain', 'text/xml', 'application/xml'],
        'htm'  => ['text/html', 'text/plain', 'text/xml', 'application/xml'],
        // Outlook messages. .msg is an OLE compound file; .eml is RFC822 text.
        'msg'  => array_merge(['application/vnd.ms-outlook'], $ole),
        'eml'  => ['message/rfc822', 'text/plain'],
        'png'  => ['image/png'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'gif'  => ['image/gif'],
    ];
}

/**
 * @return list<string>
 */
function changeFileAllowedExtensions(): array
{
    return array_keys(changeFileAllowedTypes());
}

/**
 * Human-readable hint for upload form help text. One source, so the UI cannot
 * promise something the validator rejects.
 */
function changeFileTypeHint(): string
{
    return 'Allowed: PDF, Word, Excel, PowerPoint, HTML, Outlook message (.msg/.eml), CSV, TXT, PNG, JPG, GIF. Max 10 MB per file.';
}

/**
 * Absolute path to the change-request upload directory, with a trailing separator.
 */
function changeFileUploadsDir(): string
{
    return UPLOADS_DIR . 'course-changes' . DIRECTORY_SEPARATOR;
}

/**
 * Validate one candidate upload. Throws InvalidArgumentException with a message
 * fit to show the user; returns the lowercased extension on success.
 *
 * Call this BEFORE opening a transaction — a rejection here must not be able to
 * roll back a user's unrelated edits.
 *
 * @param string $originalName Client-supplied filename (used for the extension only).
 * @param string $tmpPath      Readable path to the candidate bytes.
 * @param int    $size         Size in bytes.
 */
function assertChangeFileAcceptable(string $originalName, string $tmpPath, int $size): string
{
    $label = changeFileSafeName($originalName) ?: 'file';

    if ($size <= 0) {
        throw new InvalidArgumentException("\"$label\" is empty and was not attached.");
    }
    if ($size > CHANGE_FILE_MAX_BYTES) {
        throw new InvalidArgumentException(sprintf(
            '"%s" is %s, over the 10 MB limit.',
            $label,
            number_format($size / 1048576, 1) . ' MB'
        ));
    }

    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowed = changeFileAllowedTypes();
    if ($extension === '' || !array_key_exists($extension, $allowed)) {
        throw new InvalidArgumentException(
            "\"$label\" is not an accepted file type. " . changeFileTypeHint()
        );
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = $finfo ? (finfo_file($finfo, $tmpPath) ?: '') : '';
    if ($finfo) {
        finfo_close($finfo);
    }

    if (!in_array($mimeType, $allowed[$extension], true)) {
        throw new InvalidArgumentException(sprintf(
            '"%s" does not look like a %s file (its contents read as %s). It was not attached.',
            $label,
            strtoupper($extension),
            $mimeType !== '' ? $mimeType : 'an unknown type'
        ));
    }

    return $extension;
}

/**
 * Strip a client-supplied filename down to what we are willing to store and
 * echo back. Mirrors the historic behaviour (keep alnum, dot, space, dash,
 * underscore) but also collapses path separators so nothing resembling a
 * traversal survives into original_filename.
 */
function changeFileSafeName(string $originalName): string
{
    $base = basename(str_replace('\\', '/', $originalName));
    return trim((string) preg_replace('/[^a-zA-Z0-9._ -]/', '', $base));
}

/**
 * Storage filename for a new attachment: unguessable, extension-preserving, and
 * never derived from user input. Keeps download-file.php's strict
 * ^[A-Za-z0-9._-]+$ lookup satisfiable.
 */
function changeFileStorageName(string $changeid, string $extension): string
{
    return $changeid . '_' . bin2hex(random_bytes(8)) . '.' . $extension;
}

/**
 * True when the file backing a courses_changes_files row is actually present.
 *
 * The legacy import (tools/import_change_requests.php) recorded attachment
 * REFERENCES without copying the bytes, so 73 rows across 63 change requests
 * point at files that were never on this server. Callers use this to render an
 * honest "not available" instead of a link that 404s (#439).
 */
function changeFileIsAvailable(string $filename): bool
{
    if ($filename === '' || !preg_match('/^[a-zA-Z0-9._-]+$/', $filename)) {
        return false;
    }

    $dir = realpath(changeFileUploadsDir());
    if ($dir === false) {
        return false;
    }

    $path = realpath($dir . DIRECTORY_SEPARATOR . $filename);
    return $path !== false
        && str_starts_with($path, rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
        && is_file($path);
}

/**
 * Remove one attachment from a change request: the row first, then the bytes.
 *
 * Scoped by changeid as well as id so a forged file id from another request
 * cannot be deleted through a request the user is allowed to edit. Returns the
 * removed row's display name, or null when nothing matched (already deleted, or
 * not this request's file) — the caller decides whether that is an error.
 *
 * The row DELETE fires audit_changes_files_del, so the audit trail records the
 * removal without this function writing to audit_log itself.
 *
 * @return array{removed: bool, original_filename: ?string, file_deleted: bool}
 */
function deleteChangeFile(PDO $db, string $changeid, int $fileId): array
{
    $stmt = $db->prepare(
        'SELECT filename, original_filename FROM courses_changes_files WHERE id = ? AND changeid = ?'
    );
    $stmt->execute([$fileId, $changeid]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return ['removed' => false, 'original_filename' => null, 'file_deleted' => false];
    }

    $del = $db->prepare('DELETE FROM courses_changes_files WHERE id = ? AND changeid = ?');
    $del->execute([$fileId, $changeid]);

    // Unlink only after the row is gone. A file shared by two rows (the legacy
    // import could record the same filename twice) must survive until the last
    // reference goes, or the surviving row silently becomes a dead link.
    $fileDeleted = false;
    $filename = (string) $row['filename'];
    $stillReferenced = $db->prepare('SELECT 1 FROM courses_changes_files WHERE filename = ? LIMIT 1');
    $stillReferenced->execute([$filename]);

    if ($stillReferenced->fetchColumn() === false && changeFileIsAvailable($filename)) {
        $path = realpath(changeFileUploadsDir() . $filename);
        if ($path !== false) {
            $fileDeleted = @unlink($path);
        }
    }

    return [
        'removed' => true,
        'original_filename' => (string) ($row['original_filename'] ?: $filename),
        'file_deleted' => $fileDeleted,
    ];
}

/**
 * Flatten the uploaded_files[] entry of $_FILES — or the equivalent rebuilt
 * from a wizard session — into a candidate list.
 *
 * @param  array<string, mixed> $files A $_FILES-shaped array.
 * @return list<array{name: string, tmp_name: string, size: int}>
 */
function changeFileCandidates(array $files): array
{
    $entry = $files['uploaded_files'] ?? null;
    if (!is_array($entry) || empty($entry['name'][0])) {
        return [];
    }

    $candidates = [];
    foreach ($entry['name'] as $i => $name) {
        if (($entry['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            continue;
        }
        $candidates[] = [
            'name' => (string) $name,
            'tmp_name' => (string) ($entry['tmp_name'][$i] ?? ''),
            'size' => (int) ($entry['size'][$i] ?? 0),
        ];
    }

    return $candidates;
}

/**
 * Split a batch into what can be stored and what cannot.
 *
 * Deliberately partitions rather than throwing on the first bad file. Throwing
 * is what made #440 hurt: validation ran inside the open transaction, so one
 * unusable attachment rolled back the description, links and comment the user
 * had just written — and on the create path, an entire 8-step wizard. Moving
 * the throw earlier would only have relocated the loss, since the redirect back
 * to the form re-reads from the database and the typing is gone either way.
 *
 * So: take everything acceptable, and hand the caller the reasons for the rest
 * to report alongside its success message. The user's work survives, and they
 * are told exactly which file did not make it and why.
 *
 * @param list<array{name: string, tmp_name: string, size: int}> $candidates
 * @return array{
 *     accepted: list<array{name: string, tmp_name: string, size: int, extension: string}>,
 *     rejected: list<string>
 * }
 */
function partitionChangeFileCandidates(array $candidates): array
{
    $accepted = [];
    $rejected = [];

    foreach ($candidates as $candidate) {
        try {
            $extension = assertChangeFileAcceptable(
                $candidate['name'],
                $candidate['tmp_name'],
                $candidate['size']
            );
            $accepted[] = $candidate + ['extension' => $extension];
        } catch (InvalidArgumentException $e) {
            $rejected[] = $e->getMessage();
        }
    }

    return ['accepted' => $accepted, 'rejected' => $rejected];
}

/**
 * Which wizard draft file, if any, this POST asks to remove.
 *
 * A pure predicate because it is the exact site of #446. The Remove button
 * carries the file's array index as its value, so the first file in the list
 * posts the string "0" — and the original `!empty($_POST['remove_file'])` test
 * read that as "no removal requested", skipped the removal branch, and let
 * execution fall through to the advance-a-step redirect. The user watched the
 * file survive and the wizard jump forward.
 *
 * Returns null when no removal was requested, otherwise the index (>= 0).
 *
 * @param array<string, mixed> $post A $_POST-shaped array.
 */
function changeWizardRemovalIndex(array $post): ?int
{
    if (!array_key_exists('remove_file', $post)) {
        return null;
    }

    $raw = $post['remove_file'];
    if (!is_scalar($raw)) {
        return null;
    }

    $raw = trim((string) $raw);
    if ($raw === '' || !ctype_digit($raw)) {
        return null;
    }

    return (int) $raw;
}
