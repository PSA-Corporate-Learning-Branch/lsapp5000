<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * The courses.php filter sidebar as rendered (#450).
 */
class CoursesFilterPanelTest extends TestCase
{
    /** Renders a page in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    private function sidebar(array $get = []): string
    {
        return $this->requestPage('courses.php', $get)['body'];
    }

    /**
     * THE placement invariant. A <button> inside <label for="..."> toggles the
     * associated checkbox on every click, so an info icon nested in a label
     * would silently change the filter each time somebody read a description.
     */
    public function testNoInfoIconIsNestedInsideALabel(): void
    {
        preg_match_all('/<label\b[^>]*>.*?<\/label>/s', $this->sidebar(), $m);

        $withButtons = array_filter($m[0], fn($label) => str_contains($label, '<button'));
        $this->assertSame([], array_values($withButtons), 'a button inside a label toggles its checkbox');
    }

    /** The four flags are their own group; they are not statuses. */
    public function testStatusAndPublishingAreSeparateGroups(): void
    {
        $html = $this->sidebar();

        $this->assertStringContainsString('>Status ', $html);
        $this->assertStringContainsString('>Publishing ', $html);
    }

    /** Hard-coded descriptions reach the page. */
    public function testStatusTermsCarryDescriptions(): void
    {
        $html = $this->sidebar();

        foreach (['About Active', 'About Inactive', 'About Draft', 'About Requested'] as $label) {
            $this->assertStringContainsString('aria-label="' . $label . '"', $html);
        }
    }

    public function testPublishingTermsCarryDescriptions(): void
    {
        $html = $this->sidebar();

        foreach (['About LearningHUB', 'About Open Access', 'About Persistent', 'About GitHub'] as $label) {
            $this->assertStringContainsString('aria-label="' . $label . '"', $html);
        }
    }

    /** Taxonomy descriptions come from the database, not a hard-coded list. */
    public function testTaxonomyTermsCarryTheirDatabaseDescription(): void
    {
        $this->db->exec("UPDATE topics SET description = 'Pinned by the filter panel test.' WHERE name = 'Leadership'");

        $html = $this->sidebar();

        $this->assertStringContainsString('aria-label="About Leadership"', $html);
        $this->assertStringContainsString('Pinned by the filter panel test.', $html);
    }

    /** A term whose description is blank renders no icon at all. */
    public function testTermWithNoDescriptionGetsNoIcon(): void
    {
        $this->db->exec("UPDATE topics SET description = '' WHERE name = 'Leadership'");

        $this->assertStringNotContainsString('aria-label="About Leadership"', $this->sidebar());
    }

    /** Every popover id on the page must be unique or the triggers collide. */
    public function testPopoverIdsAreUniqueAcrossTheWholePanel(): void
    {
        preg_match_all('/<span popover id="([^"]+)"/', $this->sidebar(), $m);

        $this->assertNotEmpty($m[1]);
        $this->assertSame(count($m[1]), count(array_unique($m[1])), 'duplicate popover ids');
    }

    /** The count badge reflects what is actually selected. */
    public function testGroupCountReflectsSelection(): void
    {
        $html = $this->sidebar(['status' => ['Active', 'Inactive']]);

        $this->assertMatchesRegularExpression(
            '/>Status\s*<span class="filter-group__count">2<\/span>/',
            $html
        );
    }

    /**
     * No selection, no badge — an empty "0" on every group is noise. Checked on
     * Topics rather than Status, since Status now defaults to Active and so
     * legitimately carries a badge on a first visit.
     */
    public function testNoBadgeWhenNothingIsSelected(): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/>Topics\s*<span class="filter-group__count">/',
            $this->sidebar()
        );
    }

    /** The disclosure stays a native <details>, so it works without JavaScript. */
    public function testFilterGroupsAreNativeDetailsElements(): void
    {
        $this->assertStringContainsString('<details class="filter-group"', $this->sidebar());
    }

    /**
     * Do not remove the <summary> marker.
     *
     * Hiding it — `list-style: none`, `::marker { content: "" }`, or taking
     * <summary> off `display: list-item` (which any other display value does) —
     * makes Firefox stop announcing the expanded/collapsed state to NVDA and
     * JAWS. Mouse and keyboard still work, so the regression is invisible
     * unless you are the person who needs it.
     * https://www.matuzo.at/blog/2023/details-summary
     *
     * The panel gets its layout from .filter-group__head INSIDE the summary
     * instead, which leaves display: list-item and the marker alone.
     */
    public function testSummaryMarkerIsNotSuppressed(): void
    {
        $css = file_get_contents(dirname(__DIR__, 2) . '/assets/css/basic.css');

        // Ignore the comment block explaining why we must not do this.
        $rules = preg_replace('!/\*.*?\*/!s', '', $css);

        preg_match_all(
            '/\.filter-group[^{]*summary[^{]*\{([^}]*)\}/s',
            (string) $rules,
            $blocks
        );
        $this->assertNotEmpty($blocks[1], 'expected .filter-group summary rules to exist');

        foreach ($blocks[1] as $body) {
            $flat = str_replace(' ', '', $body);
            // list-style-position is fine — it moves the marker, it does not
            // remove it. Only the value `none` destroys the marker box.
            $this->assertStringNotContainsString('list-style:none', $flat);
            $this->assertStringNotContainsString('list-style-type:none', $flat);
            $this->assertStringNotContainsString('display:', $flat);
        }

        $this->assertStringNotContainsString('details-marker', (string) $rules);
    }

    /** The flex layout must live inside the summary, not on it. */
    public function testSummaryLayoutIsDoneByAnInnerWrapper(): void
    {
        $this->assertStringContainsString(
            '<summary><span class="filter-group__head">',
            $this->sidebar()
        );
    }

    /**
     * A capped, scrolling option list reads as a false bottom — people take the
     * cut-off as the end of the list.
     */
    public function testOptionListsAreNotCappedAndScrollable(): void
    {
        $this->assertStringNotContainsString('filter-group__body--scroll', $this->sidebar());
    }

    private function checkbox(string $html, string $id): string
    {
        preg_match('/<input[^>]*id="' . preg_quote($id, '/') . '"[^>]*>/s', $html, $m);
        $this->assertNotEmpty($m, "checkbox $id not found");
        return $m[0];
    }

    /** A first visit shows Active courses rather than everything. */
    public function testActiveIsTickedByDefault(): void
    {
        $html = $this->sidebar();

        $this->assertStringContainsString('checked', $this->checkbox($html, 'status_active'));
        foreach (['status_inactive', 'status_draft', 'status_requested'] as $id) {
            $this->assertStringNotContainsString('checked', $this->checkbox($html, $id));
        }
    }

    /**
     * The sentinel is what separates "fresh page load" from "user unticked
     * everything" — unchecked boxes submit nothing, so without it the two are
     * indistinguishable and the default would be impossible to turn off.
     */
    public function testUntickingEveryStatusIsRespected(): void
    {
        $html = $this->sidebar(['status_set' => '1']);

        $this->assertStringNotContainsString('checked', $this->checkbox($html, 'status_active'));
    }

    public function testFormCarriesTheStatusSentinel(): void
    {
        $this->assertStringContainsString(
            '<input type="hidden" name="status_set" value="1">',
            $this->sidebar()
        );
    }

    /** An explicit selection still wins over the default. */
    public function testExplicitStatusSelectionOverridesTheDefault(): void
    {
        $html = $this->sidebar(['status_set' => '1', 'status' => ['Draft']]);

        $this->assertStringContainsString('checked', $this->checkbox($html, 'status_draft'));
        $this->assertStringNotContainsString('checked', $this->checkbox($html, 'status_active'));
    }

    /** Draft is a real courses.status value and is now filterable. */
    public function testDraftIsOfferedAsAStatusFilter(): void
    {
        $this->assertStringContainsString('value="Draft"', $this->sidebar());
    }

    /**
     * The docs link is Publishing-only. Those four flags describe app
     * behaviour with a guide behind it; a taxonomy term's description is the
     * whole story, so a "read more" there would lead nowhere useful.
     */
    public function testOnlyPublishingTermsOfferADocsLink(): void
    {
        $html = $this->sidebar();

        preg_match_all('/<button[^>]*term-info-icon.*?<\/button>/s', $html, $m);
        $withDocs = array_filter($m[0], fn($b) => str_contains($b, 'data-doc-help-url'));

        $labels = array_map(
            fn($b) => preg_match('/aria-label="([^"]+)"/', $b, $x) ? $x[1] : '',
            array_values($withDocs)
        );
        sort($labels);

        $this->assertSame(
            ['About GitHub', 'About LearningHUB', 'About Open Access', 'About Persistent'],
            $labels
        );
    }

    /** Publishing gets the ? affordance; everything else gets a plain i. */
    public function testOnlyPublishingTermsUseTheQuestionGlyph(): void
    {
        preg_match_all('/<button[^>]*term-info-icon.*?<\/button>/s', $this->sidebar(), $m);

        $question = array_filter($m[0], fn($b) => str_contains($b, 'bi-question-circle'));
        $this->assertCount(4, $question);
    }
}
