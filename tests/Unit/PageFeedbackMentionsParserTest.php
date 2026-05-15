<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class PageFeedbackMentionsParserTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/page_feedback_service.php';
    }

    public function testExtractsSingleMention(): void
    {
        $this->assertSame(['alice'], extractPageFeedbackMentions('Thanks @alice for the catch.'));
    }

    public function testExtractsMultipleMentions(): void
    {
        $this->assertSame(
            ['alice', 'bob'],
            extractPageFeedbackMentions('@alice and @bob — please weigh in.')
        );
    }

    public function testDeduplicatesRepeatedMentions(): void
    {
        $this->assertSame(
            ['alice'],
            extractPageFeedbackMentions('@alice ping. @Alice again. @ALICE one more time.')
        );
    }

    public function testLowercasesMentions(): void
    {
        $this->assertSame(['ahaggett'], extractPageFeedbackMentions('cc @AHaggett'));
    }

    public function testAllowsDotsDashesUnderscoresInIdir(): void
    {
        $this->assertSame(
            ['jane.doe', 'sam_smith', 'a-b'],
            extractPageFeedbackMentions('@jane.doe @sam_smith @a-b')
        );
    }

    public function testDoesNotMatchInsideEmailAddress(): void
    {
        $this->assertSame([], extractPageFeedbackMentions('Email me at alice@example.com.'));
    }

    public function testDoesNotMatchAfterAlphanumericBoundary(): void
    {
        // Per the spec lookbehind: ` foo@bar `, `path/@file`, etc. shouldn't fire.
        $this->assertSame([], extractPageFeedbackMentions('foo@bar baz'));
    }

    public function testIgnoresEscapedMention(): void
    {
        // Markdown-style backslash escape.
        $this->assertSame([], extractPageFeedbackMentions('Literal: \\@alice (no notify)'));
    }

    public function testIgnoresMentionsInFencedCodeBlocks(): void
    {
        $body = "Heres an example:\n\n```\ngit blame @alice file.php\n```\n\nReal mention: @bob";
        $this->assertSame(['bob'], extractPageFeedbackMentions($body));
    }

    public function testIgnoresMentionsInIndentedCodeBlocks(): void
    {
        $body = "Run this:\n\n    grep @alice src/\n\nThen ping @bob.";
        $this->assertSame(['bob'], extractPageFeedbackMentions($body));
    }

    public function testIgnoresMentionsInInlineCode(): void
    {
        $this->assertSame(
            ['bob'],
            extractPageFeedbackMentions('Use `@alice` as a placeholder. Real ping: @bob')
        );
    }

    public function testRequiresLeadingLetter(): void
    {
        // IDIRs start with a letter; `@123foo` should not match.
        $this->assertSame([], extractPageFeedbackMentions('Ref: @123foo'));
    }

    public function testTrailingPunctuationDoesNotPollute(): void
    {
        $this->assertSame(
            ['alice', 'bob', 'carol'],
            extractPageFeedbackMentions('cc @alice, @bob. @carol!')
        );
    }

    public function testEmptyBodyReturnsEmptyArray(): void
    {
        $this->assertSame([], extractPageFeedbackMentions(''));
        $this->assertSame([], extractPageFeedbackMentions('No mentions here.'));
    }

    private function seedPerson(string $idir, string $name): void
    {
        $this->db->prepare(
            "INSERT INTO people (IDIR, Role, Name, Email, Status, Super, role_level, Title)
             VALUES (?, 'Instructor', ?, ?, 'Active', '0', 0, 'Tester')"
        )->execute([$idir, $name, strtolower($idir) . '@example.com']);
    }

    public function testLinkifyReplacesResolvedMentionWithAnchor(): void
    {
        $this->seedPerson('TEST003', 'Test Three');

        $out = linkifyPageFeedbackMentions(
            $this->db,
            '<p>Heya @TEST003 — please check.</p>'
        );

        $this->assertStringContainsString(
            'href="/lsapp/person.php?id=TEST003"',
            $out
        );
        $this->assertStringContainsString('>@TEST003</a>', $out);
        $this->assertStringContainsString('title="Test Three"', $out);
    }

    public function testLinkifyLeavesUnresolvedMentionsAsPlainText(): void
    {
        $out = linkifyPageFeedbackMentions(
            $this->db,
            '<p>Hello @nobody.</p>'
        );

        $this->assertStringNotContainsString('<a ', $out);
        $this->assertStringContainsString('@nobody', $out);
    }

    public function testLinkifySkipsMentionsInsideCodeTags(): void
    {
        $this->seedPerson('TEST003', 'Test Three');

        $html = '<p>Example: <code>git blame @TEST003 file.php</code></p>';
        $out = linkifyPageFeedbackMentions($this->db, $html);

        $this->assertSame($html, $out);
    }

    public function testLinkifySkipsMentionsInsidePreBlocks(): void
    {
        $this->seedPerson('TEST003', 'Test Three');

        $html = "<pre><code>line 1\n@TEST003 in code\n</code></pre>";
        $out = linkifyPageFeedbackMentions($this->db, $html);

        $this->assertSame($html, $out);
    }

    public function testLinkifySkipsMentionsAlreadyInsideAnchors(): void
    {
        $this->seedPerson('TEST003', 'Test Three');

        $html = '<p>See <a href="/elsewhere">@TEST003 elsewhere</a>.</p>';
        $out = linkifyPageFeedbackMentions($this->db, $html);

        $this->assertSame($html, $out);
    }

    public function testLinkifyHandlesMultipleMentions(): void
    {
        $this->seedPerson('TEST002', 'Test Two');
        $this->seedPerson('TEST003', 'Test Three');

        $out = linkifyPageFeedbackMentions(
            $this->db,
            '<p>Ping @TEST002 and @TEST003.</p>'
        );

        $this->assertStringContainsString('href="/lsapp/person.php?id=TEST002"', $out);
        $this->assertStringContainsString('href="/lsapp/person.php?id=TEST003"', $out);
    }

    public function testLinkifyIsCaseInsensitiveOnIdir(): void
    {
        $this->seedPerson('TEST003', 'Test Three');

        $out = linkifyPageFeedbackMentions(
            $this->db,
            '<p>cc @test003</p>'
        );

        // Preserve the user's casing in the visible text, link to canonical IDIR.
        $this->assertStringContainsString('href="/lsapp/person.php?id=TEST003"', $out);
        $this->assertStringContainsString('>@test003</a>', $out);
    }
}
