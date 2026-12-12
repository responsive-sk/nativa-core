<?php

declare(strict_types = 1);

namespace Tests\Content;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * CitationPinContractTest: a `path:line` in the prose names a line that exists.
 *
 * README, every text under `docs/press/` and every page under
 * `storage/pages/` cite the tree the way a reader checks it:
 * a path, a line, sometimes a range. That is the part of the prose
 * which rots silently, because a renamed file or a shifted import leaves the
 * sentence confident and wrong. This test reads every citation and answers the
 * question a reader would ask first:
 *
 * - the file is there (a catalogue path answers for an installed slice this
 *   checkout does not carry, because `src/Modules/<Name>` is operator state);
 * - the range sits inside it, and the first cited line is not blank, so a pin
 *   that drifted onto empty space is red rather than plausible.
 *
 * What the cited line SAYS is a stronger claim and stays with
 * `SiteCopyFactsTest`, which holds the site copy to tokens. This test is the
 * floor every cited surface gets: a new text under `docs/press/` or a new page
 * under `storage/pages/` is guarded the day it lands, without a second ledger.
 *
 * @internal
 *
 * @coversNothing
 */
final class CitationPinContractTest extends TestCase
{
    #[Test]
    public function everyCitationNamesALineThatExists(): void
    {
        $documents = self::documents();

        self::assertNotSame([], $documents, 'The prose walk found neither README nor a press text.');

        $citations = [];
        $press = 0;

        foreach ($documents as $document) {
            foreach (self::citations(self::read($document)) as [$path, $start, $end]) {
                $citations[] = [$document, $path, $start, $end];

                if (str_starts_with($document, 'docs/press/')) {
                    $press++;
                }
            }
        }

        if ([] !== self::press()) {
            self::assertGreaterThanOrEqual(
                8,
                $press,
                'The press texts cite almost nothing, so the citation regex stopped reading them.',
            );
        }

        $problems = [];

        foreach ($citations as [$document, $path, $start, $end]) {
            $absolute = APP_BASE_PATH . '/' . self::source($path);
            $lines = is_file($absolute) ? file($absolute) : false;

            if (false === $lines) {
                $problems[] = sprintf('%s cites %s, which does not exist', $document, $path);
                continue;
            }

            $total = \count($lines);

            if ($start < 1 || $end < $start || $end > $total) {
                $problems[] = sprintf(
                    '%s cites %s:%s in a file of %d lines',
                    $document,
                    $path,
                    $start === $end ? (string) $start : $start . '-' . $end,
                    $total,
                );
                continue;
            }

            if ('' === trim($lines[$start - 1])) {
                $problems[] = sprintf('%s cites %s:%d, which is a blank line', $document, $path, $start);
            }
        }

        self::assertSame(
            [],
            $problems,
            "The prose cites lines that are not there:\n" . implode("\n", $problems),
        );
    }

    /**
     * README always, plus every text in the press directory when the tree
     * carries it. An export prunes `docs/`, and this test still has README to
     * read rather than a reason to fail.
     *
     * @return list<string>
     */
    private static function documents(): array
    {
        $documents = [];

        if (is_file(APP_BASE_PATH . '/README.md')) {
            $documents[] = 'README.md';
        }

        return [...$documents, ...self::press(), ...self::pages()];
    }

    /**
     * The site's own pages, default locale and English, because their claims
     * cite the tree the same way the press copy does.
     *
     * @return list<string>
     */
    private static function pages(): array
    {
        $documents = [];

        foreach (['storage/pages', 'storage/pages/en'] as $directory) {
            $files = glob(APP_BASE_PATH . '/' . $directory . '/*.md');

            foreach (false === $files ? [] : $files as $file) {
                $documents[] = $directory . '/' . basename($file);
            }
        }

        sort($documents);

        return $documents;
    }

    /**
     * @return list<string>
     */
    private static function press(): array
    {
        $files = glob(APP_BASE_PATH . '/docs/press/*.md');
        $documents = [];

        foreach (false === $files ? [] : $files as $file) {
            $documents[] = 'docs/press/' . basename($file);
        }

        sort($documents);

        return $documents;
    }

    private static function read(string $document): string
    {
        $text = file_get_contents(APP_BASE_PATH . '/' . $document);

        self::assertIsString($text, $document . ' cannot be read.');

        return $text;
    }

    /**
     * `path:line` and `path:start-end`, in the order they appear. The path may
     * be an extension the prose cites, never a bare port (`:8000`).
     *
     * @return list<array{string, int, int}>
     */
    private static function citations(string $text): array
    {
        $pattern = '~([A-Za-z0-9_./-]+\.(?:json|php|yml|md|ts|toml|sh)):(\d+)(?:-(\d+))?~';

        preg_match_all($pattern, $text, $matches, PREG_SET_ORDER);

        $citations = [];

        foreach ($matches as $match) {
            $start = (int) $match[2];
            $end = $match[3] ?? '';

            $citations[] = [$match[1], $start, '' === $end ? $start : (int) $end];
        }

        return $citations;
    }

    /**
     * The file a citation measures. A citation of an installed slice is a
     * citation of catalogue text: the installed copy is written by
     * `module:add` and absent on a kernel-only checkout, where the prose still
     * has to be checkable. The catalogue is the owner, so it answers for a path
     * that is not installed. Kernel slices and every other path resolve as
     * written.
     */
    private static function source(string $path): string
    {
        if (is_file(APP_BASE_PATH . '/' . $path)) {
            return $path;
        }

        if (1 === preg_match('#^src/Modules/([^/]+)/(.+)$#', $path, $match)) {
            $catalogue = 'modules/' . $match[1] . '/' . $match[2];

            if (is_file(APP_BASE_PATH . '/' . $catalogue)) {
                return $catalogue;
            }
        }

        return $path;
    }
}
