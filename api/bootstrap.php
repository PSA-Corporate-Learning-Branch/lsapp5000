<?php

/**
 * API Bootstrap
 *
 * Shared foundation for all API endpoints. Provides authentication (dual-mode:
 * browser session via REMOTE_USER, or Bearer token for programmatic access),
 * JSON response formatting, request parsing, query building, and rate limiting.
 *
 * Every api/*.php file starts with: require_once __DIR__ . '/bootstrap.php';
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';

// ── JSON Response Helpers ───────────────────────────────────────────────────

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

/**
 * Send a success response and exit.
 */
function apiSuccess(mixed $data, int $statusCode = 200): never
{
    http_response_code($statusCode);
    echo json_encode(['data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Send a paginated list response and exit.
 */
function apiList(array $items, int $total, int $page, int $perPage): never
{
    http_response_code(200);
    echo json_encode([
        'data' => $items,
        'meta' => [
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => (int)ceil($total / max($perPage, 1)),
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Send an error response and exit.
 */
function apiError(string $message, int $statusCode = 400, mixed $details = null): never
{
    http_response_code($statusCode);
    $body = ['error' => ['message' => $message, 'status' => $statusCode]];
    if ($details !== null) {
        $body['error']['details'] = $details;
    }
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ── Authentication ──────────────────────────────────────────────────────────

/**
 * Authenticate the request. Supports two modes:
 *
 * 1. Browser session — REMOTE_USER set by web server, session cookie present.
 *    CSRF token required on state-changing methods.
 *
 * 2. Bearer token — Authorization header with a token from api_tokens table.
 *    No CSRF required (tokens are not vulnerable to CSRF).
 *
 * Sets global $apiAuthUser (IDIR) and $apiAuthMode ('session' or 'token').
 */
$apiAuthUser = null;
$apiAuthMode = null;
$apiTokenId = null;

function apiRequireAuth(bool|int $requiredLevel = false): void
{
    global $db, $apiAuthUser, $apiAuthMode, $apiTokenId;

    // Backward compat: true = super (level 2)
    if ($requiredLevel === true) {
        $requiredLevel = 2;
    } elseif ($requiredLevel === false) {
        $requiredLevel = 0;
    }

    // Try Bearer token first
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/^Bearer\s+(\S+)$/i', $authHeader, $matches)) {
        $token = $matches[1];
        $hash = hash('sha256', $token);

        $stmt = $db->prepare("
            SELECT t.id, p.IDIR AS idir, t.expires_at, t.rate_limit, p.Super, p.role_level
            FROM api_tokens t
            JOIN people p ON p.id = t.person_id
            WHERE t.token_hash = ? AND p.Status = 'Active'
        ");
        $stmt->execute([$hash]);
        $row = $stmt->fetch();

        if (!$row) {
            apiError('Invalid or expired API token', 401);
        }
        if ($row['expires_at'] && $row['expires_at'] < date('Y-m-d H:i:s')) {
            apiError('API token has expired', 401);
        }

        $apiAuthUser = $row['idir'];
        $apiAuthMode = 'token';
        $apiTokenId = $row['id'];

        // Update last_used_at
        $db->prepare("UPDATE api_tokens SET last_used_at = datetime('now', 'localtime') WHERE id = ?")->execute([$row['id']]);

        // Rate limiting
        apiEnforceRateLimit($row['id'], $row['rate_limit'] ?: 60);

        $tokenRoleLevel = (int)($row['role_level'] ?? 0);
        if ($requiredLevel > 0 && $tokenRoleLevel < $requiredLevel) {
            $levelName = match ($requiredLevel) {
                1 => 'Admin', 2 => 'Superadmin', default => "level $requiredLevel"
            };
            apiError("$levelName access required", 403);
        }

        return;
    }

    // Fall back to browser session (REMOTE_USER)
    if (!isAuthenticated()) {
        apiError('Authentication required', 401);
    }

    $apiAuthUser = getAuthenticatedUser();
    $apiAuthMode = 'session';

    // CSRF required for state-changing methods on browser sessions
    $method = $_SERVER['REQUEST_METHOD'];
    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? '';
        if (!verifyCSRFToken($csrfToken)) {
            apiError('Invalid or missing CSRF token', 403);
        }
    }

    if ($requiredLevel > 0 && getUserRoleLevel() < $requiredLevel) {
        $levelName = match ($requiredLevel) {
            1 => 'Admin', 2 => 'Superadmin', default => "level $requiredLevel"
        };
        apiError("$levelName access required", 403);
    }
}

/**
 * Enforce rate limiting for token-based requests.
 * Sliding window: max $limit requests per 60-second window.
 */
function apiEnforceRateLimit(int $tokenId, int $limit): void
{
    global $db;

    // Atomic rate limiting using BEGIN IMMEDIATE to prevent race conditions
    try {
        $windowStart = date('Y-m-d H:i:s', time() - 60);

        $db->exec('BEGIN IMMEDIATE');

        // Clean old windows
        $db->prepare("DELETE FROM api_rate_limits WHERE window_start < ?")->execute([$windowStart]);

        // Check current count
        $stmt = $db->prepare("SELECT request_count FROM api_rate_limits WHERE token_id = ? AND window_start >= ?");
        $stmt->execute([$tokenId, $windowStart]);
        $row = $stmt->fetch();

        $currentCount = $row ? (int)$row['request_count'] : 0;

        if ($currentCount >= $limit) {
            $db->exec('COMMIT');
            header('Retry-After: 60');
            apiError('Rate limit exceeded. Max ' . $limit . ' requests per minute.', 429);
        }

        // Increment atomically within the transaction
        if ($row) {
            $db->prepare("UPDATE api_rate_limits SET request_count = request_count + 1 WHERE token_id = ? AND window_start >= ?")
                ->execute([$tokenId, $windowStart]);
        } else {
            $db->prepare("INSERT INTO api_rate_limits (token_id, window_start, request_count) VALUES (?, datetime('now', 'localtime'), 1)")
                ->execute([$tokenId]);
        }

        $db->exec('COMMIT');
    } catch (PDOException) {
        try {
            $db->exec('ROLLBACK');
        } catch (PDOException) {
            // Already rolled back or table doesn't exist
        }
    }
}

// ── Request Helpers ─────────────────────────────────────────────────────────

/**
 * Get the HTTP method (uppercase).
 */
function apiMethod(): string
{
    return strtoupper($_SERVER['REQUEST_METHOD']);
}

/**
 * Get the resource ID from query string (?id=...), or null if absent.
 */
function apiId(): ?string
{
    $id = $_GET['id'] ?? null;
    return ($id !== null && $id !== '') ? $id : null;
}

/**
 * Parse the JSON request body (for POST/PUT/PATCH).
 * Returns an associative array.
 */
function apiJsonBody(): array
{
    static $body = null;
    if ($body === null) {
        $raw = file_get_contents('php://input');
        if (($raw === '' || $raw === false) && defined('TEST_MODE') && TEST_MODE) {
            $raw = getenv('LSAPP_TEST_RAW_BODY');
        }
        $body = $raw ? (json_decode($raw, true) ?? []) : [];
    }
    return $body;
}

/**
 * Get a parameter from query string (GET) or JSON body (POST/PUT/PATCH).
 */
function apiParam(string $name, mixed $default = null): mixed
{
    if (apiMethod() === 'GET') {
        return $_GET[$name] ?? $default;
    }
    $body = apiJsonBody();
    return $body[$name] ?? $_GET[$name] ?? $default;
}

// ── Query Building Helpers ──────────────────────────────────────────────────

/**
 * Build pagination from query params.
 * Returns ['limit' => int, 'offset' => int, 'page' => int, 'per_page' => int].
 */
function apiPagination(int $maxPerPage = 100): array
{
    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = min($maxPerPage, max(1, (int)($_GET['per_page'] ?? 25)));
    return [
        'limit' => $perPage,
        'offset' => ($page - 1) * $perPage,
        'page' => $page,
        'per_page' => $perPage,
    ];
}

/**
 * Build a sort clause from query params with whitelist validation.
 * ?sort=name&order=desc
 *
 * @param array<string, string> $allowedColumns Map of param name => SQL column
 * @param string $default Default sort column (SQL)
 */
function apiSortClause(array $allowedColumns, string $default = ''): string
{
    $sort = $_GET['sort'] ?? '';
    $order = strtoupper($_GET['order'] ?? 'ASC') === 'DESC' ? 'DESC' : 'ASC';

    $column = $allowedColumns[$sort] ?? $default;
    return $column ? "ORDER BY $column $order" : '';
}

/**
 * Build WHERE conditions from query params using a whitelist.
 *
 * @param array<string, string> $allowedFilters Map of param name => SQL column
 * @return array{sql: string, params: array} SQL fragment and bound parameters
 */
function apiFilterWhere(array $allowedFilters): array
{
    $conditions = [];
    $params = [];

    foreach ($allowedFilters as $paramName => $column) {
        $value = $_GET[$paramName] ?? null;
        if ($value === null || $value === '') {
            continue;
        }

        // Support array values for IN() clauses: ?status[]=Active&status[]=Inactive
        if (is_array($value)) {
            $placeholders = [];
            foreach ($value as $i => $v) {
                $key = ":{$paramName}_{$i}";
                $placeholders[] = $key;
                $params[$key] = $v;
            }
            $conditions[] = "$column IN (" . implode(', ', $placeholders) . ")";
        } else {
            $params[":$paramName"] = $value;
            $conditions[] = "$column = :$paramName";
        }
    }

    $sql = $conditions ? 'AND ' . implode(' AND ', $conditions) : '';
    return ['sql' => $sql, 'params' => $params];
}

/**
 * Require the request method to be one of the allowed methods.
 * Sends 405 with Allow header if not.
 */
function apiRequireMethod(string ...$allowed): void
{
    $method = apiMethod();
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        apiError('Method not allowed', 405);
    }
}
