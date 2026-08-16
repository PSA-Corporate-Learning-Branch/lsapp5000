<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the site-map / access-audit classifier.
 *
 * sitemapClassify() is a pure function (path + source string in, kind + notes
 * out), so these tests need no database or app bootstrap.
 */
class SitemapServiceTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/sitemap_service.php';
    }

    /**
     * @dataProvider levelArgProvider
     */
    public function testLevelKindFromArg(string $arg, string $expected): void
    {
        $this->assertSame($expected, sitemapLevelKindFromArg($arg));
    }

    /**
     * @return array<string, array{0:string, 1:string}>
     */
    public static function levelArgProvider(): array
    {
        return [
            'empty'    => ['', 'user'],
            'false'    => ['false', 'user'],
            'zero'     => ['0', 'user'],
            'admin'    => ['1', 'admin'],
            'super two' => ['2', 'super'],
            'super true' => ['true', 'super'],
            'whitespace admin' => [' 1 ', 'admin'],
        ];
    }

    public function testRequireAuthNoArgIsUser(): void
    {
        $r = sitemapClassify('courses.php', "<?php require '../includes/auth.php'; requireAuth();");
        $this->assertSame('user', $r['kind']);
    }

    public function testRequireAuthAdmin(): void
    {
        $r = sitemapClassify('taxonomy.php', "<?php require 'auth.php'; requireAuth(1);");
        $this->assertSame('admin', $r['kind']);
    }

    public function testRequireAuthSuperTrue(): void
    {
        $r = sitemapClassify('settings/scheduler.php', "<?php require 'auth.php'; requireAuth(true);");
        $this->assertSame('super', $r['kind']);
    }

    public function testFirstRequireAuthWins(): void
    {
        // A page guards at admin, then conditionally checks super inside.
        $src = "<?php require 'auth.php'; requireAuth(1); if (isSuperUser()) { doThing(); }";
        $r = sitemapClassify('open-access-code-manager.php', $src);
        $this->assertSame('admin', $r['kind']);
    }

    public function testSuperOnlyActionsNotedOnUserPage(): void
    {
        $src = "<?php require 'auth.php'; requireAuth(); if (isSuperUser()) { del(); } if (isAdmin()) { edit(); }";
        $r = sitemapClassify('people.php', $src);
        $this->assertSame('user', $r['kind']);
        $this->assertContains('super-only actions inside', $r['notes']);
        $this->assertContains('admin-only actions inside', $r['notes']);
    }

    public function testSuperOnlyActionsNotNotedWhenPageIsSuper(): void
    {
        // No redundant "super-only inside" note when the page itself is super.
        $src = "<?php require 'auth.php'; requireAuth(true); if (isSuperUser()) { x(); }";
        $r = sitemapClassify('verify-import.php', $src);
        $this->assertSame('super', $r['kind']);
        $this->assertNotContains('super-only actions inside', $r['notes']);
    }

    public function testCliOnlyBeatsEverything(): void
    {
        $src = "<?php require 'runtime_guard.php'; enforceCliOnly(); requireAuth(1);";
        $r = sitemapClassify('sync/process.php', $src);
        $this->assertSame('cli', $r['kind']);
    }

    public function testResourceReviewOwnAuth(): void
    {
        $src = "<?php require 'includes/auth.php'; reviewRequireAuth();";
        $r = sitemapClassify('resource-review/index.php', $src);
        $this->assertSame('review', $r['kind']);
    }

    public function testLearningHubPartnerRealm(): void
    {
        $src = "<?php require 'includes/auth.php'; \$idir = hubGetAuthenticatedIdir(); hubGetUserPartners();";
        $r = sitemapClassify('learninghub/partners/dashboard.php', $src);
        $this->assertSame('partner', $r['kind']);
    }

    public function testLearningHubIncludeIsFragment(): void
    {
        $src = "<?php // header partial";
        $r = sitemapClassify('learninghub/includes/header.php', $src);
        $this->assertSame('fragment', $r['kind']);
    }

    public function testOpenAccessIsPublic(): void
    {
        $r = sitemapClassify('openaccess/fro-101.php', "<?php // code-gated page");
        $this->assertSame('public', $r['kind']);
    }

    public function testIcalIsPublic(): void
    {
        $r = sitemapClassify('ical/feed.php', "<?php // token-gated feed");
        $this->assertSame('public', $r['kind']);
        $r = sitemapClassify('analytics/collect.php', "<?php header('Content-Type: image/gif'); echo base64_decode('x');");
        $this->assertSame('public', $r['kind']);
    }

    public function testCapabilityGuardedControllerIsUser(): void
    {
        $src = "<?php require '../includes/auth.php'; if (!canViewPageFeedback()) { die; } verifyCSRFToken(\$t);";
        $r = sitemapClassify('feedback/api.php', $src);
        $this->assertSame('user', $r['kind']);
        $this->assertContains('controller — capability-gated', $r['notes']);
    }

    public function testIsAuthenticatedControllerIsUser(): void
    {
        $src = "<?php require '../../includes/auth.php'; if (!isAuthenticated()) { exit; }";
        $r = sitemapClassify('newsletters/api/campaign_controller.php', $src);
        $this->assertSame('user', $r['kind']);
    }

    public function testTokenInQueryIsPublic(): void
    {
        $src = "<?php require 'config.php'; \$token = \$_GET['token'] ?? '';";
        $r = sitemapClassify('newsletters/confirm.php', $src);
        $this->assertSame('public', $r['kind']);
    }

    public function testOnboardingIsPreAuth(): void
    {
        $src = "<?php require 'includes/auth.php'; // no requireAuth by design";
        $r = sitemapClassify('onboarding.php', $src);
        $this->assertSame('onboarding', $r['kind']);
    }

    public function testRedirectShimIsInfra(): void
    {
        $src = "<?php require 'includes/config.php'; header('Location: /lsapp/classes.php'); exit;";
        $r = sitemapClassify('upcoming_classes.php', $src);
        $this->assertSame('infra', $r['kind']);
    }

    public function testIncludesFragment(): void
    {
        $src = "<?php require 'auth.php'; requireAuth(); // sidebar";
        // Even with a requireAuth token present, an includes/ path with no
        // requireAuth-call match still... actually requireAuth() matches here:
        $r = sitemapClassify('content-inventory/index.php', $src);
        $this->assertSame('user', $r['kind']);

        // A genuine fragment with no guard call.
        $frag = sitemapClassify('content-inventory/includes/sidebar_nav.php', "<?php // partial");
        $this->assertSame('fragment', $frag['kind']);
    }

    public function testTopLevelPartialWithoutBootstrapIsFragment(): void
    {
        // Renders inside a parent page; never requires config/auth/db itself.
        $src = "<?php /* Expected vars in scope */ ?><div>...</div>";
        $r = sitemapClassify('documentation/edit_form.php', $src);
        $this->assertSame('fragment', $r['kind']);
    }

    public function testConfigLocalIsInfraNotFragment(): void
    {
        $r = sitemapClassify('config.local.php', "<?php define('STORAGE_DIR', '/x');");
        $this->assertSame('infra', $r['kind']);
    }

    public function testUnguardedPageIsFlagged(): void
    {
        // A real page that bootstraps the app but declares no guard.
        $src = "<?php require 'includes/config.php'; require 'includes/db_connection.php'; echo 'secret';";
        $r = sitemapClassify('secret-report.php', $src);
        $this->assertSame('unguarded', $r['kind']);
    }

    // ── Path separators ────────────────────────────────────
    //
    // Production is Windows/IIS, where the directory walk yields backslash
    // paths. Every path rule here matched '/' only, so on prod $firstSeg was
    // the whole path instead of the first segment and the includes/ fragment
    // rule never fired — the site map reported four false "no guard found"
    // pages that classify correctly on any POSIX box. CI runs on Linux, so the
    // suite was green while the page it guards was wrong on the only platform
    // that serves users.

    /**
     * @dataProvider windowsPathProvider
     */
    public function testClassifiesWindowsPathsIdenticallyToPosix(string $posix, string $windows, string $expected): void
    {
        // The source MUST bootstrap. Rule 14 already lets a non-bootstrapping
        // file through as a fragment on any path, so a bare "<?php // partial"
        // passes even while the path rules are broken — which is how a test
        // here could look green while production listed these very files as
        // unguarded. Every real file below requires config.php.
        $src = "<?php\nrequire_once __DIR__ . '/../../includes/config.php';\nfunction helper() { return 1; }";
        $this->assertSame($expected, sitemapClassify($posix, $src)['kind'], "POSIX path: $posix");
        $this->assertSame($expected, sitemapClassify($windows, $src)['kind'], "Windows path: $windows");
    }

    /**
     * @return array<string, array{0:string, 1:string, 2:string}>
     */
    public static function windowsPathProvider(): array
    {
        return [
            // The four production actually reported on 2026-07-15.
            'learninghub auth include' => [
                'learninghub/includes/auth.php', 'learninghub\\includes\\auth.php', 'fragment',
            ],
            'newsletters reconfirmation include' => [
                'newsletters/includes/reconfirmation.php', 'newsletters\\includes\\reconfirmation.php', 'fragment',
            ],
            'queries helpers include' => [
                'queries/includes/query_helpers.php', 'queries\\includes\\query_helpers.php', 'fragment',
            ],
            'nested include' => [
                'content-inventory/includes/sidebar_nav.php', 'content-inventory\\includes\\sidebar_nav.php', 'fragment',
            ],
        ];
    }

    public function testFirstSegmentRealmRulesSurviveWindowsPaths(): void
    {
        // $firstSeg drives the realm rules. strtok($path, '/') on a backslash
        // path returns the ENTIRE path, so learninghub/openaccess/ical never
        // matched their realm and fell through to whatever came next.
        $hub = "<?php require 'includes/auth.php'; \$idir = hubGetAuthenticatedIdir(); hubGetUserPartners();";
        $this->assertSame('partner', sitemapClassify('learninghub/partners/dashboard.php', $hub)['kind']);
        $this->assertSame('partner', sitemapClassify('learninghub\\partners\\dashboard.php', $hub)['kind']);

        $this->assertSame('public', sitemapClassify('openaccess/fro-101.php', "<?php // code-gated")['kind']);
        $this->assertSame('public', sitemapClassify('openaccess\\fro-101.php', "<?php // code-gated")['kind']);
    }

    public function testMixedSeparatorsAreNormalised(): void
    {
        // glob() on Windows can return the pattern's separator for the parent
        // and the OS separator beneath it, so mixed paths are reachable.
        $r = sitemapClassify('learninghub/includes\\auth.php', "<?php // partial");
        $this->assertSame('fragment', $r['kind']);
    }

    public function testNoRoutablePageIsUnguarded(): void
    {
        // Access is enforced per-file — there is no central route registry — so
        // "every routable page declares a guard" is a convention held up by
        // nothing but discipline. settings/sitemap.php surfaces breaches to a
        // super user who thinks to look; this fails the build instead.
        //
        // If this test fails, the named page has no requireAuth() (or known
        // realm guard) and is reachable by anyone who can reach the host. Add
        // the guard — do not add the page to an exclusion list.
        $map = buildAccessSiteMap();

        $this->assertSame(
            [],
            $map['unguarded'],
            "Routable page(s) with no access guard:\n  - " . implode("\n  - ", $map['unguarded'])
        );
    }

    public function testBuildAccessSiteMapShape(): void
    {
        $map = buildAccessSiteMap();
        $this->assertArrayHasKey('groups', $map);
        $this->assertArrayHasKey('summary', $map);
        $this->assertArrayHasKey('unguarded', $map);
        $this->assertNotEmpty($map['groups']);
        // The live tree should classify every routable page — no orphans.
        foreach ($map['groups'] as $group) {
            $this->assertArrayHasKey('label', $group);
            $this->assertArrayHasKey('pages', $group);
            $this->assertNotEmpty($group['pages']);
            foreach ($group['pages'] as $page) {
                $this->assertArrayHasKey($page['kind'], SITEMAP_KINDS);
            }
        }
    }
}
