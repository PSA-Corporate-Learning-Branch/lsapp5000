<?php

const PAGE_FEEDBACK_OPEN_KEY = 'page_feedback_accepting_new';
const PAGE_FEEDBACK_CLOSE_AT_KEY = 'page_feedback_close_at';
const PAGE_FEEDBACK_CLOSED_MESSAGE_KEY = 'page_feedback_closed_message';
const PAGE_FEEDBACK_DEFAULT_CLOSED_MESSAGE = 'New feedback is paused while we triage existing items. You can still view and comment on existing threads.';

// Sentinel page_path for "general" feedback — notes the user filed without
// tying them to a specific page. Real page paths always begin with "/", so
// this parenthesized token can never collide with one. General threads live
// only in the review dashboard (never in a per-page drawer, which filters on
// the visited path) and their page_url is blanked so the thread page hides
// its "View page" button.
const PAGE_FEEDBACK_GENERAL_PATH = '(general)';

function pageFeedbackLoadAppSettings(): void
{
    require_once __DIR__ . '/app_settings.php';
}

function pageFeedbackIsAcceptingNew(): bool
{
    pageFeedbackLoadAppSettings();
    $value = getAppSetting(PAGE_FEEDBACK_OPEN_KEY);
    if ($value === null) {
        return true;
    }
    return $value !== '0';
}

function pageFeedbackCloseAt(): ?string
{
    pageFeedbackLoadAppSettings();
    $value = getAppSetting(PAGE_FEEDBACK_CLOSE_AT_KEY);
    return ($value === null || $value === '') ? null : $value;
}

function pageFeedbackClosedMessage(): string
{
    pageFeedbackLoadAppSettings();
    $value = getAppSetting(PAGE_FEEDBACK_CLOSED_MESSAGE_KEY);
    if ($value === null || trim($value) === '') {
        return PAGE_FEEDBACK_DEFAULT_CLOSED_MESSAGE;
    }
    return $value;
}

function pageFeedbackSetAcceptingNew(bool $accepting): void
{
    pageFeedbackLoadAppSettings();
    setAppSetting(PAGE_FEEDBACK_OPEN_KEY, $accepting ? '1' : '0');
}

function pageFeedbackSetCloseAt(?string $iso): void
{
    pageFeedbackLoadAppSettings();
    if ($iso === null || trim($iso) === '') {
        deleteAppSetting(PAGE_FEEDBACK_CLOSE_AT_KEY);
        return;
    }
    setAppSetting(PAGE_FEEDBACK_CLOSE_AT_KEY, $iso);
}

function pageFeedbackSetClosedMessage(string $message): void
{
    pageFeedbackLoadAppSettings();
    $message = trim($message);
    if ($message === '') {
        deleteAppSetting(PAGE_FEEDBACK_CLOSED_MESSAGE_KEY);
        return;
    }
    setAppSetting(PAGE_FEEDBACK_CLOSED_MESSAGE_KEY, $message);
}

/**
 * If a close-at timestamp has been reached and feedback is still open, close it.
 *
 * Returns ['closed' => bool, 'reason' => ?string] so callers (CLI task, settings page)
 * can surface what happened. Idempotent — safe to call repeatedly.
 */
function pageFeedbackProcessAutoClose(\DateTimeImmutable $now): array
{
    $closeAt = pageFeedbackCloseAt();
    if ($closeAt === null) {
        return ['closed' => false, 'reason' => null];
    }

    try {
        $closeTime = new \DateTimeImmutable($closeAt);
    } catch (\Exception $e) {
        return ['closed' => false, 'reason' => 'invalid_close_at'];
    }

    if ($now < $closeTime) {
        return ['closed' => false, 'reason' => 'not_yet'];
    }

    if (!pageFeedbackIsAcceptingNew()) {
        pageFeedbackSetCloseAt(null);
        return ['closed' => false, 'reason' => 'already_closed'];
    }

    pageFeedbackSetAcceptingNew(false);
    pageFeedbackSetCloseAt(null);
    return ['closed' => true, 'reason' => 'scheduled'];
}

function validatePageFeedbackPriority(string $priority): string
{
    $priority = strtolower(trim($priority));
    $allowed = ['low', 'normal', 'high', 'critical'];
    if (!in_array($priority, $allowed, true)) {
        throw new InvalidArgumentException('Invalid feedback priority.');
    }

    return $priority;
}

function validatePageFeedbackStatus(string $status): string
{
    $status = strtolower(trim($status));
    $allowed = ['new', 'backlog', 'in_progress', 'closed', 'archived'];
    if (!in_array($status, $allowed, true)) {
        throw new InvalidArgumentException('Invalid feedback status.');
    }

    return $status;
}

function normalizePageFeedbackPath(string $path): string
{
    $raw = trim($path);
    if ($raw === '') {
        throw new InvalidArgumentException('Page path is required.');
    }

    $parsedPath = parse_url($raw, PHP_URL_PATH);
    $cleanPath = is_string($parsedPath) && $parsedPath !== '' ? $parsedPath : $raw;

    $basePath = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
    if ($basePath !== '' && str_starts_with($cleanPath, $basePath . '/')) {
        $cleanPath = substr($cleanPath, strlen($basePath));
    } elseif ($basePath !== '' && $cleanPath === $basePath) {
        $cleanPath = '/';
    }

    if ($cleanPath === '') {
        $cleanPath = '/';
    }

    if ($cleanPath[0] !== '/') {
        $cleanPath = '/' . $cleanPath;
    }

    $cleanPath = preg_replace('#/+#', '/', $cleanPath) ?: '/';

    // Directory and explicit-index forms point at the same page (the dev
    // router and Apache's DirectoryIndex both resolve "foo/" to "foo/index.php").
    // Converge so pin lookups don't split between /foo/ and /foo/index.php
    // when the user reaches the same page via different links.
    if (str_ends_with($cleanPath, '/')) {
        $cleanPath .= 'index.php';
    }

    // The documentation hub renders different pages from a single
    // entrypoint via ?path=docs/foo.md, so preserve it as the scope
    // key. Other pages get the tab + step allowlist (e.g.
    // classes.php?tab=calendar, course-changes/create.php?step=2).
    if ($cleanPath === '/documentation/github-doc.php') {
        $docPath = pageFeedbackDocPathValue($raw);
        if ($docPath !== null) {
            $cleanPath .= '?path=' . $docPath;
        }
    } else {
        $extras = [];
        $tab = pageFeedbackQueryParamValue($raw, 'tab');
        if ($tab !== null) {
            $extras[] = 'tab=' . $tab;
        }
        $step = pageFeedbackQueryParamValue($raw, 'step');
        if ($step !== null) {
            $extras[] = 'step=' . $step;
        }
        if ($extras) {
            $cleanPath .= '?' . implode('&', $extras);
        }
    }

    return $cleanPath;
}

function pageFeedbackDocPathValue(string $rawPath): ?string
{
    $query = parse_url($rawPath, PHP_URL_QUERY);
    if (!is_string($query) || $query === '') {
        return null;
    }
    parse_str($query, $params);
    $value = $params['path'] ?? null;
    if (!is_string($value) || $value === '') {
        return null;
    }
    if (!preg_match('#^docs/[A-Za-z0-9._/-]{1,200}\.md$#', $value)) {
        return null;
    }
    return $value;
}

/**
 * Extract a single query param from a URL-or-path-with-query string,
 * normalized for use in a page identity. Returns null when missing or
 * when the value contains characters outside [A-Za-z0-9_-].
 */
/**
 * Clamp an anchor offset (a ratio of the click position within its
 * anchored element's bounding rect) to the [0, 1] range. Returns null
 * for missing or non-numeric input so the column can stay null when
 * the JS overlay couldn't compute one.
 */
function clampPageFeedbackOffset(mixed $value): ?float
{
    if ($value === null || $value === '' || !is_numeric($value)) {
        return null;
    }
    $float = (float)$value;
    if ($float < 0) {
        return 0.0;
    }
    if ($float > 1) {
        return 1.0;
    }
    return $float;
}

/**
 * Normalize the layered-anchor payload before persisting. Accepts either
 * an associative array (decoded form) or a JSON string from the client.
 * Returns a compact JSON string with only the known strategy keys
 * (`label`, `fragment`) and clamped offsets, or null when the payload
 * is empty or unrecognisable. Keeps the column queryable while letting
 * unknown future strategies be discarded rather than blindly stored.
 */
function normalizePageFeedbackStrategies(mixed $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    if (is_string($value)) {
        $decoded = json_decode($value, true);
        if (!is_array($decoded)) {
            return null;
        }
        $value = $decoded;
    }
    if (!is_array($value)) {
        return null;
    }

    $out = [];

    if (isset($value['label']) && is_array($value['label'])) {
        $text = isset($value['label']['text']) ? trim((string)$value['label']['text']) : '';
        if ($text !== '') {
            $entry = ['text' => mb_substr($text, 0, 200)];
            $offset = $value['label']['offset'] ?? null;
            if (is_array($offset) && count($offset) === 2) {
                $ox = clampPageFeedbackOffset($offset[0]);
                $oy = clampPageFeedbackOffset($offset[1]);
                if ($ox !== null && $oy !== null) {
                    $entry['offset'] = [$ox, $oy];
                }
            }
            $out['label'] = $entry;
        }
    }

    if (isset($value['fragment']) && is_array($value['fragment'])) {
        $text = isset($value['fragment']['text']) ? trim((string)$value['fragment']['text']) : '';
        if ($text !== '') {
            $out['fragment'] = ['text' => mb_substr($text, 0, 200)];
        }
    }

    if (!$out) {
        return null;
    }

    $encoded = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return $encoded === false ? null : $encoded;
}

function pageFeedbackQueryParamValue(string $rawPath, string $param): ?string
{
    $query = parse_url($rawPath, PHP_URL_QUERY);
    if (!is_string($query) || $query === '') {
        return null;
    }
    parse_str($query, $params);
    $value = $params[$param] ?? null;
    if (!is_string($value) || $value === '') {
        return null;
    }
    if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $value)) {
        return null;
    }
    return $value;
}

function createPageFeedbackThread(PDO $db, array $data, string $userId): array
{
    // General feedback (scope=general) isn't tied to a page. We ignore any
    // page_path/page_url the client sent (it always reports the page the user
    // happened to be on) and store the general sentinel with a blank URL, so
    // the thread surfaces only in the dashboard and never anchors a pin.
    $isGeneral = (string)($data['scope'] ?? '') === 'general';
    if ($isGeneral) {
        $pageUrl = '';
        $pagePath = PAGE_FEEDBACK_GENERAL_PATH;
    } else {
        $pageUrl = trim((string)($data['page_url'] ?? ''));
        $pagePath = normalizePageFeedbackPath((string)($data['page_path'] ?? ''));
    }
    $noteBody = trim((string)($data['note_body'] ?? ''));

    // Suggested-edit fields are optional. When absent from the payload
    // we store NULL so plain pins don't appear to carry a (blank) edit
    // suggestion. When original_text is supplied, proposed_text is
    // coerced to a string (empty allowed — that's a "delete this" edit).
    $hasOriginal = array_key_exists('original_text', $data)
        && $data['original_text'] !== null
        && trim((string)$data['original_text']) !== '';
    $hasProposed = array_key_exists('proposed_text', $data) && $data['proposed_text'] !== null;
    $originalText = $hasOriginal ? (string)$data['original_text'] : null;
    $proposedText = $hasProposed ? (string)$data['proposed_text'] : null;

    // The reason-for-change body is required for plain pins (it's the
    // entire payload), but optional for suggested-edit pins where the
    // original/proposed pair already carries the substance.
    if ($noteBody === '' && !$hasOriginal) {
        throw new InvalidArgumentException('Feedback note body is required.');
    }

    // A suggested edit must actually propose a change. Identical text
    // (after trim) is a no-op and would create empty churn on the
    // GitHub side. Empty proposed_text is the legitimate "delete this"
    // case and falls through.
    if ($hasOriginal && $proposedText !== null && $proposedText !== ''
        && trim((string)$proposedText) === trim((string)$originalText)) {
        throw new InvalidArgumentException('Proposed text matches the original — edit it or clear it to suggest deletion.');
    }

    $priority = validatePageFeedbackPriority((string)($data['priority'] ?? 'normal'));
    $now = date('Y-m-d H:i:s');

    $stmt = $db->prepare("
        INSERT INTO page_feedback_threads (
            site_key, page_url, page_path, page_title, selector, selector_text, selector_hash,
            anchor_text_before, anchor_text_after, x, y, anchor_offset_x, anchor_offset_y,
            anchor_strategies,
            viewport_width, viewport_height, scroll_x, scroll_y,
            note_title, note_body, original_text, proposed_text,
            priority, status, visibility,
            created_by, created_at, updated_at
        ) VALUES (
            :site_key, :page_url, :page_path, :page_title, :selector, :selector_text, :selector_hash,
            :anchor_text_before, :anchor_text_after, :x, :y, :anchor_offset_x, :anchor_offset_y,
            :anchor_strategies,
            :viewport_width, :viewport_height, :scroll_x, :scroll_y,
            :note_title, :note_body, :original_text, :proposed_text,
            :priority, 'new', :visibility,
            :created_by, :created_at, :updated_at
        )
    ");
    $stmt->execute([
        ':site_key' => trim((string)($data['site_key'] ?? 'lsapp')) ?: 'lsapp',
        ':page_url' => $pageUrl,
        ':page_path' => $pagePath,
        ':page_title' => trim((string)($data['page_title'] ?? '')),
        ':selector' => trim((string)($data['selector'] ?? '')),
        ':selector_text' => trim((string)($data['selector_text'] ?? '')),
        ':selector_hash' => trim((string)($data['selector_hash'] ?? '')),
        ':anchor_text_before' => trim((string)($data['anchor_text_before'] ?? '')),
        ':anchor_text_after' => trim((string)($data['anchor_text_after'] ?? '')),
        ':x' => isset($data['x']) ? (int)$data['x'] : null,
        ':y' => isset($data['y']) ? (int)$data['y'] : null,
        ':anchor_offset_x' => clampPageFeedbackOffset($data['anchor_offset_x'] ?? null),
        ':anchor_offset_y' => clampPageFeedbackOffset($data['anchor_offset_y'] ?? null),
        ':anchor_strategies' => normalizePageFeedbackStrategies($data['anchor_strategies'] ?? null),
        ':viewport_width' => isset($data['viewport_width']) ? (int)$data['viewport_width'] : null,
        ':viewport_height' => isset($data['viewport_height']) ? (int)$data['viewport_height'] : null,
        ':scroll_x' => isset($data['scroll_x']) ? (int)$data['scroll_x'] : 0,
        ':scroll_y' => isset($data['scroll_y']) ? (int)$data['scroll_y'] : 0,
        ':note_title' => trim((string)($data['note_title'] ?? '')),
        ':note_body' => $noteBody,
        ':original_text' => $originalText,
        ':proposed_text' => $proposedText,
        ':priority' => $priority,
        ':visibility' => trim((string)($data['visibility'] ?? 'internal')) === 'team' ? 'team' : 'internal',
        ':created_by' => $userId,
        ':created_at' => $now,
        ':updated_at' => $now,
    ]);

    return getPageFeedbackThread($db, (int)$db->lastInsertId()) ?? [];
}

function updatePageFeedbackThread(PDO $db, int $threadId, array $data, string $userId): array
{
    $thread = getPageFeedbackThread($db, $threadId);
    if ($thread === null) {
        throw new InvalidArgumentException('Feedback thread not found.');
    }

    $noteBody = array_key_exists('note_body', $data) ? trim((string)$data['note_body']) : (string)$thread['note_body'];
    if ($noteBody === '') {
        throw new InvalidArgumentException('Feedback note body is required.');
    }

    $priority = array_key_exists('priority', $data)
        ? validatePageFeedbackPriority((string)$data['priority'])
        : (string)$thread['priority'];

    // Suggested-edit columns: only touch them if the caller passed the
    // key, so omitting them on a routine update doesn't accidentally
    // wipe an existing suggestion.
    $originalText = array_key_exists('original_text', $data)
        ? ($data['original_text'] === null ? null : (string)$data['original_text'])
        : ($thread['original_text'] ?? null);
    $proposedText = array_key_exists('proposed_text', $data)
        ? ($data['proposed_text'] === null ? null : (string)$data['proposed_text'])
        : ($thread['proposed_text'] ?? null);

    $strategies = array_key_exists('anchor_strategies', $data)
        ? normalizePageFeedbackStrategies($data['anchor_strategies'])
        : ($thread['anchor_strategies'] ?? null);

    $stmt = $db->prepare("
        UPDATE page_feedback_threads
        SET page_url = :page_url,
            page_path = :page_path,
            page_title = :page_title,
            selector = :selector,
            selector_text = :selector_text,
            selector_hash = :selector_hash,
            anchor_text_before = :anchor_text_before,
            anchor_text_after = :anchor_text_after,
            anchor_strategies = :anchor_strategies,
            x = :x,
            y = :y,
            viewport_width = :viewport_width,
            viewport_height = :viewport_height,
            scroll_x = :scroll_x,
            scroll_y = :scroll_y,
            note_title = :note_title,
            note_body = :note_body,
            original_text = :original_text,
            proposed_text = :proposed_text,
            priority = :priority,
            visibility = :visibility,
            updated_at = :updated_at
        WHERE id = :id
    ");
    $stmt->execute([
        ':id' => $threadId,
        ':page_url' => trim((string)($data['page_url'] ?? $thread['page_url'] ?? '')),
        ':page_path' => normalizePageFeedbackPath((string)($data['page_path'] ?? $thread['page_path'] ?? '/')),
        ':page_title' => trim((string)($data['page_title'] ?? $thread['page_title'] ?? '')),
        ':selector' => trim((string)($data['selector'] ?? $thread['selector'] ?? '')),
        ':selector_text' => trim((string)($data['selector_text'] ?? $thread['selector_text'] ?? '')),
        ':selector_hash' => trim((string)($data['selector_hash'] ?? $thread['selector_hash'] ?? '')),
        ':anchor_text_before' => trim((string)($data['anchor_text_before'] ?? $thread['anchor_text_before'] ?? '')),
        ':anchor_text_after' => trim((string)($data['anchor_text_after'] ?? $thread['anchor_text_after'] ?? '')),
        ':anchor_strategies' => $strategies,
        ':x' => array_key_exists('x', $data) ? (int)$data['x'] : $thread['x'],
        ':y' => array_key_exists('y', $data) ? (int)$data['y'] : $thread['y'],
        ':viewport_width' => array_key_exists('viewport_width', $data) ? (int)$data['viewport_width'] : $thread['viewport_width'],
        ':viewport_height' => array_key_exists('viewport_height', $data) ? (int)$data['viewport_height'] : $thread['viewport_height'],
        ':scroll_x' => array_key_exists('scroll_x', $data) ? (int)$data['scroll_x'] : $thread['scroll_x'],
        ':scroll_y' => array_key_exists('scroll_y', $data) ? (int)$data['scroll_y'] : $thread['scroll_y'],
        ':note_title' => trim((string)($data['note_title'] ?? $thread['note_title'] ?? '')),
        ':note_body' => $noteBody,
        ':original_text' => $originalText,
        ':proposed_text' => $proposedText,
        ':priority' => $priority,
        ':visibility' => trim((string)($data['visibility'] ?? $thread['visibility'] ?? 'internal')) === 'team' ? 'team' : 'internal',
        ':updated_at' => date('Y-m-d H:i:s'),
    ]);

    return getPageFeedbackThread($db, $threadId) ?? [];
}

function getPageFeedbackThread(PDO $db, int $threadId): ?array
{
    $stmt = $db->prepare("
        SELECT *
        FROM page_feedback_threads
        WHERE id = :id
        LIMIT 1
    ");
    $stmt->execute([':id' => $threadId]);
    $thread = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$thread) {
        return null;
    }

    $commentsStmt = $db->prepare("
        SELECT *
        FROM page_feedback_comments
        WHERE thread_id = :thread_id
        ORDER BY created_at ASC, id ASC
    ");
    $commentsStmt->execute([':thread_id' => $threadId]);
    $thread['comments'] = $commentsStmt->fetchAll(PDO::FETCH_ASSOC);

    return $thread;
}

function listPageFeedbackThreads(PDO $db, array $filters = []): array
{
    $conditions = ['1=1'];
    $params = [];

    if (!empty($filters['page_path'])) {
        $conditions[] = 't.page_path = :page_path';
        $params[':page_path'] = normalizePageFeedbackPath((string)$filters['page_path']);
    }
    if (!empty($filters['status'])) {
        $conditions[] = 't.status = :status';
        $params[':status'] = validatePageFeedbackStatus((string)$filters['status']);
    }
    if (!empty($filters['priority'])) {
        $conditions[] = 't.priority = :priority';
        $params[':priority'] = validatePageFeedbackPriority((string)$filters['priority']);
    }
    if (!empty($filters['created_by'])) {
        $conditions[] = 't.created_by = :created_by';
        $params[':created_by'] = trim((string)$filters['created_by']);
    }
    if (!empty($filters['search'])) {
        $conditions[] = '(t.page_path LIKE :search OR t.note_title LIKE :search OR t.note_body LIKE :search)';
        $params[':search'] = '%' . trim((string)$filters['search']) . '%';
    }
    if (!empty($filters['sync_status'])) {
        $values = is_array($filters['sync_status']) ? $filters['sync_status'] : [$filters['sync_status']];
        $allowed = ['pending', 'synced', 'error', 'orphaned'];
        $values = array_values(array_intersect($values, $allowed));
        if ($values !== []) {
            $placeholders = [];
            foreach ($values as $i => $val) {
                $key = ':sync_status_' . $i;
                $placeholders[] = $key;
                $params[$key] = $val;
            }
            $conditions[] = 't.sync_status IN (' . implode(', ', $placeholders) . ')';
        }
    }

    $order = (string)($filters['order'] ?? '');
    $orderBy = match ($order) {
        'recent_comments' => 'last_comment_at DESC, t.created_at DESC, t.id DESC',
        'oldest_first' => 't.created_at ASC, t.id ASC',
        default => 't.created_at DESC, t.id DESC',
    };

    $havingClause = $order === 'recent_comments' ? 'HAVING last_comment_at IS NOT NULL' : '';

    $stmt = $db->prepare("
        SELECT t.*,
               COUNT(c.id) AS comment_count,
               MAX(c.created_at) AS last_comment_at
        FROM page_feedback_threads t
        LEFT JOIN page_feedback_comments c ON c.thread_id = t.id
        WHERE " . implode(' AND ', $conditions) . "
        GROUP BY t.id
        $havingClause
        ORDER BY $orderBy
    ");
    $stmt->execute($params);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function addPageFeedbackComment(PDO $db, int $threadId, string $body, string $userId): array
{
    $thread = getPageFeedbackThread($db, $threadId);
    if ($thread === null) {
        throw new InvalidArgumentException('Feedback thread not found.');
    }

    $body = trim($body);
    if ($body === '') {
        throw new InvalidArgumentException('Comment body is required.');
    }

    $now = date('Y-m-d H:i:s');
    $stmt = $db->prepare("
        INSERT INTO page_feedback_comments (thread_id, body, created_by, created_at, updated_at)
        VALUES (:thread_id, :body, :created_by, :created_at, :updated_at)
    ");
    $stmt->execute([
        ':thread_id' => $threadId,
        ':body' => $body,
        ':created_by' => $userId,
        ':created_at' => $now,
        ':updated_at' => $now,
    ]);

    $db->prepare("UPDATE page_feedback_threads SET updated_at = :updated_at WHERE id = :id")
        ->execute([':updated_at' => $now, ':id' => $threadId]);

    $commentId = (int)$db->lastInsertId();
    $commentStmt = $db->prepare("SELECT * FROM page_feedback_comments WHERE id = :id LIMIT 1");
    $commentStmt->execute([':id' => $commentId]);
    $comment = $commentStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    try {
        notifyPageFeedbackMentions($db, $thread, $comment);
    } catch (\Throwable $e) {
        if (function_exists('app_log')) {
            app_log('warning', 'Page feedback mention notify failed', [
                'comment_id' => $commentId, 'error' => $e->getMessage(),
            ]);
        }
    }

    return $comment;
}

const PAGE_FEEDBACK_MENTION_CAP = 10;

/**
 * Extract @IDIR mentions from a comment body.
 *
 * Returns lowercased, de-duplicated tokens in order of first appearance.
 * Strips fenced code blocks, indented code blocks, and inline code spans
 * before scanning — best-effort, not Parsedown-accurate. Backslash-escaped
 * `\@idir` is ignored.
 */
function extractPageFeedbackMentions(string $body): array
{
    if ($body === '') {
        return [];
    }

    // Strip fenced code blocks (``` ... ``` or ~~~ ... ~~~).
    $stripped = preg_replace('/^(```|~~~)[\s\S]*?\1/m', '', $body) ?? $body;

    // Strip indented (4-space or tab) code blocks line by line.
    $lines = preg_split('/\R/', $stripped) ?: [];
    $kept = [];
    foreach ($lines as $line) {
        if (preg_match('/^(    |\t)/', $line)) {
            continue;
        }
        $kept[] = $line;
    }
    $stripped = implode("\n", $kept);

    // Strip inline code spans.
    $stripped = preg_replace('/`[^`\n]*`/', '', $stripped) ?? $stripped;

    // Mention token: leading letter, then letter/digit/dot/dash/underscore.
    // Left lookbehind blocks alphanumeric/dot/underscore/backslash so emails,
    // path joins, and \@escapes don't match.
    if (!preg_match_all(
        '/(?<![A-Za-z0-9._\\\\])@([A-Za-z][A-Za-z0-9.\-_]{1,63})\b/',
        $stripped,
        $matches
    )) {
        return [];
    }

    $seen = [];
    foreach ($matches[1] as $tok) {
        $lower = strtolower($tok);
        $seen[$lower] = true;
    }
    return array_keys($seen);
}

/**
 * Replace @idir tokens in already-rendered HTML with anchor tags pointing
 * at the person's profile. Skips matches inside <code>, <pre>, and <a>
 * blocks (those would either be literal examples or already-linked).
 * Tokens that don't resolve to a known person are left as plain text.
 */
function linkifyPageFeedbackMentions(PDO $db, string $html): string
{
    if ($html === '') {
        return $html;
    }

    // First pass: find candidate tokens *outside* skip regions so we can
    // batch-resolve them in one query.
    $skipPattern = '/(<code\b[^>]*>.*?<\/code>|<pre\b[^>]*>.*?<\/pre>|<a\b[^>]*>.*?<\/a>)/is';
    $mentionPattern = '/(?<![A-Za-z0-9._\\\\])@([A-Za-z][A-Za-z0-9.\-_]{1,63})\b/';

    $scanned = preg_replace($skipPattern, '', $html) ?? $html;
    if (!preg_match_all($mentionPattern, $scanned, $m)) {
        return $html;
    }

    $tokens = array_unique(array_map('strtolower', $m[1]));
    $placeholders = implode(',', array_fill(0, count($tokens), '?'));
    $stmt = $db->prepare(
        "SELECT idir, name FROM people WHERE lower(idir) IN ($placeholders)"
    );
    $stmt->execute($tokens);
    $resolved = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $resolved[strtolower((string)$row['idir'])] = $row;
    }
    if (empty($resolved)) {
        return $html;
    }

    $basePath = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';

    return preg_replace_callback(
        '/(<code\b[^>]*>.*?<\/code>|<pre\b[^>]*>.*?<\/pre>|<a\b[^>]*>.*?<\/a>)|(?<![A-Za-z0-9._\\\\])@([A-Za-z][A-Za-z0-9.\-_]{1,63})\b/is',
        function (array $match) use ($resolved, $basePath): string {
            if (!empty($match[1])) {
                return $match[1];
            }
            $token = $match[2];
            $person = $resolved[strtolower($token)] ?? null;
            if ($person === null) {
                return $match[0];
            }
            return sprintf(
                '<a class="page-feedback-mention" href="%s/person.php?id=%s" title="%s">@%s</a>',
                htmlspecialchars($basePath, ENT_QUOTES),
                rawurlencode((string)$person['idir']),
                htmlspecialchars((string)$person['name'], ENT_QUOTES),
                htmlspecialchars($token, ENT_QUOTES)
            );
        },
        $html
    ) ?? $html;
}

/**
 * Persist and email mentions extracted from a freshly inserted comment.
 *
 * - Resolves tokens against `people` (case-insensitive IDIR).
 * - Unknown IDIRs are dropped silently.
 * - Self-mention → row with skip_reason='self_mention', no email.
 * - Mentioned-but-no-email → row with skip_reason='no_email', no email.
 * - First PAGE_FEEDBACK_MENTION_CAP get notified; overflow rows recorded
 *   with skip_reason='cap_exceeded'.
 * - UNIQUE(comment_id, mentioned_idir) prevents double-inserts on retry.
 */
function notifyPageFeedbackMentions(PDO $db, array $thread, array $comment): void
{
    $commentId = (int)($comment['id'] ?? 0);
    $body = (string)($comment['body'] ?? '');
    $commenterIdir = (string)($comment['created_by'] ?? '');
    if ($commentId <= 0 || $body === '') {
        return;
    }

    $tokens = extractPageFeedbackMentions($body);
    if (empty($tokens)) {
        return;
    }

    // Tokens are already lowercased; lowercase IDIR for a case-insensitive
    // match because `IN (...) COLLATE NOCASE` is ignored with bound params.
    $placeholders = implode(',', array_fill(0, count($tokens), '?'));
    $stmt = $db->prepare(
        "SELECT idir, name, email FROM people WHERE lower(idir) IN ($placeholders)"
    );
    $stmt->execute($tokens);
    $byLower = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byLower[strtolower((string)$row['idir'])] = $row;
    }

    $insert = $db->prepare(
        "INSERT OR IGNORE INTO page_feedback_comment_mentions
            (comment_id, mentioned_idir, notified_at, skip_reason)
         VALUES (:comment_id, :idir, :notified_at, :skip_reason)"
    );

    $notifyContextBase = pageFeedbackMentionContextBase($db, $thread, $comment);
    $commenterLower = strtolower($commenterIdir);

    $notifyCount = 0;
    foreach ($tokens as $token) {
        $person = $byLower[$token] ?? null;
        if ($person === null) {
            continue;
        }
        $resolvedIdir = (string)$person['idir'];
        $email = trim((string)($person['email'] ?? ''));
        $name = (string)($person['name'] ?? $resolvedIdir);

        if (strtolower($resolvedIdir) === $commenterLower) {
            $insert->execute([
                ':comment_id' => $commentId,
                ':idir' => $resolvedIdir,
                ':notified_at' => null,
                ':skip_reason' => 'self_mention',
            ]);
            continue;
        }

        if ($email === '') {
            $insert->execute([
                ':comment_id' => $commentId,
                ':idir' => $resolvedIdir,
                ':notified_at' => null,
                ':skip_reason' => 'no_email',
            ]);
            continue;
        }

        if ($notifyCount >= PAGE_FEEDBACK_MENTION_CAP) {
            $insert->execute([
                ':comment_id' => $commentId,
                ':idir' => $resolvedIdir,
                ':notified_at' => null,
                ':skip_reason' => 'cap_exceeded',
            ]);
            continue;
        }

        $now = date('Y-m-d H:i:s');
        $insert->execute([
            ':comment_id' => $commentId,
            ':idir' => $resolvedIdir,
            ':notified_at' => $now,
            ':skip_reason' => null,
        ]);

        $context = array_merge($notifyContextBase, [
            'mentioned_idir' => $resolvedIdir,
            'mentioned_name' => $name,
        ]);

        require_once __DIR__ . '/email_service.php';
        triggerEmailEvent('page_feedback.mentioned', $context, [$email], $db);

        $notifyCount++;
    }
}

/**
 * Shared placeholder context for the page-feedback-mention email template.
 */
function pageFeedbackMentionContextBase(PDO $db, array $thread, array $comment): array
{
    $threadId = (int)($thread['id'] ?? 0);
    $commentId = (int)($comment['id'] ?? 0);

    $basePath = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
    $viewUrl = absoluteUrl(
        $basePath . '/feedback/thread.php?id=' . $threadId
        . ($commentId > 0 ? '#comment-' . $commentId : '')
    );

    $noteTitle = trim((string)($thread['note_title'] ?? ''));
    $noteBody = (string)($thread['note_body'] ?? '');
    $notePreview = mb_substr(trim(preg_replace('/\s+/', ' ', $noteBody) ?? ''), 0, 280);
    $title = $noteTitle !== '' ? $noteTitle : ($notePreview !== '' ? $notePreview : ('Feedback #' . $threadId));

    $commenterIdir = (string)($comment['created_by'] ?? '');
    $commenterName = $commenterIdir;
    if ($commenterIdir !== '') {
        $lookup = $db->prepare("SELECT name FROM people WHERE idir = ? COLLATE NOCASE LIMIT 1");
        $lookup->execute([$commenterIdir]);
        $commenterName = (string)($lookup->fetchColumn() ?: $commenterIdir);
    }

    $commentBody = (string)($comment['body'] ?? '');
    $commentPreview = mb_substr(trim(preg_replace('/\s+/', ' ', $commentBody) ?? ''), 0, 280);

    return [
        'thread_id'       => $threadId,
        'comment_id'      => $commentId,
        'commenter_idir'  => $commenterIdir,
        'commenter_name'  => $commenterName,
        'feedback_title'  => $title,
        'page_title'      => (string)($thread['page_title'] ?? ''),
        'page_url'        => (string)($thread['page_url'] ?? ''),
        'comment_preview' => $commentPreview,
        'view_url'        => $viewUrl,
    ];
}

/**
 * Delete a local comment authored by $userId. Mentions cascade automatically
 * via the FK. GitHub-source comments are not deletable from this side —
 * delete them on GitHub instead.
 */
function deletePageFeedbackComment(PDO $db, int $commentId, string $userId): void
{
    $stmt = $db->prepare("SELECT created_by, source FROM page_feedback_comments WHERE id = ? LIMIT 1");
    $stmt->execute([$commentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        throw new InvalidArgumentException('Comment not found.');
    }
    if (($row['source'] ?? 'local') !== 'local') {
        throw new InvalidArgumentException('GitHub-source comments must be deleted on GitHub.');
    }
    if (strcasecmp((string)$row['created_by'], $userId) !== 0) {
        throw new InvalidArgumentException('You can only delete your own comments.');
    }

    $db->prepare("DELETE FROM page_feedback_comments WHERE id = ?")->execute([$commentId]);
}

function deletePageFeedbackThread(PDO $db, int $threadId): bool
{
    $thread = getPageFeedbackThread($db, $threadId);
    if ($thread === null) {
        throw new InvalidArgumentException('Feedback thread not found.');
    }

    $stmt = $db->prepare("DELETE FROM page_feedback_threads WHERE id = :id");
    $stmt->execute([':id' => $threadId]);
    return $stmt->rowCount() > 0;
}

function setPageFeedbackStatus(PDO $db, int $threadId, string $status, string $userId, bool $pushToGitHub = true): array
{
    $thread = getPageFeedbackThread($db, $threadId);
    if ($thread === null) {
        throw new InvalidArgumentException('Feedback thread not found.');
    }

    $status = validatePageFeedbackStatus($status);
    $statusChanged = ((string)($thread['status'] ?? '')) !== $status;

    $now = date('Y-m-d H:i:s');
    $resolvedAt = in_array($status, ['closed', 'archived'], true) ? $now : null;
    $resolvedBy = in_array($status, ['closed', 'archived'], true) ? $userId : null;

    $stmt = $db->prepare("
        UPDATE page_feedback_threads
        SET status = :status,
            updated_at = :updated_at,
            resolved_at = :resolved_at,
            resolved_by = :resolved_by
        WHERE id = :id
    ");
    $stmt->execute([
        ':status' => $status,
        ':updated_at' => $now,
        ':resolved_at' => $resolvedAt,
        ':resolved_by' => $resolvedBy,
        ':id' => $threadId,
    ]);

    $updated = getPageFeedbackThread($db, $threadId) ?? [];

    // When the local status changes and the thread mirrors a GitHub
    // issue, push immediately so the issue's labels (status:<value>)
    // and open/closed state reflect the new kanban position. Failures
    // are non-fatal — the cron push will retry — and the local update
    // already persisted above.
    //
    // The GitHub service is loaded just-in-time so callers (e.g. the
    // kanban POST handler) don't have to require it themselves. A
    // top-level require here would be circular: github_service requires
    // this file. require_once inside the branch sidesteps that.
    if ($pushToGitHub && $statusChanged && (int)($updated['github_issue_number'] ?? 0) > 0) {
        require_once __DIR__ . '/page_feedback_github_service.php';
        if (isPageFeedbackGitHubEnabled()) {
            try {
                pushPageFeedbackThreadToGitHub($db, $threadId);
            } catch (Throwable $e) {
                error_log('page_feedback status push failed: ' . $e->getMessage());
            }
            $updated = getPageFeedbackThread($db, $threadId) ?? $updated;
        }
    }

    if ($statusChanged && $status === 'closed') {
        try {
            notifyPageFeedbackClosed($db, $updated, $userId);
        } catch (Throwable $e) {
            error_log('page_feedback close notify failed: ' . $e->getMessage());
        }
    }

    return $updated;
}

/**
 * Queue the "your feedback was closed" email to the thread's original submitter.
 *
 * Loaded just-in-time to avoid pulling email_service into pages that never
 * change status (tests/fixtures that omit email_templates would otherwise warn).
 */
function notifyPageFeedbackClosed(PDO $db, array $thread, string $closedBy): void
{
    $submitterIdir = trim((string)($thread['created_by'] ?? ''));
    if ($submitterIdir === '') {
        return;
    }

    $stmt = $db->prepare("SELECT idir, name, email FROM people WHERE idir = ? COLLATE NOCASE LIMIT 1");
    $stmt->execute([$submitterIdir]);
    $submitter = $stmt->fetch();
    $submitterEmail = is_array($submitter) ? trim((string)($submitter['email'] ?? '')) : '';
    if ($submitterEmail === '') {
        return;
    }

    $closerName = $closedBy;
    if ($closedBy !== '' && $closedBy !== 'github-sync') {
        $closerStmt = $db->prepare("SELECT name FROM people WHERE idir = ? COLLATE NOCASE LIMIT 1");
        $closerStmt->execute([$closedBy]);
        $closerName = (string)($closerStmt->fetchColumn() ?: $closedBy);
    } elseif ($closedBy === 'github-sync') {
        $closerName = 'GitHub';
    }

    $threadId = (int)($thread['id'] ?? 0);
    $basePath = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
    $viewUrl = absoluteUrl($basePath . '/feedback/thread.php?id=' . $threadId);
    $pageUrl = (string)($thread['page_url'] ?? '');
    $noteTitle = trim((string)($thread['note_title'] ?? ''));
    $noteBody = (string)($thread['note_body'] ?? '');
    $notePreview = mb_substr(trim(preg_replace('/\s+/', ' ', $noteBody) ?? ''), 0, 280);
    $title = $noteTitle !== '' ? $noteTitle : ($notePreview !== '' ? $notePreview : ('Feedback #' . $threadId));

    require_once __DIR__ . '/email_service.php';
    triggerEmailEvent('page_feedback.closed', [
        'submitter_email' => $submitterEmail,
        'submitter_name'  => (string)($submitter['name'] ?? $submitterIdir),
        'thread_id'       => $threadId,
        'note_title'      => $noteTitle,
        'note_preview'    => $notePreview,
        'feedback_title'  => $title,
        'page_title'      => (string)($thread['page_title'] ?? ''),
        'page_url'        => $pageUrl,
        'closed_by'       => $closerName,
        'view_url'        => $viewUrl,
        'github_issue_url' => (string)($thread['github_issue_url'] ?? ''),
    ], [], $db);
}
