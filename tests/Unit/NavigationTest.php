<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once dirname(__DIR__, 2) . '/includes/navigation.php';

/**
 * The application menu is one definition rendered twice — dropdowns in the
 * navbar, a site map in the footer (#268). Before that they were two hardcoded
 * lists that had drifted to 30 links vs 12, with no role gating in the footer.
 *
 * These tests pin the two things that keep it honest: the footer never shows a
 * link the navbar would have gated, and the menu reflects the current role.
 *
 * appNavigation() reads the session for role and app_settings for the scheduling
 * flag, so these flip $_SESSION between roles — which only works because the
 * function is deliberately not memoized.
 */
class NavigationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // app_settings.php and auth.php both reach for the connection via `global $db`.
        $GLOBALS['db'] = $this->db;
        $_SESSION = [];
        unset($_SERVER['REMOTE_USER']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['db'], $_SERVER['REMOTE_USER']);
        $_SESSION = [];
        parent::tearDown();
    }

    /**
     * Become a user at the given role level.
     *
     * Sets REMOTE_USER and clears the session so isAuthenticated() reloads the
     * people row — faking $_SESSION alone does not work, because it compares the
     * cached idir against REMOTE_USER and destroys the session when they differ.
     */
    private function actAs(int $roleLevel): void
    {
        $this->db->prepare('UPDATE people SET role_level = ? WHERE idir = ?')->execute([$roleLevel, 'TEST001']);
        $_SESSION = [];
        $_SERVER['REMOTE_USER'] = 'IDIR\\TEST001';
    }

    /** @return list<string> */
    private function sectionKeys(array $nav): array
    {
        return array_column($nav, 'key');
    }

    /** @return list<string> */
    private function allItemKeys(array $nav): array
    {
        $keys = [];
        foreach ($nav as $section) {
            foreach ($section['items'] as $item) {
                $keys[] = $item['key'];
            }
        }
        return $keys;
    }

    // ---------------- Shape ----------------

    public function testEverySectionAndItemIsWellFormed(): void
    {
        $this->actAs(2);
        foreach (appNavigation() as $section) {
            $this->assertNotSame('', $section['key'] ?? '');
            $this->assertNotSame('', $section['label'] ?? '');
            $this->assertIsBool($section['admin'] ?? null, "Section '{$section['key']}' must declare admin");
            $this->assertNotEmpty($section['items'], "Section '{$section['key']}' has no items");
            foreach ($section['items'] as $item) {
                $this->assertNotSame('', $item['key'] ?? '', 'Every item needs a key — renderers target chrome by key');
                $this->assertNotSame('', $item['label'] ?? '');
                $this->assertNotSame('', $item['href'] ?? '');
            }
        }
    }

    public function testItemKeysAreUnique(): void
    {
        // Keys drive the navbar's badge placement; a duplicate would decorate the
        // wrong link.
        $this->actAs(2);
        $keys = $this->allItemKeys(appNavigation());
        $this->assertSame(array_values(array_unique($keys)), $keys);
    }

    // ---------------- Role gating ----------------

    public function testAPlainUserGetsNoAdminSection(): void
    {
        $this->actAs(0);
        $this->assertSame(['classes', 'courses', 'colleagues', 'more'], $this->sectionKeys(appNavigation()));
    }

    public function testAnAdminGetsTheAdminSection(): void
    {
        $this->actAs(1);
        $this->assertContains('admin', $this->sectionKeys(appNavigation()));
    }

    public function testCatalogManagerIsAdminOnly(): void
    {
        $this->actAs(0);
        $this->assertNotContains('catalog-manager', $this->allItemKeys(appNavigation()));

        $this->actAs(1);
        $this->assertContains('catalog-manager', $this->allItemKeys(appNavigation()));
    }

    public function testSavedQueriesAndSettingsAreSuperOnly(): void
    {
        $this->actAs(1);
        $adminItems = $this->allItemKeys(appNavigation());
        $this->assertNotContains('queries', $adminItems);
        $this->assertNotContains('settings', $adminItems);

        $this->actAs(2);
        $superItems = $this->allItemKeys(appNavigation());
        $this->assertContains('queries', $superItems);
        $this->assertContains('settings', $superItems);
    }

    public function testTheMenuTracksTheCurrentRoleWithinOneProcess(): void
    {
        // The reason appNavigation() is not memoized: a static would answer for
        // whoever asked first and quietly hand the next caller the wrong menu.
        $this->actAs(2);
        $this->assertContains('admin', $this->sectionKeys(appNavigation()));

        $this->actAs(0);
        $this->assertNotContains('admin', $this->sectionKeys(appNavigation()), 'Stale menu — is appNavigation() memoized again?');
    }

    // ---------------- The footer contract ----------------

    public function testTheFooterNeverShowsAdminSections(): void
    {
        // The one guarantee that matters: the site map must not advertise admin
        // tooling, even to an admin.
        foreach ([0, 1, 2] as $level) {
            $this->actAs($level);
            $sections = appNavigationPublicSections();
            $this->assertSame(
                ['classes', 'courses', 'colleagues', 'more'],
                $this->sectionKeys($sections),
                "Footer leaked a section at role_level $level"
            );
            foreach ($sections as $section) {
                $this->assertFalse($section['admin']);
            }
        }
    }

    public function testTheFooterStillRespectsItemLevelGating(): void
    {
        // "Non-admin sections only" is about sections, not items: an admin-only
        // item inside a public section must still be gated, or the footer offers
        // a link that lands on access-denied.
        $this->actAs(0);
        $this->assertNotContains('catalog-manager', $this->allItemKeys(appNavigationPublicSections()));

        $this->actAs(1);
        $this->assertContains('catalog-manager', $this->allItemKeys(appNavigationPublicSections()));
    }

    public function testTheFooterIsASubsetOfTheNavbar(): void
    {
        // The site map may never invent a destination the navbar doesn't offer.
        foreach ([0, 1, 2] as $level) {
            $this->actAs($level);
            $navbar = $this->allItemKeys(appNavigation());
            foreach ($this->allItemKeys(appNavigationPublicSections()) as $key) {
                $this->assertContains($key, $navbar, "Footer offers '$key' at role_level $level but the navbar does not");
            }
        }
    }

    // ---------------- Regressions ----------------

    public function testLeaveCalendarStaysOut(): void
    {
        // It is commented out in the pre-#268 navbar (header.php:196-197), so it
        // renders for nobody. Transcribing the menu by eye would have silently
        // switched an unreleased feature back on.
        $this->actAs(2);
        $keys = $this->allItemKeys(appNavigation());
        $this->assertNotContains('timeoff', $keys);
        $this->assertNotContains('leave-calendar', $keys);
        foreach (appNavigation() as $section) {
            foreach ($section['items'] as $item) {
                $this->assertStringNotContainsString('/timeoff/', $item['href']);
            }
        }
    }

    public function testDashboardAndSearchAreNotSections(): void
    {
        // They are top-level links, not menus — a site map column holding one
        // link reads as a mistake.
        $this->actAs(2);
        $keys = $this->sectionKeys(appNavigation());
        $this->assertNotContains('dashboard', $keys);
        $this->assertNotContains('search', $keys);
    }
}
