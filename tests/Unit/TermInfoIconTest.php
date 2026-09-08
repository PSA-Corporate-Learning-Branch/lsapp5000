<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * termInfoIcon() — the per-term description popover (#450).
 */
class TermInfoIconTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 2) . '/includes/config.php';
        require_once dirname(__DIR__, 2) . '/includes/helpers.php';
    }

    /**
     * Callers render over a mixed set of terms — some taxonomies have a blank
     * description — so a missing description must produce nothing at all
     * rather than an icon that opens an empty box.
     */
    public function testBlankDescriptionRendersNothing(): void
    {
        $this->assertSame('', termInfoIcon('Leadership', ''));
        $this->assertSame('', termInfoIcon('Leadership', '   '));
    }

    public function testRendersATriggerAndAPopoverWiredTogether(): void
    {
        $html = termInfoIcon('Leadership', 'Practising leadership skills.');

        preg_match('/popovertarget="([^"]+)"/', $html, $trigger);
        preg_match('/<span popover id="([^"]+)"/', $html, $target);

        $this->assertNotEmpty($trigger, 'needs a popovertarget button');
        $this->assertNotEmpty($target, 'needs a popover element');
        $this->assertSame($trigger[1], $target[1], 'trigger must point at its own popover');
    }

    /** Two icons on one page must not share an id, or one hijacks the other. */
    public function testEachIconGetsAUniqueId(): void
    {
        preg_match('/popovertarget="([^"]+)"/', termInfoIcon('A', 'first'), $a);
        preg_match('/popovertarget="([^"]+)"/', termInfoIcon('B', 'second'), $b);

        $this->assertNotSame($a[1], $b[1]);
    }

    /**
     * Thirty-seven buttons all announcing "Get help" is an unusable screen
     * reader list; each must name its own term.
     */
    public function testAccessibleNameNamesTheTerm(): void
    {
        $this->assertStringContainsString('aria-label="About Leadership"', termInfoIcon('Leadership', 'Text.'));
    }

    /**
     * The no-Popover-API tier: the description is also in title, so it still
     * appears on hover when the button itself is inert.
     */
    public function testDescriptionIsAlsoInTitleForTheNoPopoverFallback(): void
    {
        $html = termInfoIcon('Leadership', 'Practising leadership skills.');
        $this->assertStringContainsString('title="Practising leadership skills."', $html);
    }

    /**
     * doc-help.js rewrites button[data-doc-help-url] into a link to the docs.
     * With no docs page there is nothing to link to, so the attribute must be
     * absent or the fallback would produce a dead href="#".
     */
    public function testCarriesNoDocHelpUrlWhenThereIsNoDocsPage(): void
    {
        $html = termInfoIcon('Leadership', 'Text.');

        $this->assertStringNotContainsString('data-doc-help-url', $html);
        $this->assertStringNotContainsString('Read the full guide', $html);
    }

    /** With a docs page, the popover offers a link and the JS fallback can use it. */
    public function testDocsPageAddsALinkAndTheFallbackAttribute(): void
    {
        $html = termInfoIcon('Leadership', 'Text.', 'docs/guides/admin/taxonomy.md');

        $this->assertStringContainsString('Read the full guide', $html);
        $this->assertStringContainsString('data-doc-help-url', $html);
        $this->assertStringContainsString('path=docs%2Fguides%2Fadmin%2Ftaxonomy.md', $html);
    }

    /** The link leaves the filter page, so it must be a safe new-tab link. */
    public function testDocsLinkOpensSafelyInANewTab(): void
    {
        $html = termInfoIcon('Leadership', 'Text.', 'docs/guides/courses.md');

        $this->assertStringContainsString('target="_blank"', $html);
        $this->assertStringContainsString('rel="noopener"', $html);
    }

    /**
     * The glyph follows the promise: a "?" implies somewhere to go, so it is
     * used only when a docs page backs it. A description with nothing further
     * to read gets a plain "i".
     */
    public function testGlyphFollowsWhetherThereIsAGuideBehindIt(): void
    {
        $this->assertStringContainsString('bi-info-circle', termInfoIcon('Leadership', 'Text.'));
        $this->assertStringNotContainsString('bi-question-circle', termInfoIcon('Leadership', 'Text.'));

        $withDoc = termInfoIcon('Leadership', 'Text.', 'docs/guides/courses.md');
        $this->assertStringContainsString('bi-question-circle', $withDoc);
        $this->assertStringNotContainsString('bi-info-circle', $withDoc);
    }

    /** type="button" — the icon lives inside the filter form and must not submit it. */
    public function testTriggerNeverSubmitsTheSurroundingForm(): void
    {
        $this->assertStringContainsString('type="button"', termInfoIcon('Leadership', 'Text.'));
    }

    public function testTermAndTextAreEscaped(): void
    {
        $html = termInfoIcon('A & B <x>', 'Quote " and <script>alert(1)</script>');

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&amp;', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }
}
