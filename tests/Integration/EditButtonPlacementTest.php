<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Placement invariants for issue #60: Edit buttons live in the left sidebar on
 * pages that have one (course.php pattern), and in the upper-right of the view
 * on pages that don't.
 *
 * Sidebar pages are pinned by asserting the edit link renders inside its
 * top-of-sidebar actions block (the data-pf-anchor wrapper) and nowhere else;
 * no-sidebar pages by asserting the edit link renders before the page's main
 * detail content. newsletter_dashboard.php is covered by manual smoke only —
 * it runs on the separate newsletters database, which this harness doesn't seed.
 */
class EditButtonPlacementTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    private const SUPER = ['REMOTE_USER' => 'IDIR\\TEST002'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE people SET role_level = 2, Super = '1' WHERE IDIR = 'TEST002'");
    }

    /** Assert $needle occurs inside the anchor block (within $window chars of it), and only there. */
    private function assertInsideAnchor(string $html, string $anchor, string $needle, int $window = 1200): void
    {
        $anchorPos = strpos($html, 'data-pf-anchor="' . $anchor . '"');
        $this->assertNotFalse($anchorPos, "anchor block {$anchor} must render");

        $needlePos = strpos($html, $needle);
        $this->assertNotFalse($needlePos, "edit link {$needle} must render");
        $this->assertGreaterThan($anchorPos, $needlePos, "{$needle} must sit inside the {$anchor} block");
        $this->assertLessThan($anchorPos + $window, $needlePos, "{$needle} must sit inside the {$anchor} block, not later in the page");

        $this->assertSame(1, substr_count($html, $needle), "{$needle} must appear exactly once (old placement removed)");
    }

    public function testClassEditAndDeleteLiveInSidebarActions(): void
    {
        $html = $this->renderPage('class.php', ['id' => 'CLASS001'], [], self::SUPER);

        $this->assertInsideAnchor($html, 'class-actions', 'class_edit.php?id=CLASS001');
        $this->assertInsideAnchor($html, 'class-actions', 'delete.php?type=class');
    }

    public function testPersonEditLivesInSidebarActions(): void
    {
        $html = $this->renderPage('person.php', ['id' => 'TEST001'], [], self::SUPER);

        $this->assertInsideAnchor($html, 'person-actions', 'person_edit.php?id=TEST001');
    }

    public function testChangeRequestEditLivesInSidebarActions(): void
    {
        $this->db->exec("
            INSERT INTO courses_changes (
                changeid, courseid, category, description, scope, approval_status,
                urgent, progress, created_by_id, assign_to_id, crm_ticket_reference
            ) VALUES (
                'CHG-PLACE-060', 'COURSE001', 'Content Update', 'Placement test', 'Minor', '',
                0, 'Not Started', 1, NULL, ''
            )
        ");

        $html = $this->renderPage('course-changes/view.php', ['id' => 'CHG-PLACE-060'], [], self::SUPER);

        $this->assertInsideAnchor($html, 'change-request-actions', 'edit.php?id=CHG-PLACE-060');
    }

    public function testPartnerActionsAreHoistedAboveStats(): void
    {
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (50, 'Pilot Partner', 'pilot', 'active')");

        $html = $this->renderPage('partner_view.php', ['id' => '50'], [], self::SUPER);

        $this->assertInsideAnchor($html, 'partner-actions', 'partners/?edit=50');
        $actionsPos = strpos($html, 'data-pf-anchor="partner-actions"');
        $statsPos = strpos($html, 'data-pf-anchor="partner-stats"');
        $this->assertNotFalse($statsPos);
        $this->assertLessThan($statsPos, $actionsPos, 'actions block sits above the stats block (top of sidebar)');
    }

    public function testResourceReviewEditSitsUpperRightBeforeDetails(): void
    {
        $this->db->prepare("
            INSERT INTO resource_reviews (review_id, status, created_by, resource_type, resource_name)
            VALUES ('review-place-060', 'Draft', 'TEST002', 'Corporate catalog course', 'Placement Review')
        ")->execute();

        $html = $this->renderPage('resource-review/view.php', ['id' => 'review-place-060'], [], self::SUPER);

        $editPos = strpos($html, 'edit.php?id=review-place-060');
        $this->assertNotFalse($editPos, 'edit link must render');
        $detailsPos = strpos($html, '<strong class="text-body-secondary">Type:</strong>');
        $this->assertNotFalse($detailsPos);
        $this->assertLessThan($detailsPos, $editPos, 'edit sits in the upper-right header, before the detail rows');
    }

    public function testDevelopmentPartnerEditSitsUpperRightAboveDetailsCard(): void
    {
        $this->db->exec("INSERT INTO development_partners (id, name, status) VALUES (60, 'Dev Place Partner', 'active')");

        $html = $this->renderPage('partners-development/view.php', ['id' => '60'], [], self::SUPER);

        $editPos = strpos($html, 'data-pf-anchor="dev-partner-edit"');
        $this->assertNotFalse($editPos, 'upper-right edit anchor must render');
        $cardPos = strpos($html, '<!-- Partner Details Card -->');
        $this->assertNotFalse($cardPos);
        $this->assertLessThan($cardPos, $editPos, 'edit sits in the page header, above the details card');
    }

    public function testVenueEditSitsUpperRightAboveDetailsCard(): void
    {
        $html = $this->renderPage('venues/view.php', ['id' => '1'], [], self::SUPER);

        $editPos = strpos($html, 'data-pf-anchor="venue-actions"');
        $this->assertNotFalse($editPos, 'upper-right actions anchor must render');
        $cardPos = strpos($html, 'data-pf-anchor="venue-details"');
        $this->assertNotFalse($cardPos);
        $this->assertLessThan($cardPos, $editPos, 'edit sits in the page header, above the details card');
        $this->assertSame(1, substr_count($html, 'venues/edit.php?id=1'), 'one edit link, in the header');
    }
}
