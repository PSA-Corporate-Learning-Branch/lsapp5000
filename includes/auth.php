<?php

/**
 * Authentication and Authorization System
 *
 * IIS Basic Authentication validates IDIR credentials entered in the browser prompt.
 * This system uses the resulting REMOTE_USER variable provided by the web server.
 * Format expected: "IDIR\username" (e.g., "IDIR\ahaggett")
 *
 * RBAC levels:
 * - Basic access: User exists in people table (required for all pages)
 * - Super user: User has Super flag set to 1 in people table
 */

require_once __DIR__ . '/db_connection.php';

function stripIdirPrefix(?string $idir): ?string
{
    if ($idir === null) {
        return null;
    }

    $idir = trim($idir);
    if ($idir === '') {
        return null;
    }

    if (stripos($idir, 'IDIR\\') === 0) {
        return substr($idir, 5);
    }

    return $idir;
}

function normalizeIdir(?string $idir): ?string
{
    $idir = stripIdirPrefix($idir);
    if ($idir === null) {
        return null;
    }

    return strtolower($idir);
}

function idirEquals(?string $left, ?string $right): bool
{
    $left = normalizeIdir($left);
    $right = normalizeIdir($right);

    return $left !== null && $right !== null && $left === $right;
}

// Use database-backed sessions for HA readiness (shared across pods)
if (session_status() !== PHP_SESSION_ACTIVE) {
    require_once __DIR__ . '/session_handler.php';
    ini_set('session.gc_maxlifetime', (string)LSAPP_SESSION_TTL);
    $sessionSecure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $sessionSecure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    try {
        $db->query("SELECT 1 FROM sessions LIMIT 0");
        $handler = new DbSessionHandler($db);
        session_set_save_handler($handler, true);
    } catch (PDOException $e) {
        // sessions table doesn't exist yet — fall back to file sessions
    }
    session_start();
}

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; font-src 'self' data:; frame-ancestors 'self'; base-uri 'self'; form-action 'self'");
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

/**
 * Get the current authenticated user from REMOTE_USER environment variable
 *
 * @return string|null The username without IDIR prefix, or null if not authenticated
 */
function getAuthenticatedUser()
{
    // In production, trust only the web-server-provided REMOTE_USER.
    $remoteUser = $_SERVER['REMOTE_USER'] ?? null;

    // Allow PHP_AUTH_USER fallback only in explicit dev/test contexts.
    if (!$remoteUser && (defined('TEST_MODE') || php_sapi_name() === 'cli-server')) {
        $remoteUser = $_SERVER['PHP_AUTH_USER'] ?? null;
    }

    // For development/testing, also check a session variable
    if (!$remoteUser && isset($_SESSION['dev_remote_user'])) {
        $remoteUser = $_SESSION['dev_remote_user'];
    }

    if (!$remoteUser) {
        return null;
    }

    $username = stripIdirPrefix($remoteUser);
    if ($username === null) {
        return null;
    }

    // Once authenticated, prefer the canonical IDIR from the people table.
    if (!empty($_SESSION['authenticated']) && isset($_SESSION['user_idir']) && idirEquals($_SESSION['user_idir'], $username)) {
        return $_SESSION['user_idir'];
    }

    return $username;
}

/**
 * Check if a user exists in the people table
 *
 * @param string $idir The IDIR username
 * @return array|false User data array or false if not found
 */
function getUserData($idir)
{
    global $db;

    $normalizedIdir = normalizeIdir($idir);
    if ($normalizedIdir === null) {
        return false;
    }

    try {
        $stmt = $db->prepare("SELECT * FROM people WHERE LOWER(idir) = :idir LIMIT 1");
        $stmt->execute([':idir' => $normalizedIdir]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        return $user ?: false;
    } catch (PDOException $e) {
        app_log('error', 'Auth error', ['error' => $e->getMessage()]);
        return false;
    }
}

/**
 * Check if the current user is authenticated
 *
 * @return bool True if authenticated, false otherwise
 */
function isAuthenticated()
{
    global $db;
    // These references live only for this PHP request, never in the session.
    // A persisted role must not authorize a request after a demotion (#471).
    static $validatedDb = null;
    static $validatedIdir = null;
    $username = getAuthenticatedUser();

    // Check if REMOTE_USER has changed (user switched)
    if (isset($_SESSION['user_idir']) && !idirEquals($_SESSION['user_idir'], $username)) {
        // User has changed, clear the session
        session_destroy();
        session_start();
        $_SESSION = [];
    }

    // Reuse the database check within this request only.
    if ($validatedDb === $db && $validatedIdir === normalizeIdir($username) &&
        isset($_SESSION['authenticated']) && $_SESSION['authenticated'] === true &&
        isset($_SESSION['user_idir']) && idirEquals($_SESSION['user_idir'], $username) &&
        array_key_exists('role_level', $_SESSION['user_data'] ?? [])) {
        return true;
    }

    if (!$username) {
        return false;
    }

    $userData = getUserData($username);
    if ($userData) {
        if (empty($_SESSION['session_hardened']) && !headers_sent()) {
            session_regenerate_id(true);
            $_SESSION['session_hardened'] = true;
        }
        // Cache authentication in session
        $_SESSION['authenticated'] = true;
        $_SESSION['user_idir'] = $userData['idir'];
        $_SESSION['user_data'] = $userData;
        $validatedDb = $db;
        $validatedIdir = normalizeIdir($username);

        // Record last access (once per session, not every page load)
        if (empty($_SESSION['last_access_recorded'])) {
            try {
                global $db;
                $db->prepare("UPDATE people SET last_accessed_at = datetime('now', 'localtime') WHERE LOWER(idir) = ?")->execute([normalizeIdir($userData['idir'])]);
                $_SESSION['last_access_recorded'] = true;
            } catch (PDOException $e) {
                // Column may not exist yet — silently skip
            }
        }

        return true;
    }

    unset($_SESSION['authenticated'], $_SESSION['user_idir'], $_SESSION['user_data']);
    return false;
}

/**
 * Get the current user's role level.
 *
 * @return int -1 if not authenticated, 0 = user, 1 = admin, 2 = super
 */
function getUserRoleLevel(): int
{
    if (!isAuthenticated()) {
        return -1;
    }
    return (int)($_SESSION['user_data']['role_level'] ?? 0);
}

/**
 * Check if the current user is at least an admin (role_level >= 1).
 *
 * @return bool True if user is an admin or super user
 */
function isAdmin(): bool
{
    return getUserRoleLevel() >= 1;
}

/**
 * Check if the current user is a super user (role_level >= 2).
 *
 * @return bool True if user is a super user, false otherwise
 */
function isSuperUser(): bool
{
    return getUserRoleLevel() >= 2;
}

/**
 * Page-feedback capabilities.
 *
 * These are the app's other front door. feedback/api.php is a JSON controller
 * and never calls requireAuth() — a redirect would break its response contract —
 * so these functions, not requireAuth(), are what gate it. They were written as
 * a bare isAuthenticated(), which asks only "is there a people row?" — exactly
 * the assumption #453 invalidates. A partner administrator holds a people row
 * and would otherwise read and write every internal feedback thread.
 *
 * Partner accounts are excluded here rather than in the controller so that every
 * caller is covered at once, including feedback/index.php, thread.php, and
 * attachments.php.
 */
function canViewPageFeedback(): bool
{
    return isAuthenticated() && !isPartnerAccount();
}

function canCreatePageFeedback(): bool
{
    return isAuthenticated() && !isPartnerAccount();
}

function canModeratePageFeedback(): bool
{
    return getUserRoleLevel() >= 1 && !isPartnerAccount();
}

function canAdminPageFeedback(): bool
{
    return getUserRoleLevel() >= 2 && !isPartnerAccount();
}

/**
 * What KIND of account the current user holds, orthogonal to role_level.
 *
 * Returns 'staff' for anyone unauthenticated or for a session cached before the
 * account_type column existed. Defaulting to 'staff' is the failure mode we
 * want: it is only ever read to *withhold* access, so an unknown value must not
 * be able to lock a legitimate staff user out of the app. Nobody carries
 * 'partner' until the #453 backfill runs, so the stale-session window is empty
 * in practice.
 */
function getAccountType(): string
{
    if (!isAuthenticated()) {
        return 'staff';
    }
    $type = $_SESSION['user_data']['account_type'] ?? 'staff';
    return in_array($type, ['staff', 'partner', 'external'], true) ? $type : 'staff';
}

/**
 * Is the current user a learning-partner administrator?
 *
 * Partner admins share the people table with everyone else (#453) so there is a
 * single identity store, but they are not internal users: requireAuth() sends
 * them to the LearningHUB rather than into the app.
 */
function isPartnerAccount(): bool
{
    return getAccountType() === 'partner';
}

/**
 * Get current user data from session
 *
 * @return array|null User data or null if not authenticated
 */
function getCurrentUser()
{
    if (!isAuthenticated()) {
        return null;
    }

    return $_SESSION['user_data'] ?? null;
}

/**
 * Require authentication for a page.
 *
 * @param bool|int $requiredLevel false/0 = any authenticated user, 1 = admin, 2/true = super
 * @return void
 */
function requireAuth(bool|int $requiredLevel = false): void
{
    if (!isAuthenticated()) {
        $username = getAuthenticatedUser();

        if ($username) {
            // User has a valid IDIR but is not in the people table — redirect to onboarding
            header('Location: ' . APP_BASE_PATH . '/onboarding.php');
            exit;
        }

        // No REMOTE_USER at all — clear stale session and show access denied
        session_destroy();
        session_start();

        showAccessDenied("Authentication Required", "You must be authenticated to access this resource. Please ensure you are logged in with your IDIR credentials.");
        exit;
    }

    // Partner administrators authenticate against the same people table as staff
    // (#453) but have no standing in the internal app — role_level 0 would
    // otherwise hand them the staff directory, teams, and the leave calendar.
    // This runs before the level check rather than alongside it: there is no
    // required level low enough for a partner to satisfy. It is the main gate but
    // NOT the only one — JSON controllers that cannot redirect gate on capability
    // functions instead (see canViewPageFeedback), so a new endpoint must go
    // through one or the other. The LearningHUB never calls requireAuth()
    // — it authenticates via hubGetAuthenticatedIdir() — so this cannot bounce
    // them out of the one app they are meant to use.
    if (isPartnerAccount()) {
        header('Location: ' . LEARNINGHUB_BASE_PATH . '/');
        exit;
    }

    // Backward compat: true = super (level 2)
    if ($requiredLevel === true) {
        $requiredLevel = 2;
    } elseif ($requiredLevel === false) {
        $requiredLevel = 0;
    }

    if ($requiredLevel > 0 && getUserRoleLevel() < $requiredLevel) {
        $levelName = match ($requiredLevel) {
            1 => 'admin',
            2 => 'super user',
            default => "level $requiredLevel",
        };
        showAccessDenied("Insufficient Privileges", "This action requires $levelName privileges.");
        exit;
    }
}

/**
 * Display an access denied page
 *
 * @param string $title Error title
 * @param string $message Error message
 * @return void
 */
function showAccessDenied($title = "Access Denied", $message = "You do not have permission to access this resource.")
{
    http_response_code(403);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?= htmlspecialchars($title) ?> - Course Management System</title>
        <script>(function(){var s=localStorage.getItem('theme');document.documentElement.setAttribute('data-bs-theme',s==='light'||s==='dark'?s:window.matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light')})()</script>
        <link href="<?= APP_BASE_PATH ?>/assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    </head>
    <body>
        <div class="container mt-5">
            <div class="row justify-content-center">
                <div class="col-md-6">
                    <div class="card border-danger">
                        <div class="card-header bg-danger text-white">
                            <h4 class="mb-0"><?= htmlspecialchars($title) ?></h4>
                        </div>
                        <div class="card-body">
                            <p class="mb-3"><?= htmlspecialchars($message) ?></p>

                            <?php if (!isAuthenticated()) : ?>
                                <div class="alert alert-info">
                                    <strong>Note:</strong> The system expects authentication via the REMOTE_USER environment variable in the format "IDIR\username".
                                </div>
                            <?php endif; ?>

                            <div class="d-flex gap-2">
                                <a href="index.php" class="btn btn-primary">Go to Home</a>
                                <button onclick="window.history.back()" class="btn btn-outline-secondary">Go Back</button>
                            </div>
                        </div>
                        <?php if (isAuthenticated()) : ?>
                            <div class="card-footer text-body-secondary">
                                Logged in as: <?= htmlspecialchars($_SESSION['user_idir'] ?? 'Unknown') ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </body>
    </html>
    <?php
}

/**
 * Development helper: Set a test REMOTE_USER
 * Only works when no actual REMOTE_USER is present
 *
 * @param string $testUser Test user in format "IDIR\username"
 * @return void
 */
function setTestUser($testUser)
{
    if (!isset($_SERVER['REMOTE_USER'])) {
        $_SESSION['dev_remote_user'] = $testUser;
    }
}

/**
 * Clear test user
 *
 * @return void
 */
function clearTestUser()
{
    unset($_SESSION['dev_remote_user']);
}

/**
 * Get authentication status information for display
 *
 * @return array Authentication status details
 */
function getAuthStatus()
{
    return [
        'authenticated' => isAuthenticated(),
        'username' => $_SESSION['user_idir'] ?? null,
        'name' => $_SESSION['user_data']['name'] ?? null,
        'role_level' => getUserRoleLevel(),
        'admin' => isAdmin(),
        'super_user' => isSuperUser(),
        'remote_user' => $_SERVER['REMOTE_USER'] ?? null,
        'dev_mode' => isset($_SESSION['dev_remote_user'])
    ];
}

/**
 * Get the display name for a person record.
 *
 * If preferred_name is set, uses it as the first name combined with last_name.
 * Otherwise falls back to Name.
 *
 * Takes optional additional parameter for shortened name.
 *
 * @param array<string> $person A person record
 * @param string        $format default 'full' name or 'short' if provided (Eg. Jane D)
 * @return string       The name to display
 */
function displayName(array $person, string $format = 'full'): string
{
    $preferred = $person['preferred_name'] ?? '';
    $lastName = $person['last_name'] ?? '';
    $fullName = $person['name'] ?? '';

    $name = $fullName;

    // If last_name isn't populated, extract it from the full name
    if (!$lastName && $fullName && str_contains($fullName, ' ')) {
        $parts = explode(' ', $fullName);
        $lastName = array_pop($parts);
    }

    if ($preferred && $lastName) {
        $name = $preferred . ' ' . $lastName;
    }

    if ($format === 'short') {
        $parts = explode(' ', $name);
        if (count($parts) < 2) {
            return $name;
        }
        $last = array_pop($parts);
        return implode(' ', $parts) . ' ' . mb_substr($last, 0, 1);
    }

    return $name ?: $person['idir'] ?? '';
}


/**
 * Render an initials-based avatar placeholder for people without a profile image.
 *
 * Generates a coloured circle with the person's initials derived from their display name.
 * The background hue is deterministic based on the name so the same person always gets
 * the same colour.
 */
function profilePlaceholder(string $name, int $size = 40): string
{
    $parts = preg_split('/\s+/', trim($name));
    $initials = '';
    if (count($parts) >= 2) {
        $initials = mb_strtoupper(mb_substr($parts[0], 0, 1) . mb_substr(end($parts), 0, 1));
    } elseif ($name !== '') {
        $initials = mb_strtoupper(mb_substr($name, 0, 2));
    }

    // Deterministic hue from name
    $hue = crc32($name) % 360;
    if ($hue < 0) {
        $hue += 360;
    }
    $bg = "hsl({$hue}, 55%, 22%)";
    $fontSize = round($size * 0.4);

    return '<span class="rounded-circle d-inline-flex align-items-center justify-content-center text-white fw-semibold" '
        . 'style="width: ' . $size . 'px; height: ' . $size . 'px; font-size: ' . $fontSize . 'px; color: #fff; background: ' . $bg . ';" '
        . 'aria-hidden="true">'
        . htmlspecialchars($initials)
        . '</span>';
}

/**
 * Generate a CSRF token for the current session
 *
 * @return string The CSRF token
 */
function generateCSRFToken()
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Verify a CSRF token
 *
 * @param string $token The token to verify
 * @return bool True if valid, false otherwise
 */
function verifyCSRFToken($token)
{
    if (empty($token) || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Require valid CSRF token for POST requests
 * Dies with 403 error if token is invalid
 *
 * @param string $token The token to verify (defaults to $_POST['csrf_token'])
 * @return void
 */
function requireCSRFToken($token = null)
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }

    if ($token === null) {
        $token = $_POST['csrf_token'] ?? '';
    }

    if (!verifyCSRFToken($token)) {
        http_response_code(403);
        header('X-LSApp-CSRF-Error: 1');
        showAccessDenied('Security Token Invalid', 'Your security token has expired or is invalid. Please go back and try again.');
        exit;
    }
}

/**
 * Get CSRF token field HTML for forms
 *
 * @return string HTML input field with CSRF token
 */
function csrfField()
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(generateCSRFToken()) . '">';
}
