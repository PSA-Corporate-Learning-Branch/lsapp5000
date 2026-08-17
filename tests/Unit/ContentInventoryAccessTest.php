<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Pins the access levels of the Content Inventory sub-app (#426).
 *
 * The sub-app requires no more than admin (role_level >= 1) for any feature —
 * the super gates on content search, link reports and the deletion queue were
 * provisional ("super-only while the index beds in", #307 Phase 2) and are
 * gone. This asserts against the *real* source files via buildAccessSiteMap(),
 * which is pure filesystem + string classification, so no database or app
 * bootstrap is needed.
 *
 * settings/sitemap.php derives access live, so without a test like this the
 * levels are merely current rather than pinned.
 */
class ContentInventoryAccessTest extends TestCase
{
    /** @var array<string, array{path:string, kind:string, access:string, badge:string, notes:array<int,string>}> */
    private static array $pages = [];

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/sitemap_service.php';

        $map = buildAccessSiteMap(dirname(__DIR__, 2));
        foreach ($map['groups'] as $group) {
            if ($group['key'] !== 'content-inventory') {
                continue;
            }
            foreach ($group['pages'] as $page) {
                self::$pages[$page['path']] = $page;
            }
        }
    }

    public function testTheGroupWasActuallyScanned(): void
    {
        // Guards the assertions below against silently passing on an empty set
        // if the sitemap group key or directory is ever renamed.
        $this->assertNotEmpty(self::$pages, 'No content-inventory pages were scanned.');
        $this->assertArrayHasKey('content-inventory/index.php', self::$pages);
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
            'Content Inventory must require no more than admin (#426); these pages are super-gated: '
                . implode(', ', $super)
        );
    }

    public function testNoPageHidesSuperOnlyActionsInside(): void
    {
        // sitemapClassify() adds this note when it finds an isSuperUser() call
        // on a page whose own guard is looser — e.g. the approve/reject branch
        // of controller.php. An admin-level realm must have none.
        $withSuperActions = [];
        foreach (self::$pages as $path => $page) {
            if (in_array('super-only actions inside', $page['notes'], true)) {
                $withSuperActions[] = $path;
            }
        }

        $this->assertSame(
            [],
            $withSuperActions,
            'These Content Inventory pages still gate actions on isSuperUser(): '
                . implode(', ', $withSuperActions)
        );
    }

    /**
     * @dataProvider adminPageProvider
     */
    public function testPageRequiresAdmin(string $path): void
    {
        $this->assertArrayHasKey($path, self::$pages);
        $this->assertSame('admin', self::$pages[$path]['kind'], "$path should require admin");
    }

    /**
     * @return array<string, array{0:string}>
     */
    public static function adminPageProvider(): array
    {
        return [
            'content search' => ['content-inventory/search.php'],
            'link reports'   => ['content-inventory/links.php'],
            'deletion queue' => ['content-inventory/queue.php'],
        ];
    }

    /**
     * Pages open to any authenticated user stay open. #426 lowers ceilings; it
     * does not raise floors.
     *
     * @dataProvider openPageProvider
     */
    public function testPageStaysOpenToAnyAuthenticatedUser(string $path): void
    {
        $this->assertArrayHasKey($path, self::$pages);
        $this->assertSame('user', self::$pages[$path]['kind'], "$path should stay open to any authenticated user");
    }

    /**
     * @return array<string, array{0:string}>
     */
    public static function openPageProvider(): array
    {
        return [
            'dashboard'     => ['content-inventory/index.php'],
            'browse files'  => ['content-inventory/files.php'],
            'duplicates'    => ['content-inventory/duplicates.php'],
            'scan changes'  => ['content-inventory/scan-changes.php'],
            'folder detail' => ['content-inventory/folder-detail.php'],
            'export'        => ['content-inventory/export.php'],
            'controller'    => ['content-inventory/controller.php'],
        ];
    }
}
