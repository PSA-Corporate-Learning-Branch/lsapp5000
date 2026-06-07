<?php

/**
 * Calendar subscription token service.
 *
 * Per-user, revocable bearer tokens for the public iCal class feed. These
 * replace the old practice of embedding IDIR/network credentials in the
 * subscription URL (see documentation/ical-subscribe.php). A token is a
 * 256-bit random value shown to its owner exactly once; only its sha256 hash
 * is stored. Validation is fail-closed: unknown, revoked, expired, or
 * inactive-person tokens all resolve to null (callers return a uniform 404).
 *
 * Business logic only — these functions never echo, redirect, or exit.
 */

require_once __DIR__ . '/config.php';

/**
 * Allowed feed scopes: the whole-org firehose, or a single course/team.
 * There is no per-person scope — every feed is shared, org-wide content.
 */
function calendarTokenIsValidScope(string $scope): bool
{
    return $scope === 'firehose'
        || preg_match('/^course:[A-Za-z0-9_-]+$/', $scope) === 1
        || preg_match('/^team:[A-Za-z0-9_-]+$/', $scope) === 1;
}

/**
 * Issue a new token for a person. Returns the one-time plaintext alongside the
 * new row id; the plaintext is never recoverable afterwards.
 *
 * @param string|null $expiresInterval SQLite datetime modifier (e.g. '+12 months'),
 *                                      or null for a token that never expires.
 * @return array{id:int, plaintext:string, scope:string, expires_at:?string}
 */
function calendarTokenGenerate(
    PDO $db,
    int $personId,
    string $scope = 'firehose',
    ?string $label = null,
    ?string $expiresInterval = '+12 months'
): array {
    if (!calendarTokenIsValidScope($scope)) {
        throw new InvalidArgumentException("Invalid calendar feed scope: {$scope}");
    }

    $plaintext = bin2hex(random_bytes(32)); // 64 hex chars, 256 bits
    $hash = hash('sha256', $plaintext);

    $expiresAt = null;
    if ($expiresInterval !== null) {
        $stmt = $db->prepare("SELECT datetime('now', 'localtime', :interval)");
        $stmt->execute([':interval' => $expiresInterval]);
        $expiresAt = $stmt->fetchColumn() ?: null;
    }

    if ($label !== null) {
        $label = sanitizeText(trim($label));
        if ($label === '') {
            $label = null;
        }
    }

    $stmt = $db->prepare("
        INSERT INTO calendar_tokens (token_hash, person_id, scope, label, expires_at)
        VALUES (:hash, :person_id, :scope, :label, :expires_at)
    ");
    $stmt->execute([
        ':hash' => $hash,
        ':person_id' => $personId,
        ':scope' => $scope,
        ':label' => $label,
        ':expires_at' => $expiresAt,
    ]);

    return [
        'id' => (int)$db->lastInsertId(),
        'plaintext' => $plaintext,
        'scope' => $scope,
        'expires_at' => $expiresAt,
    ];
}

/**
 * Active tokens for publishing the public feed artifact. Returns one row per
 * token that should currently resolve: not revoked, owner Active, not past
 * expiry. The public endpoint reads only the published artifact, so this is the
 * single place "is this token live?" is decided.
 *
 * @return array<int, array{token_hash:string, scope:string, expires_at:?string}>
 */
function calendarTokensForPublish(PDO $db): array
{
    $stmt = $db->query("
        SELECT t.token_hash, t.scope, t.expires_at
        FROM calendar_tokens t
        JOIN people p ON p.id = t.person_id
        WHERE t.revoked_at IS NULL
          AND p.status = 'Active'
          AND (t.expires_at IS NULL OR t.expires_at > datetime('now', 'localtime'))
    ");
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Revoke a token. Scoped to its owner so a person can only revoke their own.
 * Returns true if an active token was revoked.
 */
function calendarTokenRevoke(PDO $db, int $tokenId, int $personId): bool
{
    $stmt = $db->prepare("
        UPDATE calendar_tokens
        SET revoked_at = datetime('now', 'localtime')
        WHERE id = :id AND person_id = :person_id AND revoked_at IS NULL
    ");
    $stmt->execute([':id' => $tokenId, ':person_id' => $personId]);
    return $stmt->rowCount() > 0;
}

/**
 * List a person's tokens for management UI. Never returns token_hash; adds a
 * computed `active` flag (not revoked and not past expiry).
 *
 * @return array<int, array<string, mixed>>
 */
function calendarTokenList(PDO $db, int $personId): array
{
    $stmt = $db->prepare("
        SELECT id, scope, label, created_at, revoked_at, expires_at
        FROM calendar_tokens
        WHERE person_id = :person_id
        ORDER BY created_at DESC, id DESC
    ");
    $stmt->execute([':person_id' => $personId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $now = $db->query("SELECT datetime('now', 'localtime')")->fetchColumn();
    foreach ($rows as &$row) {
        $row['active'] = $row['revoked_at'] === null
            && ($row['expires_at'] === null || $row['expires_at'] > $now);
    }
    unset($row);

    return $rows;
}

/**
 * Human-readable description of a scope, for token-management UI.
 */
function calendarTokenScopeDescription(PDO $db, string $scope): string
{
    if ($scope === 'firehose') {
        return 'All classes';
    }
    if (preg_match('/^course:([A-Za-z0-9_-]+)$/', $scope, $m) === 1) {
        $stmt = $db->prepare("SELECT course_name FROM courses WHERE course_id = ?");
        $stmt->execute([$m[1]]);
        $name = $stmt->fetchColumn();
        return $name ? ('Course: ' . $name) : ('Course #' . $m[1]);
    }
    if (preg_match('/^team:(.+)$/', $scope, $m) === 1) {
        $stmt = $db->prepare("SELECT name FROM teams WHERE id = ?");
        $stmt->execute([$m[1]]);
        $name = $stmt->fetchColumn();
        return $name ? ('Team: ' . $name) : ('Team: ' . $m[1]);
    }
    return $scope;
}
