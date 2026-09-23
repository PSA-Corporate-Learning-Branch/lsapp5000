<?php

/**
 * Site Map / Access Audit service.
 *
 * Statically derives the access requirement of every routable PHP page by
 * reading the guard each file declares for itself. Access in this app is
 * enforced per-file (there is no central route registry), so the only source
 * of truth is the code: a page's top-level requireAuth() call, or the auth
 * realm its sub-app uses. This scanner reads that source of truth directly,
 * so the resulting map cannot drift from what is actually enforced.
 *
 * Consumed by settings/sitemap.php (super-only).
 */

/**
 * Access "kinds" a page can resolve to. Each maps to a label + Bootstrap
 * badge class (colour-mode-safe -subtle variants, per project convention).
 */
const SITEMAP_KINDS = [
    // level-based (main `requireAuth()` realm, checked against people.role_level)
    'user'       => ['label' => 'Any signed-in user', 'badge' => 'bg-success-subtle text-success-emphasis border border-success-subtle', 'rank' => 0],
    'admin'      => ['label' => 'Admin',              'badge' => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle', 'rank' => 1],
    'super'      => ['label' => 'Super',              'badge' => 'bg-danger-subtle text-danger-emphasis border border-danger-subtle',   'rank' => 2],
    // other auth realms
    'review'     => ['label' => 'Any signed-in user', 'badge' => 'bg-success-subtle text-success-emphasis border border-success-subtle', 'rank' => 0],
    'partner'    => ['label' => 'Partner (LearningHUB)', 'badge' => 'bg-primary-subtle text-primary-emphasis border border-primary-subtle', 'rank' => 5],
    'public'     => ['label' => 'Public (code/token gated)', 'badge' => 'bg-info-subtle text-info-emphasis border border-info-subtle', 'rank' => 6],
    'onboarding' => ['label' => 'Pre-auth (onboarding)', 'badge' => 'bg-info-subtle text-info-emphasis border border-info-subtle',    'rank' => 6],
    // not directly routable
    'cli'        => ['label' => 'CLI only',           'badge' => 'bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle', 'rank' => 8],
    'fragment'   => ['label' => 'Fragment / include', 'badge' => 'bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle', 'rank' => 9],
    'infra'      => ['label' => 'Infrastructure',     'badge' => 'bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle', 'rank' => 9],
    // the one that matters for an audit — deliberately loud in both colour modes
    'unguarded'  => ['label' => 'No guard found',     'badge' => 'text-bg-danger',    'rank' => -1],
];

/**
 * Ordered list of route groups. Root pages first, then each sub-app.
 * `recursive` sub-apps are walked into nested directories (e.g. newsletters/api).
 *
 * @return array<int, array{key:string, dir:string, label:string, recursive:bool}>
 */
function sitemapGroups(): array
{
    return [
        ['key' => 'root', 'dir' => '', 'label' => 'Main pages (root)', 'recursive' => false],
        ['key' => 'analytics', 'dir' => 'analytics', 'label' => 'Front-end Analytics', 'recursive' => true],
        ['key' => 'audit', 'dir' => 'audit', 'label' => 'Audit Log', 'recursive' => true],
        ['key' => 'content-inventory', 'dir' => 'content-inventory', 'label' => 'Content Inventory', 'recursive' => true],
        ['key' => 'course-changes', 'dir' => 'course-changes', 'label' => 'Course Change Requests', 'recursive' => true],
        ['key' => 'documentation', 'dir' => 'documentation', 'label' => 'Documentation Hub', 'recursive' => true],
        ['key' => 'feedback', 'dir' => 'feedback', 'label' => 'Page Feedback', 'recursive' => true],
        ['key' => 'ical', 'dir' => 'ical', 'label' => 'Calendar Feed (iCal)', 'recursive' => true],
        ['key' => 'learninghub', 'dir' => 'learninghub', 'label' => 'LearningHUB (partner portal)', 'recursive' => true],
        ['key' => 'links', 'dir' => 'links', 'label' => 'Footer Links', 'recursive' => true],
        ['key' => 'newsletters', 'dir' => 'newsletters', 'label' => 'Newsletters', 'recursive' => true],
        ['key' => 'openaccess', 'dir' => 'openaccess', 'label' => 'Open Access (public courses)', 'recursive' => true],
        ['key' => 'partners', 'dir' => 'partners', 'label' => 'Partners', 'recursive' => true],
        ['key' => 'partners-development', 'dir' => 'partners-development', 'label' => 'Development Partners', 'recursive' => true],
        ['key' => 'queries', 'dir' => 'queries', 'label' => 'Saved Queries', 'recursive' => true],
        ['key' => 'resource-review', 'dir' => 'resource-review', 'label' => 'Resource Review', 'recursive' => true],
        ['key' => 'scheduling', 'dir' => 'scheduling', 'label' => 'Class Scheduling', 'recursive' => true],
        ['key' => 'settings', 'dir' => 'settings', 'label' => 'Settings', 'recursive' => true],
        ['key' => 'surveys', 'dir' => 'surveys', 'label' => 'Surveys', 'recursive' => true],
        ['key' => 'sync', 'dir' => 'sync', 'label' => 'Data Sync', 'recursive' => true],
        ['key' => 'timeoff', 'dir' => 'timeoff', 'label' => 'Leave Calendar', 'recursive' => true],
    ];
}

/**
 * Map a requireAuth() argument to a kind key.
 */
function sitemapLevelKindFromArg(string $arg): string
{
    $arg = strtolower(trim($arg));
    return match ($arg) {
        '', 'false', '0' => 'user',
        '1' => 'admin',
        'true', '2' => 'super',
        default => 'user', // unrecognised numeric/bool — treat as base auth, flagged in notes elsewhere
    };
}

/**
 * Classify a single PHP file from its source. Pure function (no filesystem),
 * so it is unit-testable.
 *
 * @return array{kind:string, notes:array<int,string>}
 */
function sitemapClassify(string $relPath, string $source): array
{
    // Production is Windows, where the directory walk yields backslash paths.
    // Every rule below matches '/', so normalise first — otherwise strtok()
    // returns the whole path as the first segment and the includes/ test never
    // fires, and real library files get reported as unguarded pages.
    $relPath = trim(str_replace('\\', '/', $relPath), '/');

    $firstSeg = strtok($relPath, '/');
    $base = basename($relPath);
    $inIncludesDir = (bool) preg_match('#(^|/)includes/#', $relPath);

    // Gather fine-grained gate signals up front; attached as notes once the
    // base access level is known (so we only flag stricter-than-page pockets).
    $hasSuperGate = str_contains($source, 'isSuperUser(');
    $hasAdminGate = str_contains($source, 'isAdmin(');
    $hasSchedFlag = (bool) preg_match('/requireSchedulingEnabled|schedulingVisibleToCurrentUser|schedulingIsEnabled/', $source);
    $hasCsrf = (bool) preg_match('/verifyCSRFToken|requireCSRFToken|reviewRequireCSRF/', $source);

    $notes = [];
    $addFineNotes = static function (string $kind) use (&$notes, $hasSuperGate, $hasAdminGate, $hasSchedFlag, $hasCsrf): void {
        $rank = SITEMAP_KINDS[$kind]['rank'] ?? 0;
        // Only note a stricter in-page gate than the page itself requires.
        if ($hasSuperGate && $rank < 2) {
            $notes[] = 'super-only actions inside';
        }
        if ($hasAdminGate && $rank < 1) {
            $notes[] = 'admin-only actions inside';
        }
        if ($hasSchedFlag) {
            $notes[] = 'feature flag: scheduling_enabled';
        }
        if ($hasCsrf) {
            $notes[] = 'CSRF-protected';
        }
    };

    // 1. CLI-only scripts (blocked from web execution by runtime_guard).
    if (str_contains($source, 'enforceCliOnly(')) {
        return ['kind' => 'cli', 'notes' => []];
    }

    // 2. The main pattern: an explicit requireAuth() guard. First match wins.
    if (preg_match('/requireAuth\s*\(\s*(true|false|[0-2]?)\s*\)/', $source, $m)) {
        $kind = sitemapLevelKindFromArg($m[1]);
        $addFineNotes($kind);
        return ['kind' => $kind, 'notes' => $notes];
    }

    // 3. Resource Review sub-app: own reviewRequireAuth() (any signed-in user).
    if (str_contains($source, 'reviewRequireAuth(')) {
        $notes[] = 'own auth realm (resource-review); edits limited to author/admin';
        if ($hasCsrf) {
            $notes[] = 'CSRF-protected';
        }
        return ['kind' => 'review', 'notes' => $notes];
    }

    // 4. LearningHUB: partner auth via partner_contacts (not the people table).
    if ($firstSeg === 'learninghub') {
        if (str_contains($source, 'hubGetAuthenticatedIdir') || str_contains($source, 'hubRequire') || str_contains($source, 'hubGetUserPartners')) {
            $notes[] = 'partner auth via partner_contacts; super override';
        } elseif (!$inIncludesDir) {
            $notes[] = 'partner-facing (verify guard)';
        }
        if ($hasCsrf) {
            $notes[] = 'CSRF-protected';
        }
        return ['kind' => $inIncludesDir ? 'fragment' : 'partner', 'notes' => $notes];
    }

    // 5. Open Access: public course pages gated by a shared access code.
    if ($firstSeg === 'openaccess') {
        return ['kind' => 'public', 'notes' => ['access-code gated (public)']];
    }

    // 6. iCal feed: public, gated by a per-user revocable bearer token.
    if ($firstSeg === 'ical') {
        return ['kind' => 'public', 'notes' => ['bearer-token gated (public)']];
    }

    // 6b. Analytics beacon collector: a write-nothing 1×1 GIF whose IIS log
    //     line is the record; public by design (may be served from NonSSO too).
    if ($relPath === 'analytics/collect.php') {
        return ['kind' => 'public', 'notes' => ['analytics beacon pixel — write-nothing (public by design)']];
    }

    // 7. Controllers/APIs guarded by a capability function rather than
    //    requireAuth() — e.g. feedback/api.php gates on canViewPageFeedback().
    //    The minimum to reach the endpoint is an authenticated user.
    if (preg_match('/can(View|Create|Moderate|Admin)PageFeedback\s*\(/', $source)) {
        $addFineNotes('user');
        if (str_contains($source, 'canModeratePageFeedback(')) {
            $notes[] = 'moderator (admin) actions inside';
        }
        if (str_contains($source, 'canAdminPageFeedback(')) {
            $notes[] = 'admin (super) actions inside';
        }
        array_unshift($notes, 'controller — capability-gated');
        return ['kind' => 'user', 'notes' => $notes];
    }

    // 8. Controllers/APIs that guard with an explicit isAuthenticated() check.
    if (preg_match('/if\s*\(\s*!\s*isAuthenticated\s*\(\s*\)\s*\)/', $source)) {
        $addFineNotes('user');
        array_unshift($notes, 'controller — isAuthenticated() guard');
        return ['kind' => 'user', 'notes' => $notes];
    }

    // 9. Public endpoints gated by a token/code in the query string
    //    (e.g. newsletters/confirm.php validates ?token=...).
    if (preg_match('/\$_GET\s*\[\s*[\'"](token|t|code|accesscode|access_code)[\'"]\s*\]/', $source)) {
        return ['kind' => 'public', 'notes' => ['token/code gated (public)']];
    }

    // 10. Onboarding: intentionally reachable before a people row exists.
    if ($base === 'onboarding.php') {
        return ['kind' => 'onboarding', 'notes' => ['handles its own pre-auth flow']];
    }

    // 11. Redirect / utility shims: no page of their own, just redirect + exit.
    if (preg_match('/header\s*\(\s*[\'"]Location:/i', $source) && str_contains($source, 'exit')) {
        return ['kind' => 'infra', 'notes' => ['redirect / utility endpoint (no auth by design)']];
    }

    // 12. Dev/config infrastructure (explicit filenames — checked before the
    //     generic partial heuristic so config.local.php isn't read as a fragment).
    if (in_array($base, ['config.local.php', 'dev_router.php'], true)) {
        return ['kind' => 'infra', 'notes' => []];
    }

    // 13. Fragments / partials under an includes/ directory.
    if ($inIncludesDir) {
        return ['kind' => 'fragment', 'notes' => ['included fragment (no guard of its own)']];
    }

    // 14. Top-level partials that never bootstrap the app (no config/auth/db
    //     include) — they render inside an already-authenticated parent page.
    if (
        !str_contains($source, 'config.php')
        && !str_contains($source, 'auth.php')
        && !str_contains($source, 'db_connection.php')
    ) {
        return ['kind' => 'fragment', 'notes' => ['included fragment (rendered by parent page)']];
    }

    // 15. A routable page with no discernible guard — the audit finding.
    return ['kind' => 'unguarded', 'notes' => ['no requireAuth() or known guard found — review']];
}

/**
 * Recursively collect *.php paths under $dir (relative to $root), skipping
 * dependency/build directories. Non-recursive mode returns only direct children.
 *
 * @return array<int, string> relative paths, sorted
 */
function sitemapCollectPhp(string $root, string $dir, bool $recursive): array
{
    $skipDirs = ['vendor', 'node_modules', '.git', '.github', '.githooks'];
    $absDir = $dir === '' ? $root : $root . '/' . $dir;
    if (!is_dir($absDir)) {
        return [];
    }

    // Windows yields backslashes here (and glob() can return mixed separators).
    // Normalise at the boundary so every downstream rule — and the path shown
    // in the UI — sees one consistent shape.
    $toRel = static fn (string $abs): string => trim(str_replace('\\', '/', substr($abs, strlen($root))), '/');

    $paths = [];
    if (!$recursive) {
        foreach (glob($absDir . '/*.php') ?: [] as $abs) {
            $paths[] = $toRel($abs);
        }
        sort($paths);
        return $paths;
    }

    $iter = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($absDir, FilesystemIterator::SKIP_DOTS),
            static function ($current) use ($skipDirs) {
                if ($current->isDir()) {
                    return !in_array($current->getFilename(), $skipDirs, true);
                }
                return str_ends_with($current->getFilename(), '.php');
            }
        )
    );
    foreach ($iter as $file) {
        if ($file->isFile()) {
            $paths[] = $toRel($file->getPathname());
        }
    }
    sort($paths);
    return $paths;
}

/**
 * Build the full site map / access audit.
 *
 * @param string|null $root Repository root (defaults to project root).
 * @return array{
 *   groups: array<int, array{key:string, label:string, pages:array<int, array{path:string, kind:string, access:string, badge:string, notes:array<int,string>}>}>,
 *   summary: array<string,int>,
 *   unguarded: array<int, string>,
 *   scanned_at: string
 * }
 */
function buildAccessSiteMap(?string $root = null): array
{
    $root = rtrim($root ?? dirname(__DIR__), '/');

    $groups = [];
    $summary = [];
    $unguarded = [];

    foreach (sitemapGroups() as $group) {
        $pages = [];
        foreach (sitemapCollectPhp($root, $group['dir'], $group['recursive']) as $rel) {
            $source = @file_get_contents($root . '/' . $rel);
            if ($source === false) {
                continue;
            }
            $result = sitemapClassify($rel, $source);
            $kind = $result['kind'];
            $meta = SITEMAP_KINDS[$kind] ?? SITEMAP_KINDS['user'];

            $pages[] = [
                'path' => $rel,
                'kind' => $kind,
                'access' => $meta['label'],
                'badge' => $meta['badge'],
                'notes' => $result['notes'],
            ];

            $summary[$kind] = ($summary[$kind] ?? 0) + 1;
            if ($kind === 'unguarded') {
                $unguarded[] = $rel;
            }
        }

        if ($pages === []) {
            continue;
        }

        // Sort within a group: unguarded first (rank -1), then by access rank, then path.
        usort($pages, static function (array $a, array $b): int {
            $ra = SITEMAP_KINDS[$a['kind']]['rank'] ?? 0;
            $rb = SITEMAP_KINDS[$b['kind']]['rank'] ?? 0;
            return [$ra, $a['path']] <=> [$rb, $b['path']];
        });

        $groups[] = ['key' => $group['key'], 'label' => $group['label'], 'pages' => $pages];
    }

    return [
        'groups' => $groups,
        'summary' => $summary,
        'unguarded' => $unguarded,
        'scanned_at' => date('Y-m-d H:i:s'),
    ];
}
