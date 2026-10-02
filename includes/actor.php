<?php

/**
 * The authenticated person an action is performed by (#509).
 *
 * Business operations take an Actor instead of reading the session, so the
 * inputs that decide a permission are visible in the signature and the
 * operation runs in a test (or a CLI tool, or a future controller) without a
 * request. Build it at the request boundary from trusted authentication data
 * — never from submitted fields.
 */
final class Actor
{
    public function __construct(
        public readonly string $idir,
        public readonly int $personId,
        public readonly int $roleLevel,
    ) {
    }

    /**
     * Build from a people row, as cached in $_SESSION['user_data'] by
     * isAuthenticated() — which re-reads it from the database once per request
     * (#471), so a demotion takes effect immediately.
     *
     * @param array<string, mixed> $user
     */
    public static function fromUserRow(array $user): self
    {
        return new self((string)$user['idir'], (int)$user['id'], (int)($user['role_level'] ?? 0));
    }

    public function isAdmin(): bool
    {
        return $this->roleLevel >= 1;
    }
}
