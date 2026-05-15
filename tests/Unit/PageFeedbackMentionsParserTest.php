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
}
