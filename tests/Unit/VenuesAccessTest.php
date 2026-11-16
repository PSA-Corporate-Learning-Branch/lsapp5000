<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Pins the access levels of the venues sub-app (#564).
 *
 * Browsing and viewing venues is open to any signed-in user; adding, editing,
 * and (de)activating them is admin — the RBAC table's "Admin: Edit courses,
 * classes, people, taxonomy, ..." row. Permanent deletion stays with the
 * super-only delete harness (delete.php, type=venue) and is not part of this
 * sub-app.
 *
 * Asserts against the real source via buildAccessSiteMap() (pure filesystem +
 * string classification), so the levels are pinned rather than merely current.
 * PartnersAccessTest and ContentInventoryAccessTest use the same pattern.
 */
class VenuesAccessTest extends TestCase
{
    /** @var array<string, array{path:string, kind:string, access:string, badge:string, notes:array<int,string>}> */
    private static array $pages = [];

    /** @var array<string, array{path:string, kind:string, access:string, badge:string, notes:array<int,string>}> */
    private static array $rootPages = [];

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/sitemap_service.php';

        $map = buildAccessSiteMap(dirname(__DIR__, 2));
        foreach ($map['groups'] as $group) {
            foreach ($group['pages'] as $page) {
                if ($group['key'] === 'venues') {
                    self::$pages[$page['path']] = $page;
                } elseif ($group['key'] === 'root') {
                    self::$rootPages[$page['path']] = $page;
                }
            }
        }
    }

    public function testTheGroupWasActuallyScanned(): void
    {
        $this->assertNotEmpty(self::$pages, 'No venues pages were scanned — is the sitemap group registered?');
        foreach (['index.php', 'view.php', 'create.php', 'edit.php', 'set-active.php'] as $file) {
            $this->assertArrayHasKey('venues/' . $file, self::$pages);
        }
    }

    public function testBrowseAndViewAreOpenToAnySignedInUser(): void
    {
        $this->assertSame('user', self::$pages['venues/index.php']['kind']);
        $this->assertSame('user', self::$pages['venues/view.php']['kind']);
    }

    public function testWritePagesRequireAdmin(): void
    {
        foreach (['create.php', 'edit.php', 'set-active.php'] as $file) {
            $this->assertSame('admin', self::$pages['venues/' . $file]['kind'], "venues/{$file} must require admin");
        }
    }

    public function testFormPartialIsAFragment(): void
    {
        $this->assertSame('fragment', self::$pages['venues/includes/_form.php']['kind'] ?? null);
    }

    public function testLegacyRootUrlsAreRedirectShims(): void
    {
        // Old bookmarks and links keep working; the shims carry no auth of their
        // own because the pages they forward to enforce it.
        $this->assertSame('infra', self::$rootPages['venues.php']['kind'] ?? null);
        $this->assertSame('infra', self::$rootPages['venue.php']['kind'] ?? null);
    }

    public function testNoPageIsUnguarded(): void
    {
        $this->assertNotEmpty(self::$pages);
        foreach (self::$pages as $path => $page) {
            $this->assertNotSame('unguarded', $page['kind'], "{$path} has no access guard");
        }
    }
}
