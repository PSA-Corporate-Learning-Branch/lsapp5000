<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class CourseRequestContentStepTest extends TestCase
{
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("INSERT OR IGNORE INTO platforms (id, name) VALUES ('psa-learning-system', 'PSA Learning System')");
    }

    /** @param array<string,mixed> $draft @param array<string,mixed> $post */
    private function requestContent(array $draft, array $post = []): array
    {
        return $this->requestPage(
            'course_request.php',
            ['step' => '4'],
            $post,
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            [
                'csrf_token' => 'valid-csrf',
                'course_request_draft' => array_merge(['course_name' => 'Content test', 'course_short' => 'CT'], $draft),
            ]
        );
    }

    public function testPlatformPayloadStaysInsideBothAttributes(): void
    {
        // Closing the attribute AND textarea exposes an executable script if either output is unescaped.
        $payload = 'x"></textarea><script>window.pr504Probe=1</script><textarea data-x="';
        $response = $this->requestContent(['platform_id' => $payload]);
        $this->assertPageRenders($response);
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML($response['body']);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($dom);
        $this->assertSame(0, $xpath->query('//script[contains(., "pr504Probe")]')->length);
        foreach (['course_description', 'course_abstract'] as $id) {
            $this->assertSame($payload, $dom->getElementById($id)->getAttribute('data-platform'));
        }
    }

    public function testContentRendersWithoutAPlatformInTheDraft(): void
    {
        $response = $this->requestContent([]);
        $this->assertPageRenders($response);
        $this->assertStringNotContainsString('Undefined array key', $response['body']);
        $this->assertStringContainsString('data-platform=""', $response['body']);
    }

    public function testOnlyTheElmDescriptionRendersALimit(): void
    {
        foreach (['psa-learning-system', ''] as $platform) {
            $response = $this->requestContent(['platform_id' => $platform]);
            $this->assertPageRenders($response);
            preg_match('/<textarea[^>]*id="course_description"[^>]*>/s', $response['body'], $description);
            preg_match('/<textarea[^>]*id="course_abstract"[^>]*>/s', $response['body'], $abstract);
            if ($platform === 'psa-learning-system') {
                $this->assertStringContainsString('data-max="254"', $description[0]);
                $this->assertStringContainsString('maxlength="254"', $description[0]);
            } else {
                $this->assertStringNotContainsString('maxlength=', $description[0]);
                $this->assertStringNotContainsString('data-max="254"', $description[0]);
            }
            $this->assertStringNotContainsString('data-max=', $abstract[0]);
            $this->assertStringNotContainsString('maxlength=', $abstract[0]);
        }
    }

    public function testClassificationRejectsAnUnknownPlatform(): void
    {
        $response = $this->requestContent([], [
            'current_step' => '2', 'csrf_token' => 'valid-csrf',
            'platform_id' => 'not-a-platform', 'completion_model' => 'cohort',
            'topic_id' => '1', 'audience_id' => '1', 'delivery_method_id' => '1', 'partner_id' => '1',
        ]);
        $this->assertStringContainsString('valid registration platform', $response['session']['error'] ?? '');
    }

    public static function descriptions(): array
    {
        return [
            'below limit' => [str_repeat('a', 253), false],
            'at limit' => [str_repeat('a', 254), false],
            'over limit' => [str_repeat('a', 255), true],
            'accented letters count as characters, not UTF-8 bytes' => [str_repeat('é', 254), false],
            'emoji use two UTF-16 units, as in maxlength and EasyMDE' => [str_repeat('😀', 127), false],
            'emoji over limit' => [str_repeat('😀', 128), true],
            'HTTP CRLF counts like the editor LF' => [str_repeat('a', 252) . "\r\n" . 'b', false],
            'spaces count' => [str_repeat('a ', 127) . 'b', true],
        ];
    }

    #[DataProvider('descriptions')]
    public function testElmDescriptionBoundaries(string $description, bool $invalid): void
    {
        $response = $this->requestContent(['platform_id' => 'psa-learning-system'], [
            'current_step' => '4', 'csrf_token' => 'valid-csrf',
            'course_description' => $description, 'course_abstract' => str_repeat('b', 600),
        ]);
        $error = $response['session']['error'] ?? '';
        if ($invalid) {
            $this->assertStringContainsString('254', $error);
        } else {
            $this->assertSame('', $error);
        }
        // Rejection must preserve the user's work; never truncate their text to make it valid.
        $this->assertSame(str_replace("\r\n", "\n", $description), $response['session']['course_request_draft']['course_description'] ?? null);
        $this->assertSame(str_repeat('b', 600), $response['session']['course_request_draft']['course_abstract'] ?? null);
    }

    public function testNonElmDescriptionHasNoElmLimit(): void
    {
        $response = $this->requestContent(['platform_id' => ''], [
            'current_step' => '4', 'csrf_token' => 'valid-csrf',
            'course_description' => str_repeat('a', 600),
        ]);
        $this->assertEmpty($response['session']['error'] ?? '');
        $this->assertSame(str_repeat('a', 600), $response['session']['course_request_draft']['course_description']);
    }

    public function testFinalSubmitRechecksLengthAfterAPlatformChange(): void
    {
        $before = (int)$this->db->query('SELECT COUNT(*) FROM courses')->fetchColumn();
        // A long description may have been entered before going back and choosing ELM.
        $response = $this->requestContent([
            'platform_id' => 'psa-learning-system', 'course_description' => str_repeat('a', 255),
        ], ['current_step' => '7', 'csrf_token' => 'valid-csrf']);
        $this->assertStringContainsString('254', $response['session']['error'] ?? '');
        $this->assertSame($before, (int)$this->db->query('SELECT COUNT(*) FROM courses')->fetchColumn());
        $this->assertSame(str_repeat('a', 255), $response['session']['course_request_draft']['course_description']);
    }

    public function testFinalSubmitRejectsUnknownPlatform(): void
    {
        $before = (int)$this->db->query('SELECT COUNT(*) FROM courses')->fetchColumn();
        $response = $this->requestContent(
            ['platform_id' => 'not-a-platform', 'course_description' => 'Valid description'],
            ['current_step' => '7', 'csrf_token' => 'valid-csrf']
        );
        $this->assertStringContainsString('valid registration platform', $response['session']['error'] ?? '');
        $this->assertSame($before, (int)$this->db->query('SELECT COUNT(*) FROM courses')->fetchColumn());
    }
}
