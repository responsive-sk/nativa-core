<?php

declare(strict_types = 1);

namespace Tests\Theme;

use Modules\Core\Interfaces\HTTP\FrontendLayout;
use Modules\Core\Interfaces\HTTP\ThemeRegistry;
use Modules\Core\Interfaces\HTTP\ThemeResolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ThemeShellOffsetTest — every selectable theme names the band's shell offset.
 *
 * The hero band asks the active theme two questions: how much of the window
 * the shell takes above the page's first band, and how much inset the page
 * pays there. It cancels both so that it starts at the top of the window. A
 * theme that answers neither leaves the band one header below the fold, which
 * is the quiet failure this test exists to catch.
 *
 * Selectable is the resolver's own set: the kernel whitelist plus every
 * discovered theme module, the list `ThemeResolver::resolvePath()` checks a
 * stored vote against. The check reads the inlined `<style>` because the band
 * reads the token before the first paint; a linked sheet could arrive later.
 *
 * The value stays the theme's decision. A header that floats declares its
 * height, and a header that sits in the flow declares `0px`, because a band
 * that cancelled it would cover a bar that never floats. This test knows
 * neither design, so it holds only the declaration.
 *
 * ## What it reads in a tree with no build
 *
 * The suite CI runs has no `public/dist`, so the page inlines the theme's
 * authored `criticalCss()` files and this test measures exactly those bytes.
 * In a built checkout it measures the bundle instead, and a miss there is a
 * real miss: the build is what the page serves.
 *
 * `jednotka` borrows the kernel's nine sheets, so the file it adds to them
 * declares no selector: it carries the two names below and nothing else,
 * because a hand-written subset of its stylesheet would be a second sheet to
 * drift from the build. Every selectable theme is therefore measured, and
 * none is excused for having no sheet of its own.
 */
final class ThemeShellOffsetTest extends TestCase
{
    /** @var list<string>|null themes, resolved once */
    private static ?array $themes = null;

    protected function setUp(): void
    {
        if ([] === self::themes()) {
            $this->markTestSkipped('No theme module is installed — run `php bin/nativa module:add Themes` and a theme slice.');
        }
    }

    protected function tearDown(): void
    {
        // PHPUnit runs tearDown() even after a skipped setUp(); keep it a no-op
        // so the skip is not followed by a second failure.
    }

    #[Test]
    public function everySelectableThemeDeclaresBothShellTokens(): void
    {
        // The two names a band reads before its first paint.
        $tokens = ['--theme-header-height', '--theme-page-inset'];
        $missing = [];

        foreach (self::themes() as $theme) {
            $css = $this->inlinedCss(FrontendLayout::render('Test', '<p>x</p>', theme: $theme));

            $absent = array_values(array_filter(
                $tokens,
                static fn (string $name): bool => 1 !== preg_match(
                    '/' . preg_quote($name, '/') . ':\s*[^;}]+/',
                    $css,
                ),
            ));

            foreach ($absent as $token) {
                $missing[] = $theme . ' is missing ' . $token;
            }
        }

        self::assertSame(
            [],
            $missing,
            'A selectable theme does not declare the shell offset a module band cancels, so the band falls back to 0 and can end below the fold: '
            . implode('; ', $missing),
        );
    }

    /**
     * Every inlined `<style>` block in the document, joined.
     */
    private function inlinedCss(string $html): string
    {
        preg_match_all('#<style[^>]*>(.*?)</style>#s', $html, $matches);

        return implode("\n", $matches[1]);
    }

    /**
     * Themes a stored public vote can resolve to, resolved once.
     *
     * @return list<string>
     */
    private static function themes(): array
    {
        self::$themes ??= array_values(array_unique([
            ...ThemeResolver::PUBLIC_WHITELIST,
            ...array_keys(ThemeRegistry::all()),
        ]));

        return self::$themes;
    }
}
