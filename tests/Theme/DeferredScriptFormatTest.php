<?php

declare(strict_types = 1);

namespace Tests\Theme;

use Modules\Core\Domain\PageSurface;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Core\Interfaces\HTTP\FrontendLayout;
use Modules\Core\Interfaces\HTTP\ThemeRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * DeferredScriptFormatTest: every script a page tags is a classic script.
 *
 * The shell writes `<script defer src>` without `type="module"`, and a
 * classic script cannot execute an ES `import`. That is why the Vite factory
 * sets `codeSplitting: false` for a single-entry package; Rolldown refuses the
 * flag for a multi-input build (measured 2026-12-09: `multiple inputs are not
 * supported when "output.codeSplitting" is false`), so a theme that grows a
 * second entry, as Iskra did with its `critical` row, keeps the guarantee only
 * if something asserts it afterwards.
 *
 * The subject is what the PAGE loads, not every file in the bundle directory.
 * Measured 2026-12-09: boson emits an ES module entry (`src/diagram.ts`), a
 * `rolldown-runtime` chunk and dozens of lazy `chunk-*.js`, all reached through
 * `import()` from the classic `boson` entry; none of them is a `<script src>`.
 * A rule over every emitted `.js` would fail a bundle that works today, so
 * this test reads the rendered document instead: each tagged URL's file starts
 * no statement with `import` or `export`. The emitted files are minified onto
 * one line, so the pattern is anchored on the statement boundary rather than
 * on a line start: a real shared chunk reads
 * `import{t as e}from"./probe-shared-*.js";`.
 *
 * Kernel-only, like the rest of `tests/`: no module class is named, themes
 * arrive through `ThemeRegistry`, and a tree with no build skips.
 */
final class DeferredScriptFormatTest extends TestCase
{
    /** @var list<string>|null installed theme names, resolved once */
    private static ?array $themes = null;

    protected function setUp(): void
    {
        foreach (self::themes() as $name) {
            if ($this->hasBuild($name)) {
                return;
            }
        }

        $this->markTestSkipped('No installed theme has a build under public/dist, so no page tags a script yet; run `make assets`.');
    }

    protected function tearDown(): void
    {
        // PHPUnit runs tearDown() even after a skipped setUp(); keep it a no-op
        // so the skip is not followed by a second failure.
    }

    #[Test]
    public function everyTaggedScriptRunsAsAClassicScript(): void
    {
        $offenders = [];
        $checked = 0;

        foreach (self::themes() as $name) {
            if (!$this->hasBuild($name)) {
                continue;
            }

            foreach (PageSurface::all() as $surface) {
                $html = FrontendLayout::render('Test', '<p>x</p>', theme: $name, surface: $surface);

                preg_match_all('#<script\b([^>]*)src="([^"]+)"#', $html, $tags, PREG_SET_ORDER);

                foreach ($tags as [, $attributes, $url]) {
                    $checked++;

                    if (preg_match('/\btype="module"/', $attributes) === 1) {
                        $offenders[] = sprintf('%s %s: tagged as a module', $name, $url);

                        continue;
                    }

                    $path = AppPaths::instance()->public(ltrim($url, '/'));

                    $this->assertFileExists($path, sprintf('`%s` tags `%s`, which is not on disk.', $name, $url));

                    if (preg_match('/(?:^|[;}])import(?:\s|\{|\()/', (string) file_get_contents($path)) === 1
                        || preg_match('/(?:^|[;}])export(?:\s|\{)/', (string) file_get_contents($path)) === 1) {
                        $offenders[] = sprintf('%s %s: carries a module statement', $name, $url);
                    }
                }
            }
        }

        if (0 === $checked) {
            $this->markTestSkipped('No built theme tags a script, so this gate measured nothing; run `make assets`.');
        }

        $this->assertSame(
            [],
            $offenders,
            'A classic deferred <script> cannot execute ES module syntax, so the page would lose the behaviour that script '
            . 'carries: ' . implode(', ', $offenders),
        );
    }

    /**
     * The inline blocks are scripts too, and the pre-paint one runs before the
     * page has a chance to recover: a module statement there would throw before
     * the colour mode is applied, which is the flash the block exists to
     * prevent. The same rule covers the theme toggle at the end of `<body>`.
     *
     * JSON-LD and any other `type=` block are data, not programmes, so they are
     * skipped: only a script the browser executes as classic JavaScript is
     * measured.
     */
    #[Test]
    public function everyInlineScriptCarriesNoModuleSyntax(): void
    {
        $offenders = [];
        $checked = 0;

        foreach (self::themes() as $name) {
            if (!$this->hasBuild($name)) {
                continue;
            }

            $html = FrontendLayout::render('Test', '<p>x</p>', theme: $name);

            preg_match_all('#<script\b([^>]*)>(.*?)</script>#s', $html, $blocks, PREG_SET_ORDER);

            foreach ($blocks as [, $attributes, $body]) {
                if (str_contains($attributes, 'src=') || str_contains($attributes, 'type=')) {
                    continue;
                }

                $checked++;

                if (preg_match('/(?:^|[;{}])\s*import(?:\s|\{|\(|["\'])/', $body) === 1
                    || preg_match('/(?:^|[;{}])\s*export(?:\s|\{|default\b)/', $body) === 1) {
                    $offenders[] = sprintf('%s: inline block of %d bytes', $name, strlen($body));
                }
            }
        }

        if (0 === $checked) {
            $this->markTestSkipped('No built theme renders an inline script, so this gate measured nothing.');
        }

        $this->assertSame(
            [],
            $offenders,
            'An inline `<script>` cannot carry ES module syntax: the block would throw before it did its work. Carried by: '
            . implode(', ', $offenders),
        );
    }

    /**
     * @return list<string>
     */
    private static function themes(): array
    {
        return self::$themes ??= array_keys(ThemeRegistry::all());
    }

    private function hasBuild(string $name): bool
    {
        $bundle = ThemeRegistry::get($name)?->bundle() ?? $name;

        return is_file(AppPaths::instance()->public('dist/' . $bundle . '/manifest.json'));
    }
}
