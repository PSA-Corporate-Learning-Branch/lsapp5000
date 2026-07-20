<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Invariant: no page nests a <form> inside another <form>.
 *
 * HTML forbids it, and browsers do not merely tolerate it — per the HTML5
 * parsing spec a <form> start tag while the form element pointer is non-null is
 * a parse error and the token is *ignored*. The inner form never exists; its
 * inputs are adopted by the outer form. Both forms' hidden fields then ride on
 * every submit, and PHP keeps the last duplicate key.
 *
 * That is exactly how #271 happened: partners/index.php nested a
 * `action=delete` form inside the `action=update` edit form, so "Save Changes"
 * submitted a delete — silently discarding edits, deleting partners, and
 * half-wiping contacts.
 *
 * Scope: inline HTML only (T_INLINE_HTML). PHP comments and string literals are
 * excluded, which is deliberate — includes/helpers.php docblocks say "HTML to
 * drop inside an existing <form>" and must not trip this.
 */
class NestedFormTest extends TestCase
{
    /** Directories that are not ours to police. */
    private const SKIP_PREFIXES = ['vendor/', 'tests/', 'assets/vendor/', 'storage/', 'node_modules/', 'import-data/'];

    /**
     * @return list<string> repo-relative paths to every PHP file we render.
     */
    private function phpFiles(): array
    {
        $root = realpath(__DIR__ . '/../../');
        $out = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $rel = ltrim(str_replace($root, '', $file->getPathname()), DIRECTORY_SEPARATOR);
            $rel = str_replace(DIRECTORY_SEPARATOR, '/', $rel);
            foreach (self::SKIP_PREFIXES as $skip) {
                if (str_starts_with($rel, $skip)) {
                    continue 2;
                }
            }
            $out[] = $rel;
        }
        sort($out);
        return $out;
    }

    /**
     * Concatenate a file's inline-HTML tokens, dropping PHP code, comments and
     * string literals. Keeps the HTML a browser would actually parse.
     */
    private function inlineHtml(string $path): string
    {
        $src = (string)file_get_contents($path);
        $html = '';
        foreach (token_get_all($src) as $token) {
            if (is_array($token) && $token[0] === T_INLINE_HTML) {
                $html .= $token[1];
            }
        }
        return $html;
    }

    /**
     * @return list<array{line: int, depth: int}>
     */
    private function nestedFormSites(string $html): array
    {
        $hits = [];
        if (!preg_match_all('#<form\b|</form\s*>#i', $html, $m, PREG_OFFSET_CAPTURE)) {
            return $hits;
        }
        $depth = 0;
        foreach ($m[0] as [$tag, $offset]) {
            if (str_starts_with($tag, '</')) {
                $depth = max(0, $depth - 1);
                continue;
            }
            $depth++;
            if ($depth > 1) {
                $hits[] = ['line' => substr_count($html, "\n", 0, $offset) + 1, 'depth' => $depth];
            }
        }
        return $hits;
    }

    public function testNoPageNestsAFormInsideAnotherForm(): void
    {
        $root = realpath(__DIR__ . '/../../');
        $offenders = [];

        foreach ($this->phpFiles() as $rel) {
            $sites = $this->nestedFormSites($this->inlineHtml($root . '/' . $rel));
            foreach ($sites as $site) {
                // Line number is within the inline-HTML projection, not the
                // source file — name the file and let the dev grep for <form>.
                $offenders[] = sprintf('%s (nesting depth %d)', $rel, $site['depth']);
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "Nested <form> found. The inner form is dropped by the HTML5 parser and its "
            . "hidden inputs are adopted by the outer form — see #271.\nOffenders:\n  "
            . implode("\n  ", $offenders)
        );
    }

    /**
     * Guards the guard: prove the detector actually fires, so a future refactor
     * that silently breaks it cannot turn the invariant into a no-op.
     */
    public function testDetectorFlagsAKnownNestedForm(): void
    {
        $bad = '<form method="post"><input name="action" value="update">'
             . '<form method="post"><input name="action" value="delete"></form></form>';
        $this->assertCount(1, $this->nestedFormSites($bad));

        $good = '<form method="post"><input name="action" value="update"></form>'
              . '<form method="post"><input name="action" value="delete"></form>';
        $this->assertSame([], $this->nestedFormSites($good));
    }
}
