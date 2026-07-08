<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Commit-attribution helpers: building GitHub noreply emails and resolving a
 * person's git author identity (name + email) from their people row, so that
 * Contents-API commits and worker git pushes credit the acting user instead
 * of the global PAT owner. Issues/comments cannot carry a custom author —
 * this is the commit-only half of attribution.
 */
class GithubCommitAuthorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!defined('APP_ENCRYPTION_KEY')) {
            define('APP_ENCRYPTION_KEY', base64_encode(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        }

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/app_settings.php';
        require_once __DIR__ . '/../../includes/github_client.php';

        $GLOBALS['db'] = $this->db;
        $GLOBALS['__github_http_hook'] = null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['__github_http_hook'] = null;
        parent::tearDown();
    }

    /** @param array<string,string> $fields */
    private function insertPerson(string $idir, array $fields = []): void
    {
        $cols = array_merge(['idir' => $idir], $fields);
        $names = implode(', ', array_keys($cols));
        $marks = implode(', ', array_fill(0, count($cols), '?'));
        $this->db->prepare("INSERT INTO people ({$names}) VALUES ({$marks})")
            ->execute(array_values($cols));
    }

    // --- githubNoreplyEmail ---------------------------------------------

    public function testNoreplyEmailWithUserIdUsesLinkedForm(): void
    {
        $this->assertSame('123+jdoe@users.noreply.github.com', githubNoreplyEmail('jdoe', 123));
    }

    public function testNoreplyEmailWithoutUserIdUsesLegacyForm(): void
    {
        $this->assertSame('jdoe@users.noreply.github.com', githubNoreplyEmail('jdoe'));
    }

    public function testNoreplyEmailStripsLeadingAtAndWhitespace(): void
    {
        $this->assertSame('42+jdoe@users.noreply.github.com', githubNoreplyEmail(' @jdoe ', 42));
    }

    // --- githubResolveCommitAuthor --------------------------------------

    public function testResolveUsesHandleAndLookedUpIdForLinkedEmail(): void
    {
        $this->insertPerson('JDOE', ['name' => 'Jane Doe', 'github_handle' => 'jdoe']);

        $author = githubResolveCommitAuthor($this->db, 'JDOE', fn (string $h): ?int => 123);

        $this->assertSame(
            ['name' => 'Jane Doe', 'email' => '123+jdoe@users.noreply.github.com'],
            $author
        );
    }

    public function testResolvePrefersPreferredPlusLastName(): void
    {
        $this->insertPerson('JDOE', [
            'name' => 'Janet Doe',
            'preferred_name' => 'JJ',
            'last_name' => 'Doe',
            'github_handle' => 'jdoe',
        ]);

        $author = githubResolveCommitAuthor($this->db, 'JDOE', fn (): ?int => 1);

        $this->assertSame('JJ Doe', $author['name']);
    }

    public function testResolveDerivesLastNameFromFullNameLikeDisplayName(): void
    {
        $this->insertPerson('JDOE', [
            'name' => 'Janet Anne Doe',
            'preferred_name' => 'JJ',
            'github_handle' => 'jdoe',
        ]);

        $author = githubResolveCommitAuthor($this->db, 'JDOE', fn (): ?int => 1);

        $this->assertSame('JJ Doe', $author['name']);
    }

    public function testResolveWithoutHandleFallsBackToGenericNoreplyWithoutLookup(): void
    {
        $this->insertPerson('JDOE', ['name' => 'Jane Doe']);
        $called = false;

        $author = githubResolveCommitAuthor($this->db, 'JDOE', function () use (&$called): ?int {
            $called = true;
            return 99;
        });

        $this->assertSame(['name' => 'Jane Doe', 'email' => GITHUB_COMMIT_FALLBACK_EMAIL], $author);
        $this->assertFalse($called, 'no GitHub lookup may happen without a handle');
    }

    public function testResolveInvalidHandleTreatedAsAbsent(): void
    {
        $this->insertPerson('JDOE', ['name' => 'Jane Doe', 'github_handle' => 'not a handle!']);

        $author = githubResolveCommitAuthor($this->db, 'JDOE', fn (): ?int => 99);

        $this->assertSame(GITHUB_COMMIT_FALLBACK_EMAIL, $author['email']);
    }

    public function testResolveNormalizesLeadingAtInHandle(): void
    {
        $this->insertPerson('JDOE', ['name' => 'Jane Doe', 'github_handle' => '@jdoe']);

        $author = githubResolveCommitAuthor($this->db, 'JDOE', fn (): ?int => 7);

        $this->assertSame('7+jdoe@users.noreply.github.com', $author['email']);
    }

    public function testResolveFailedIdLookupUsesLegacyNoreply(): void
    {
        $this->insertPerson('JDOE', ['name' => 'Jane Doe', 'github_handle' => 'jdoe']);

        $author = githubResolveCommitAuthor($this->db, 'JDOE', fn (): ?int => null);

        $this->assertSame('jdoe@users.noreply.github.com', $author['email']);
    }

    public function testResolveStripsIdirPrefixAndMatchesCaseInsensitively(): void
    {
        $this->insertPerson('JDOE', ['name' => 'Jane Doe', 'github_handle' => 'jdoe']);

        $author = githubResolveCommitAuthor($this->db, 'IDIR\\jdoe', fn (): ?int => 5);

        $this->assertNotNull($author);
        $this->assertSame('Jane Doe', $author['name']);
    }

    public function testResolveUnknownPersonReturnsNull(): void
    {
        $this->assertNull(githubResolveCommitAuthor($this->db, 'NOBODY', fn (): ?int => 1));
    }

    public function testResolveSanitizesAngleBracketsAndNewlinesInName(): void
    {
        $this->insertPerson('JDOE', ['name' => "Jane <Evil>\nDoe", 'github_handle' => 'jdoe']);

        $author = githubResolveCommitAuthor($this->db, 'JDOE', fn (): ?int => 1);

        $this->assertSame('Jane Evil Doe', $author['name']);
    }

    public function testResolveBlankNameFallsBackToIdir(): void
    {
        $this->insertPerson('JDOE', ['github_handle' => 'jdoe']);

        $author = githubResolveCommitAuthor($this->db, 'JDOE', fn (): ?int => 1);

        $this->assertSame('JDOE', $author['name']);
    }
}
