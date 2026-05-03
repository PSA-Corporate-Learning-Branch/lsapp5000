<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/page_feedback_service.php';
require_once __DIR__ . '/../includes/page_feedback_github_service.php';
require_once __DIR__ . '/../includes/page_feedback_attachment_service.php';

header('Content-Type: application/json; charset=utf-8');

function pageFeedbackJsonResponse(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function pageFeedbackJsonError(string $message, int $status = 400): never
{
    pageFeedbackJsonResponse(['ok' => false, 'error' => $message], $status);
}

function pageFeedbackJsonBody(): array
{
    static $body = null;
    if ($body !== null) {
        return $body;
    }

    $raw = file_get_contents('php://input');
    if (($raw === '' || $raw === false) && defined('TEST_MODE') && TEST_MODE) {
        $raw = getenv('LSAPP_TEST_RAW_BODY');
    }
    $body = $raw ? (json_decode($raw, true) ?? []) : [];

    return is_array($body) ? $body : [];
}

function pageFeedbackRequireAuth(): string
{
    if (!canViewPageFeedback()) {
        pageFeedbackJsonError('Authentication required.', 401);
    }

    $user = getAuthenticatedUser();
    if (!$user) {
        pageFeedbackJsonError('Authentication required.', 401);
    }

    return $user;
}

function pageFeedbackRequireCsrf(array $body): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($body['csrf_token'] ?? $_POST['csrf_token'] ?? '');
    if (!verifyCSRFToken($token)) {
        pageFeedbackJsonError('Invalid or missing CSRF token.', 403);
    }
}

function statusForPageFeedbackSyncError(string $error): int
{
    return match ($error) {
        'disabled', 'not_configured' => 409,
        'not_found' => 404,
        'forbidden' => 403,
        'invalid_argument' => 422,
        default => 502,
    };
}

$userId = pageFeedbackRequireAuth();
$action = $_GET['action'] ?? '';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    if ($action === 'list' && $method === 'GET') {
        $threads = listPageFeedbackThreads($db, [
            'page_path' => $_GET['page_path'] ?? '',
            'status' => $_GET['status'] ?? '',
            'priority' => $_GET['priority'] ?? '',
            'search' => $_GET['search'] ?? '',
        ]);
        pageFeedbackJsonResponse(['ok' => true, 'threads' => $threads]);
    }

    if ($action === 'thread' && $method === 'GET') {
        $threadId = (int)($_GET['id'] ?? 0);
        $thread = getPageFeedbackThread($db, $threadId);
        if ($thread === null) {
            pageFeedbackJsonError('Feedback thread not found.', 404);
        }
        pageFeedbackJsonResponse(['ok' => true, 'thread' => $thread]);
    }

    if ($action === 'preview' && $method === 'GET') {
        $threadId = (int)($_GET['id'] ?? 0);
        $thread = getPageFeedbackThread($db, $threadId);
        if ($thread === null) {
            pageFeedbackJsonError('Feedback thread not found.', 404);
        }

        $attachments = listPageFeedbackAttachments($db, $threadId);
        $firstImage = null;
        foreach ($attachments as $att) {
            if (str_starts_with((string)$att['mime_type'], 'image/')) {
                $firstImage = [
                    'id' => (int)$att['id'],
                    'filename' => (string)$att['filename'],
                    'mime_type' => (string)$att['mime_type'],
                ];
                break;
            }
        }

        $body = (string)($thread['note_body'] ?? '');
        $excerpt = mb_substr($body, 0, 240);
        if (mb_strlen($body) > 240) {
            $excerpt .= '…';
        }

        pageFeedbackJsonResponse([
            'ok' => true,
            'preview' => [
                'id' => (int)$thread['id'],
                'note_title' => (string)$thread['note_title'],
                'note_body_excerpt' => $excerpt,
                'has_suggested_edit' => !empty($thread['original_text']),
                'priority' => (string)$thread['priority'],
                'status' => (string)$thread['status'],
                'created_by' => (string)$thread['created_by'],
                'created_at' => (string)$thread['created_at'],
                'comment_count' => count($thread['comments'] ?? []),
                'attachment_count' => count($attachments),
                'first_image_attachment' => $firstImage,
            ],
        ]);
    }

    $body = pageFeedbackJsonBody();

    if ($action === 'create' && $method === 'POST') {
        if (!canCreatePageFeedback()) {
            pageFeedbackJsonError('Feedback creation is not allowed.', 403);
        }
        pageFeedbackRequireCsrf($body);
        $thread = createPageFeedbackThread($db, $body, $userId);
        pageFeedbackJsonResponse(['ok' => true, 'thread' => $thread], 201);
    }

    if ($action === 'comment' && $method === 'POST') {
        if (!canCreatePageFeedback()) {
            pageFeedbackJsonError('Feedback comments are not allowed.', 403);
        }
        pageFeedbackRequireCsrf($body);
        $comment = addPageFeedbackComment($db, (int)($body['thread_id'] ?? 0), (string)($body['body'] ?? ''), $userId);
        pageFeedbackJsonResponse(['ok' => true, 'comment' => $comment]);
    }

    if ($action === 'status' && $method === 'POST') {
        if (!canModeratePageFeedback()) {
            pageFeedbackJsonError('Feedback moderation is not allowed.', 403);
        }
        pageFeedbackRequireCsrf($body);
        $thread = setPageFeedbackStatus($db, (int)($body['thread_id'] ?? 0), (string)($body['status'] ?? ''), $userId);
        pageFeedbackJsonResponse(['ok' => true, 'thread' => $thread]);
    }

    if ($action === 'sync_thread' && $method === 'POST') {
        if (!canModeratePageFeedback()) {
            pageFeedbackJsonError('Feedback sync is not allowed.', 403);
        }
        pageFeedbackRequireCsrf($body);
        $threadId = (int)($body['thread_id'] ?? 0);
        if ($threadId <= 0) {
            pageFeedbackJsonError('Thread id is required.', 422);
        }

        $pushResult = pushPageFeedbackThreadToGitHub($db, $threadId);
        if (!$pushResult['ok']) {
            pageFeedbackJsonResponse([
                'ok' => false,
                'error' => $pushResult['error'] ?? 'sync_failed',
                'message' => $pushResult['message'] ?? 'GitHub sync failed.',
            ], statusForPageFeedbackSyncError($pushResult['error'] ?? ''));
        }

        $commentsResult = pushPendingPageFeedbackComments($db, $threadId);
        $thread = getPageFeedbackThread($db, $threadId);
        pageFeedbackJsonResponse([
            'ok' => true,
            'thread' => $thread,
            'comments_pushed' => $commentsResult['data']['pushed'] ?? 0,
            'comments_failed' => $commentsResult['data']['failed'] ?? 0,
        ]);
    }

    if ($action === 'pull_thread' && $method === 'POST') {
        if (!canModeratePageFeedback()) {
            pageFeedbackJsonError('Feedback sync is not allowed.', 403);
        }
        pageFeedbackRequireCsrf($body);
        $threadId = (int)($body['thread_id'] ?? 0);
        if ($threadId <= 0) {
            pageFeedbackJsonError('Thread id is required.', 422);
        }

        $pullResult = pullPageFeedbackThreadFromGitHub($db, $threadId);
        if (!$pullResult['ok']) {
            pageFeedbackJsonResponse([
                'ok' => false,
                'error' => $pullResult['error'] ?? 'pull_failed',
                'message' => $pullResult['message'] ?? 'GitHub pull failed.',
            ], statusForPageFeedbackSyncError($pullResult['error'] ?? ''));
        }

        pageFeedbackJsonResponse([
            'ok' => true,
            'thread' => getPageFeedbackThread($db, $threadId),
            'comments_imported' => $pullResult['data']['comments_imported'] ?? 0,
        ]);
    }

    if ($action === 'delete_thread' && $method === 'POST') {
        if (!canModeratePageFeedback()) {
            pageFeedbackJsonError('Feedback deletion is not allowed.', 403);
        }
        pageFeedbackRequireCsrf($body);
        $threadId = (int)($body['thread_id'] ?? 0);
        if ($threadId <= 0) {
            pageFeedbackJsonError('Thread id is required.', 422);
        }
        deletePageFeedbackThread($db, $threadId);
        pageFeedbackJsonResponse(['ok' => true, 'deleted_thread_id' => $threadId]);
    }

    if ($action === 'repair_thread' && $method === 'POST') {
        if (!canModeratePageFeedback()) {
            pageFeedbackJsonError('Feedback sync is not allowed.', 403);
        }
        pageFeedbackRequireCsrf($body);
        $threadId = (int)($body['thread_id'] ?? 0);
        if ($threadId <= 0) {
            pageFeedbackJsonError('Thread id is required.', 422);
        }

        $repairResult = repairPageFeedbackThreadSync($db, $threadId);
        if (!$repairResult['ok']) {
            pageFeedbackJsonResponse([
                'ok' => false,
                'error' => $repairResult['error'] ?? 'repair_failed',
                'message' => $repairResult['message'] ?? 'GitHub repair failed.',
                'thread' => getPageFeedbackThread($db, $threadId),
            ], statusForPageFeedbackSyncError($repairResult['error'] ?? ''));
        }

        pageFeedbackJsonResponse([
            'ok' => true,
            'thread' => getPageFeedbackThread($db, $threadId),
        ]);
    }
} catch (InvalidArgumentException $e) {
    pageFeedbackJsonError($e->getMessage(), 422);
} catch (PDOException $e) {
    if (str_contains(strtolower($e->getMessage()), 'no such table: page_feedback')) {
        pageFeedbackJsonError('Page feedback is not initialized in this database yet. Run the page feedback migration first.', 503);
    }
    pageFeedbackJsonError('Database error while processing page feedback.', 500);
}

pageFeedbackJsonError('Unsupported action or method.', 405);
