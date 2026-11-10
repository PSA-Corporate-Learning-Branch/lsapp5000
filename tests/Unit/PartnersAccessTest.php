<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Pins the access levels of the partners admin area (#463).
 *
 * The area requires no more than admin (role_level >= 1) — the same ceiling
 * decided for Content Inventory in #426, and what CLAUDE.md's RBAC table has
 * always said ("Admin: Edit courses, classes, people, taxonomy, teams,
 * partners, ...").
 *
 * The bug this pins was invisible in review: `partners/index.php` read
 *
 *     $isAdmin = isSuperUser();
 *
 * so a variable named for level 1 carried level 2, and every one of the 17
 * things it gated — including the Requests tab — silently required super. An
 * admin asking for ?tab=requests was bounced back to the default tab with no
 * message. Reported by a real admin who could not see the tab.
 *
 * Asserts against the *real* source files via buildAccessSiteMap(), which is
 * pure filesystem + string classification, so no database or app bootstrap is
 * needed. settings/sitemap.php derives access live, so without a test like this
 * the levels are merely current rather than pinned.
 */
class PartnersAccessTest extends TestCase
{
    /** @var array<string, array{path:string, kind:string, access:string, badge:string, notes:array<int,string>}> */
    private static array $pages = [];

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/sitemap_service.php';

        $map = buildAccessSiteMap(dirname(__DIR__, 2));
        foreach ($map['groups'] as $group) {
            if ($group['key'] !== 'partners') {
                continue;
            }
            foreach ($group['pages'] as $page) {
                self::$pages[$page['path']] = $page;
            }
        }
    }

    public function testTheGroupWasActuallyScanned(): void
    {
        // Guards every assertion below against silently passing on an empty set
        // if the sitemap group key or directory is ever renamed.
        $this->assertNotEmpty(self::$pages, 'No partners pages were scanned.');
        $this->assertArrayHasKey('partners/index.php', self::$pages);
        $this->assertArrayHasKey('partners/aliases.php', self::$pages);
    }

    public function testNoPageRequiresSuper(): void
    {
        $super = [];
        foreach (self::$pages as $path => $page) {
            if ($page['kind'] === 'super') {
                $super[] = $path;
            }
        }

        $this->assertSame(
            [],
            $super,
            'The partners area must require no more than admin (#463); these pages are super-gated: '
                . implode(', ', $super)
        );
    }

    /**
     * The page itself is deliberately reachable by any signed-in user — a
     * non-admin gets a read-only list forced to active partners
     * (partners/index.php: `if (!$isAdmin) { $statusFilter = 'active'; }`).
     * What must NOT be reachable is anything that acts, so the invariant is
     * that every page carries an in-page admin gate rather than that the page
     * is closed.
     *
     * An earlier draft of this test asserted the opposite and was wrong about
     * the design; it is recorded here so nobody "fixes" the browse mode away.
     */
    public function testEveryPageGatesItsActionsBehindAdmin(): void
    {
        $ungated = [];
        foreach (self::$pages as $path => $page) {
            if ($page['kind'] === 'fragment') {
                continue;
            }
            // Dedicated admin workflows may gate the whole page with requireAuth(1).
            if ($page['kind'] !== 'admin' && !in_array('admin-only actions inside', $page['notes'], true)) {
                $ungated[] = $path;
            }
        }

        $this->assertSame(
            [],
            $ungated,
            'Every partners page must gate its actions behind admin; these do not: '
                . implode(', ', $ungated)
        );
    }

    /**
     * The point of #463: nothing in the area may quietly demand level 2.
     */
    public function testNoPageHasSuperOnlyActionsInside(): void
    {
        $super = [];
        foreach (self::$pages as $path => $page) {
            if (in_array('super-only actions inside', $page['notes'], true)) {
                $super[] = $path;
            }
        }

        $this->assertSame(
            [],
            $super,
            'Admin is the ceiling for the partners area (#463); these still have super-only actions: '
                . implode(', ', $super)
        );
    }

    /**
     * The specific misnaming that caused #463. A variable called $isAdmin
     * holding isSuperUser() reads as correct and behaves as super, so pin the
     * source directly rather than trusting the name.
     */
    public function testIsAdminIsNotSecretlySuper(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 2) . '/partners/index.php');

        $this->assertStringNotContainsString(
            '$isAdmin = isSuperUser()',
            $source,
            'partners/index.php must not assign isSuperUser() to a variable named $isAdmin (#463)'
        );
    }
}
