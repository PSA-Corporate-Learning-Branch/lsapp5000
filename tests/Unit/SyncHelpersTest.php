<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Characterization + contract tests for sync/includes/sync_helpers.php.
 *
 * These pin the behaviour of the pure helpers extracted from the procedural
 * sync scripts (process.php, elm-course-sync.php) so the strict-types/typing
 * pass provably changes no behaviour. formatSyncChangeValue() additionally
 * guards the strlen()-on-int fatal that declare(strict_types=1) would expose
 * in elm-course-sync.php's logSyncFieldChange().
 */
class SyncHelpersTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../sync/includes/sync_helpers.php';
    }

    public function testGenerateSlug(): void
    {
        $this->assertSame('hello-world', generateSlug('Hello World!'));
        $this->assertSame('a-b-c', generateSlug('A & B  C'));
        $this->assertSame('already-a-slug', generateSlug('already-a-slug'));
        $this->assertSame('trimmed', generateSlug('---Trimmed---'));
        $this->assertSame('', generateSlug('!!!'));
    }

    public function testNormalizeDeliveryMethod(): void
    {
        $this->assertSame('', normalizeDeliveryMethod(''));
        $this->assertSame('', normalizeDeliveryMethod(null));
        $this->assertSame('', normalizeDeliveryMethod('   '));
        $this->assertSame('Curated Pathway', normalizeDeliveryMethod('A Curated Pathway'));
        $this->assertSame('Virtual', normalizeDeliveryMethod('Online session'));
        $this->assertSame('Virtual', normalizeDeliveryMethod('Virtual Webinar')); // virtual checked before webinar
        $this->assertSame('eLearning', normalizeDeliveryMethod('Moodle course'));
        $this->assertSame('Classroom', normalizeDeliveryMethod('In-person class'));
        $this->assertSame('Webinar', normalizeDeliveryMethod('Live Webinar'));
        $this->assertSame('Blended', normalizeDeliveryMethod('Blended delivery'));
        $this->assertSame('Mystery Mode', normalizeDeliveryMethod('mystery mode'));
    }

    public function testConvertDeliveryMethod(): void
    {
        $this->assertSame('', convertDeliveryMethod(''));
        $this->assertSame('', convertDeliveryMethod(null));
        $this->assertSame('Curated Pathway', convertDeliveryMethod('Curated Pathway X'));
        $this->assertSame('Webinar', convertDeliveryMethod('Virtual Webinar')); // webinar checked before virtual here
        $this->assertSame('Virtual', convertDeliveryMethod('Virtual classroom'));
        $this->assertSame('eLearning', convertDeliveryMethod('Self-Paced eLearning'));
        $this->assertSame('Blended', convertDeliveryMethod('Blended'));
        $this->assertSame('Some Other', convertDeliveryMethod('some other'));
    }

    public function testTrimAll(): void
    {
        // Quirk preserved from the original: the regex range [\x00-\x20] collapses
        // control/space runs to a single space, but the trim() charlist is the
        // *literal* string "\x00-\x20" (no actual space char), so leading/trailing
        // spaces produced by the collapse are NOT stripped. Characterized, not fixed.
        $this->assertSame(' a b ', trim_all('  a   b  '));
        $this->assertSame('a b', trim_all("a\t\t\nb"));
        $this->assertSame('one two three', trim_all('one     two   three'));
    }

    public function testHasFieldChangedIsStrict(): void
    {
        $this->assertFalse(hasFieldChanged(1, 1));
        $this->assertFalse(hasFieldChanged(null, null));
        $this->assertFalse(hasFieldChanged('x', 'x'));
        $this->assertTrue(hasFieldChanged(1, '1'));   // int vs string — strict
        $this->assertTrue(hasFieldChanged(null, 0));
        $this->assertTrue(hasFieldChanged('a', 'b'));
    }

    public function testFormatSyncChangeValueHandlesNativeTypesWithoutFatal(): void
    {
        // The fix: ints/floats must not reach strlen() raw (strict_types fatal).
        $this->assertSame('(null)', formatSyncChangeValue(null));
        $this->assertSame('5', formatSyncChangeValue(5));
        $this->assertSame('1.5', formatSyncChangeValue(1.5));
        $this->assertSame('hello', formatSyncChangeValue('hello'));
    }

    public function testFormatSyncChangeValueTruncatesLongStrings(): void
    {
        $long = str_repeat('x', 150);
        $out = formatSyncChangeValue($long);
        $this->assertSame(100, strlen($out));
        $this->assertStringEndsWith('...', $out);
        $this->assertSame(str_repeat('x', 97) . '...', $out);
    }
}
