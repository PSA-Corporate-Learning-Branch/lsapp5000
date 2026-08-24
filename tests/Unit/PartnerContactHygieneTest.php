<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Issue #453 phase 1 / #69: partner_contacts carries legacy import artefacts
 * that have to go before the table can become an identity source.
 *
 * The placeholder rows are the load-bearing case, but an absent IDIR alone is
 * not a placeholder: real external partner contacts can be identified by name
 * and email. Both the hygiene tool and the backfill depend on identifying them
 * the same way, which is why the predicate lives in the service.
 */
class PartnerContactHygieneTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/partner_service.php';
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function placeholderProvider(): array
    {
        return [
            'unknown name' => [['idir' => 'jsmith', 'email' => 'a@gov.bc.ca', 'name' => 'Unknown']],
            'no identifier' => [['idir' => '', 'email' => '', 'name' => 'Real Person']],
            'invalid email without idir' => [['idir' => '', 'email' => 'not-an-email', 'name' => 'Real Person']],
            'empty name' => [['idir' => 'jsmith', 'email' => 'a@gov.bc.ca', 'name' => '']],
            'missing keys entirely' => [[]],
        ];
    }

    /**
     * @dataProvider placeholderProvider
     * @param array<string, string> $contact
     */
    public function testPlaceholdersAreDetected(array $contact): void
    {
        $this->assertTrue(isPlaceholderPartnerContact($contact));
    }

    public function testRealContactIsNotAPlaceholder(): void
    {
        $this->assertFalse(isPlaceholderPartnerContact([
            'idir' => 'tgarneau',
            'email' => 'Tanya.Garneau@gov.bc.ca',
            'name' => 'Tanya Garneau',
        ]));
    }

    /**
     * No IDIR is a supported external-contact identity when name and email are
     * present. The legacy "unknown" marker means the same thing.
     */
    public function testContactWithoutIdirIsNotAPlaceholderWhenEmailIdentifiesThem(): void
    {
        foreach (['', '   ', 'unknown', 'UNKNOWN'] as $idir) {
            $this->assertFalse(isPlaceholderPartnerContact([
                'idir' => $idir,
                'email' => 'external.partner@example.org',
                'name' => 'External Partner',
            ]));
        }
    }

    public function testUsableIdirIsEnoughWhenLegacyEmailIsUnknown(): void
    {
        $this->assertFalse(isPlaceholderPartnerContact([
            'idir' => 'tescolleague',
            'email' => 'unknown@gov.bc.ca',
            'name' => 'TES Colleague',
        ]));
    }

    /**
     * An uppercase IDIR is NOT a placeholder — that was #445's misdiagnosis, and
     * treating those rows as junk would delete real partner administrators.
     */
    public function testUppercaseIdirIsNotAPlaceholder(): void
    {
        $this->assertFalse(isPlaceholderPartnerContact([
            'idir' => 'TGARNEAU',
            'email' => 'Tanya.Garneau@gov.bc.ca',
            'name' => 'Tanya Garneau',
        ]));
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    public static function addedAtProvider(): array
    {
        return [
            'already sql form' => ['2026-08-18 15:06:22', '2026-08-18 15:06:22'],
            'iso 8601 with Z' => ['2025-03-07T19:34:32Z', '2025-03-07 19:34:32'],
            'iso 8601 midnight' => ['2025-06-16T00:00:00Z', '2025-06-16 00:00:00'],
            'null stays null' => [null, null],
            'empty stays null' => ['', null],
            'unparseable stays untouched' => ['not a date', 'not a date'],
        ];
    }

    /**
     * @dataProvider addedAtProvider
     */
    public function testAddedAtNormalization(?string $input, ?string $expected): void
    {
        $this->assertSame($expected, normalizePartnerContactAddedAt($input));
    }

    /**
     * Normalization must not shift the instant. The legacy values carry an
     * explicit Z, and the app stores localtime — reading Z as local would move
     * every one of them by the UTC offset.
     */
    public function testIsoNormalizationPreservesTheWallClockValue(): void
    {
        $this->assertSame('2025-03-07 19:34:32', normalizePartnerContactAddedAt('2025-03-07T19:34:32Z'));
    }
}
