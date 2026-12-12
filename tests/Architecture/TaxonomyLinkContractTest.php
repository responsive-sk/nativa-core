<?php

declare(strict_types = 1);

namespace Tests\Architecture;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * TaxonomyLinkContractTest: a URL segment built from a display value is the
 * kernel's slug, and a URL builder never encodes that value itself.
 *
 * Three families answer on this tree, and two of them are built by surfaces
 * that may not import the module which owns the route:
 *
 * - a TAG or CATEGORY (`/blog/tags/<slug>`), built by Blog's `TaxonomyUrl`
 *   and by every theme that renders the same cloud;
 * - an AUTHOR (`/authors/<slug>`), built by Blog's avatar line and by the
 *   theme that renders the profile pager;
 * - a PAGE (`/<slug>`), built by Pages from a slug it already owns, so its
 *   segment is NOT a display value and only the hand-encoding rule applies.
 *
 * The encoder is `Modules\Core\Domain\Slug::segment()`. It lives in the kernel
 * because Themes and Site may not import Blog (a theme that named a module
 * would be removable only after it). Encoding the DISPLAY value instead
 * (`rawurlencode('architektúra')` → `architekt%C3%BAra`) builds a path no
 * route answers: every Slovak tag 404'd that way, and `schema.org` folded to
 * `schema-org` while the link said `schema.org`.
 *
 * This is a SOURCE test, and deliberately dumb like `KernelShapeTest` beside
 * it: comments are dropped by the tokeniser (this tree documents its URL
 * shapes at length, and a docblock must not fail the rule), and a URL
 * assembled over several lines is read as ONE statement, because the author
 * path in Jednotka put the prefix on one line and the segment on the next.
 *
 * The surface list is the tracked catalogue, never `src/Modules`: the installed
 * copy is operator state, so a result must not depend on which modules this
 * checkout happens to have installed. A kernel-only export has no `modules/`
 * at all and skips rather than fails.
 *
 * @internal
 *
 * @coversNothing
 */
final class TaxonomyLinkContractTest extends TestCase
{
    /**
     * The surfaces that build a taxonomy or author link but may not import the
     * module which answers it.
     *
     * @var list<string>
     */
    private const array SURFACES = ['modules/Themes', 'modules/Site'];

    /**
     * Pages answers a root address from the slug the page already owns, so its
     * segment is not a display value; this surface is scanned for hand
     * encoding only.
     *
     * @var list<string>
     */
    private const array PAGE_SURFACES = ['modules/Pages'];

    /**
     * The calls that encode a display value instead of folding it. Each one
     * shipped here at least once: `urlencode(strtolower($tag))` in the blog,
     * `rawurlencode($tag)` in the homepage and the themes, and
     * `rawurlencode(slugify($name))` on the author path.
     *
     * @var list<string>
     */
    private const array HAND_ENCODINGS = ['rawurlencode(', 'urlencode(', 'MarkdownRenderer::slugify('];

    #[Test]
    public function aDisplayValueBecomesTheKernelSlug(): void
    {
        $offenders = [];

        foreach ($this->urlStatements(self::SURFACES) as $where => $statement) {
            if (!str_contains($statement, 'Slug::segment(')) {
                $offenders[] = $where . ': ' . $statement;
            }
        }

        self::assertSame(
            [],
            $offenders,
            'A taxonomy or author link builds its own segment. Use Modules\\Core\\Domain\\Slug::segment($term):'
            . "\n  " . implode("\n  ", $offenders),
        );
    }

    #[Test]
    public function aUrlBuilderDoesNotEncodeTheDisplayValue(): void
    {
        $offenders = [];

        foreach ($this->urlStatements([...self::SURFACES, ...self::PAGE_SURFACES]) as $where => $statement) {
            foreach (self::HAND_ENCODINGS as $call) {
                if (str_contains($statement, $call)) {
                    $offenders[] = $where . ': ' . $call . ' in ' . $statement;

                    break;
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            'A URL builder encoded the display value instead of folding it; that path is a 404:'
            . "\n  " . implode("\n  ", $offenders),
        );
    }

    #[Test]
    public function everyUrlFamilyStillHasABuilderInItsOwner(): void
    {
        $root = dirname(__DIR__, 2);

        // The module that answers each route. An export profile prunes modules,
        // and a family whose owner is absent has nothing to guard, so it is
        // skipped (the resp profile carries no theme that builds an author
        // link, which is not a defect). A family whose owner IS present must
        // still match a builder, or the needle has gone stale.
        $owners = [
            'taxonomy' => 'modules/Blog',
            'author' => 'modules/Blog',
            'page' => 'modules/Pages',
        ];

        $checked = 0;

        foreach ($owners as $family => $owner) {
            if (!is_dir($root . '/' . $owner)) {
                continue;
            }

            $checked++;

            $matches = array_filter(
                $this->urlStatements([$owner]),
                fn (string $statement): bool => $family === $this->family($statement),
            );

            self::assertNotEmpty(
                $matches,
                'The ' . $family . ' rule matches no builder in ' . $owner . '; the needle is stale.',
            );
        }

        if (0 === $checked) {
            self::markTestSkipped('No URL family owner is in this export, so there is no builder to guard.');
        }
    }

    /**
     * Every statement in a surface that builds one of the three URLs, keyed
     * `file:line`. The index link (`/blog/tags` with no trailing slash) is not
     * a term URL and is left out; neither is an article URL (`/blog/<slug>`).
     *
     * @param list<string> $surfaces
     *
     * @return array<string, string>
     */
    private function urlStatements(array $surfaces): array
    {
        $statements = [];
        $root = dirname(__DIR__, 2);

        foreach ($surfaces as $surface) {
            $directory = $root . '/' . $surface;

            if (!is_dir($directory)) {
                self::markTestSkipped('The module catalogue is absent: a kernel-only export has no ' . $surface . '.');
            }

            foreach ($this->phpFiles($directory) as $file) {
                $relative = str_replace($root . '/', '', $file);

                foreach ($this->statements($file) as [$line, $statement]) {
                    if (null !== $this->family($statement)) {
                        $statements[$relative . ':' . $line] = $statement;
                    }
                }
            }
        }

        return $statements;
    }

    /**
     * The URL family a statement builds, or null when it builds none of them.
     *
     * The page family is the `pageHref()` builder itself plus its callers: the
     * definition reads `pageHref(string $locale, string $slug)`, which is the
     * place an encoder would be introduced.
     */
    private function family(string $statement): ?string
    {
        if (str_contains($statement, 'blog/tags/') || str_contains($statement, 'blog/categories/')) {
            return 'taxonomy';
        }

        if (str_contains($statement, 'blog/') && str_contains($statement, '$kind')) {
            return 'taxonomy';
        }

        if (str_contains($statement, 'authors/')) {
            return 'author';
        }

        if (str_contains($statement, 'pageHref(')) {
            return 'page';
        }

        return null;
    }

    /**
     * The file as statements, so an expression assembled over several lines is
     * read whole. Split on the `;` TOKEN, never on the character: a semicolon
     * inside a string or a heredoc is content, not a terminator.
     *
     * @return list<array{int, string}> first line, collapsed statement
     */
    private function statements(string $file): array
    {
        $statements = [];
        $buffer = '';
        $start = 0;
        $line = 1;

        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $line += substr_count($token[1], "\n");

                continue;
            }

            $text = is_array($token) ? $token[1] : $token;

            if (';' === $text) {
                $statement = trim((string) preg_replace('/\s+/', ' ', $buffer));

                if ('' !== $statement) {
                    $statements[] = [$start, $statement];
                }

                $buffer = '';

                continue;
            }

            if ('' === $buffer && '' === trim($text)) {
                $line += substr_count($text, "\n");

                continue;
            }

            if ('' === $buffer) {
                $start = $line;
            }

            $buffer .= $text;
            $line += substr_count($text, "\n");
        }

        return $statements;
    }

    /**
     * @return list<string>
     */
    private function phpFiles(string $directory): array
    {
        $files = [];

        /** @var RecursiveIteratorIterator<RecursiveDirectoryIterator> $iterator */
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }

            if (!$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }

            if (str_contains($file->getPathname(), '/tests/')) {
                continue;
            }

            $files[] = $file->getPathname();
        }

        sort($files);

        return $files;
    }
}
