<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/config.php';

class ValidationTest extends TestCase
{
    // ── requireFields ────────────────────────────────────────────────────

    public function testRequireFieldsAllPresent(): void
    {
        $errors = requireFields(
            ['name' => 'Alice', 'email' => 'alice@example.com'],
            ['name' => 'Name', 'email' => 'Email']
        );
        $this->assertEmpty($errors);
    }

    public function testRequireFieldsMissing(): void
    {
        $errors = requireFields(
            ['name' => '', 'email' => 'alice@example.com'],
            ['name' => 'Name', 'email' => 'Email']
        );
        $this->assertCount(1, $errors);
        $this->assertSame('Name is required.', $errors[0]);
    }

    public function testRequireFieldsMultipleMissing(): void
    {
        $errors = requireFields(
            [],
            ['name' => 'Name', 'email' => 'Email']
        );
        $this->assertCount(2, $errors);
    }

    public function testRequireFieldsWhitespaceOnly(): void
    {
        $errors = requireFields(
            ['name' => '   '],
            ['name' => 'Name']
        );
        $this->assertCount(1, $errors);
    }

    public function testRequireFieldsNullValue(): void
    {
        $errors = requireFields(
            ['name' => null],
            ['name' => 'Name']
        );
        $this->assertCount(1, $errors);
    }

    // ── validateInt ──────────────────────────────────────────────────────

    public function testValidateIntBasic(): void
    {
        $this->assertSame(42, validateInt('42'));
        $this->assertSame(0, validateInt('0'));
        $this->assertSame(-5, validateInt('-5'));
    }

    public function testValidateIntEmpty(): void
    {
        $this->assertNull(validateInt(''));
        $this->assertNull(validateInt(null));
    }

    public function testValidateIntInvalid(): void
    {
        $this->assertNull(validateInt('abc'));
        $this->assertNull(validateInt('12.5'));
    }

    public function testValidateIntBounds(): void
    {
        $this->assertSame(5, validateInt('5', 0, 10));
        $this->assertNull(validateInt('-1', 0));
        $this->assertNull(validateInt('100', null, 50));
    }

    // ── validateEmail ────────────────────────────────────────────────────

    public function testValidateEmailValid(): void
    {
        $this->assertSame('user@example.com', validateEmail('user@example.com'));
        $this->assertSame('user@example.com', validateEmail('  user@example.com  '));
    }

    public function testValidateEmailInvalid(): void
    {
        $this->assertNull(validateEmail('not-an-email'));
        $this->assertNull(validateEmail(''));
        $this->assertNull(validateEmail('@example.com'));
    }

    // ── validateUrl ──────────────────────────────────────────────────────

    public function testValidateUrlValid(): void
    {
        $this->assertSame('https://example.com', validateUrl('https://example.com'));
        $this->assertSame('http://example.com/path', validateUrl('  http://example.com/path  '));
    }

    public function testValidateUrlInvalid(): void
    {
        $this->assertNull(validateUrl(''));
        $this->assertNull(validateUrl('not-a-url'));
        $this->assertNull(validateUrl('javascript:alert(1)'));
        $this->assertNull(validateUrl('ftp://files.example.com'));
    }

    // ── validateIntRange ─────────────────────────────────────────────────

    public function testValidateIntRangeValid(): void
    {
        $errors = validateIntRange(5, 10, 'Min', 'Max');
        $this->assertEmpty($errors);
    }

    public function testValidateIntRangeNegativeMin(): void
    {
        $errors = validateIntRange(-1, 10, 'Min', 'Max');
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Min', $errors[0]);
    }

    public function testValidateIntRangeMaxLessThanMin(): void
    {
        $errors = validateIntRange(10, 5, 'Min enrollment', 'Max enrollment');
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Max enrollment', $errors[0]);
    }

    public function testValidateIntRangeZerosAreValid(): void
    {
        $errors = validateIntRange(0, 0, 'Min', 'Max');
        $this->assertEmpty($errors);
    }

    // ── csvSafe ─────────────────────────────────────────────────────────

    public function testCsvSafePrefixesFormulaCharacters(): void
    {
        $this->assertSame("\t=SUM(A1:A10)", csvSafe('=SUM(A1:A10)'));
        $this->assertSame("\t+cmd|'/C calc'!A0", csvSafe("+cmd|'/C calc'!A0"));
        $this->assertSame("\t-1+1", csvSafe('-1+1'));
        $this->assertSame("\t@SUM(A1)", csvSafe('@SUM(A1)'));
    }

    public function testCsvSafePassesThroughSafeValues(): void
    {
        $this->assertSame('', csvSafe(''));
        $this->assertSame('Hello world', csvSafe('Hello world'));
        $this->assertSame('123.45', csvSafe('123.45'));
        $this->assertSame('E:\\WebSites\\Prod\\Learning', csvSafe('E:\\WebSites\\Prod\\Learning'));
    }

    public function testCsvSafeRowAppliesToStringsOnly(): void
    {
        $row = csvSafeRow(['=danger', 42, 'safe', null, '=also bad']);
        $this->assertSame("\t=danger", $row[0]);
        $this->assertSame(42, $row[1]);
        $this->assertSame('safe', $row[2]);
        $this->assertNull($row[3]);
        $this->assertSame("\t=also bad", $row[4]);
    }
}
