<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the shared person profile card renderer.
 *
 * createPersonProfile()/createPersonPopover() are pure string builders — values
 * in, HTML out — so these tests need no database, session, or app bootstrap.
 *
 * The escaping tests exist because the card and the popover each escape their
 * own output: if a caller ever hands the popover a pre-escaped string again,
 * names with an apostrophe or an ampersand render their entities as visible
 * text. The card and the popover must always agree.
 */
class PersonProfileServiceTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/auth.php';
        require_once __DIR__ . '/../../includes/person_profile_service.php';
    }

    /** @return list<string> Text nodes of every truncated name/title element. */
    private function truncatedText(string $html): array
    {
        preg_match_all('/text-truncate[^>]*>([^<]+)</', $html, $m);
        return array_values(array_filter(array_map('trim', $m[1]), fn($t) => $t !== ''));
    }

    public function testNameIsEscapedExactlyOnceInBothCardAndPopover(): void
    {
        $html = createPersonProfile("Siobhan O'Brien & Co", '', 'so@gov.bc.ca', 'sobrien');

        $this->assertStringContainsString('Siobhan O&#039;Brien &amp; Co', $html);
        $this->assertStringNotContainsString('&amp;#039;', $html, 'Name was escaped twice');
        $this->assertStringNotContainsString('&amp;amp;', $html, 'Ampersand was escaped twice');

        // The card and the popover render the same person: they must match.
        $rendered = $this->truncatedText($html);
        $this->assertCount(2, $rendered);
        $this->assertSame($rendered[0], $rendered[1]);
    }

    public function testTitleIsEscapedExactlyOnceInBothCardAndPopover(): void
    {
        $html = createPersonProfile('Jane Doe', 'Learning & Development <Lead>', 'jd@gov.bc.ca', 'jdoe');

        $this->assertStringContainsString('Learning &amp; Development &lt;Lead&gt;', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html, 'Title was escaped twice');
        $this->assertStringNotContainsString('&amp;lt;', $html, 'Title was escaped twice');
    }

    public function testNullOptionalFieldsRenderWithoutError(): void
    {
        // partner_view.php LEFT JOINs people, so a contact with no linked person
        // row yields NULL for idir, title and profile_image.
        $html = createPersonProfile('Jane Doe', null, 'jane@example.org', null, null);

        $this->assertStringContainsString('Jane Doe', $html);
        $this->assertStringNotContainsString('profile-image.php', $html, 'No avatar URL without an idir');
    }

    public function testNoPopoverWhenNeitherEmailNorIdirIsKnown(): void
    {
        $html = createPersonProfile('Jane Doe', 'Advisor');

        $this->assertStringNotContainsString('popover', $html);
        $this->assertStringNotContainsString('popovertarget', $html);
        $this->assertStringContainsString('Jane Doe', $html);
    }

    public function testPopoverIdMatchesTheButtonThatOpensIt(): void
    {
        $html = createPersonProfile('Jane Doe', 'Advisor', 'jd@gov.bc.ca', 'jdoe');

        $this->assertSame(1, preg_match('/popovertarget="(pop-[^"]+)"/', $html, $target));
        $this->assertStringContainsString('<div popover id="' . $target[1] . '"', $html);
    }

    public function testTeamsLinkOnlyForGovAddressesAndIsUrlEncoded(): void
    {
        $gov = createPersonProfile('Jane Doe', '', 'jane.doe@gov.bc.ca', 'jdoe');
        $this->assertStringContainsString('teams.microsoft.com', $gov);
        $this->assertStringContainsString('users=jane.doe%40gov.bc.ca', $gov);

        $external = createPersonProfile('Jane Doe', '', 'jane@example.org', 'jdoe');
        $this->assertStringNotContainsString('teams.microsoft.com', $external);
    }

    public function testMalformedEmailIsNotRenderedAsAMailtoLink(): void
    {
        $html = createPersonProfile('Jane Doe', '', 'not-an-email', 'jdoe');

        $this->assertStringNotContainsString('mailto:', $html);
    }

    /**
     * #456: the card's action slot carried `d-none d-xl-inline`, so the Claim
     * button on an assigned change request was unreachable below 1200px. The
     * slot holds actions as well as decorative badges, so nothing in this
     * component may be hidden by viewport width.
     */
    public function testActionSlotIsNeverHiddenByViewportWidth(): void
    {
        $html = createPersonProfile(
            'Jane Doe',
            'Advisor',
            'jd@gov.bc.ca',
            'jdoe',
            '',
            '<button type="submit">Claim</button>',
            '<span class="badge">Developer</span>'
        );

        $this->assertStringContainsString('<button type="submit">Claim</button>', $html);
        $this->assertStringNotContainsString(
            'd-none',
            $html,
            'A responsive-hide class here makes the action slot unreachable on narrow viewports (#456)'
        );
        $this->assertStringNotContainsString(
            'visually-hidden',
            $html,
            'The action slot must stay reachable, not just present in the DOM (#456)'
        );
    }

    public function testAdditionalMarkupIsPlacedInCardAndPopover(): void
    {
        $html = createPersonProfile(
            'Jane Doe',
            '',
            'jd@gov.bc.ca',
            'jdoe',
            '',
            '<button id="claim-button">Claim</button>',
            '<span class="badge">Developer</span>'
        );

        $this->assertStringContainsString('<button id="claim-button">Claim</button>', $html);
        $this->assertStringContainsString('<span class="badge">Developer</span>', $html);
    }
}
