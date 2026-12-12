<?php

declare(strict_types = 1);

namespace Tests\Theme;

use Modules\Core\Application\Services\View\InlineCss;
use Modules\Core\Domain\PageSurface;
use Modules\Core\Interfaces\HTTP\ThemeRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ThemeTokenBreakTest — a token breaks instead of widening the phone.
 *
 * The article that started this round carries an inline `code` sample 604 px
 * wide. Read at 390 px in a theme whose sheet said nothing about the word
 * breaker, that one token made `document.scrollWidth` 820 px: the column was
 * right and the page still slid sideways, which is the failure a reader feels
 * as "the text is cut off at the edge".
 *
 * The rule is one declaration per theme, `body { overflow-wrap: break-word }`.
 * `break-word` is the honest choice over `anywhere`: it takes a break inside a
 * word only when that word would cross the edge, so Slovak prose keeps its
 * word breaks, while `anywhere` also changes how the browser sizes the ink and
 * would let a short word break first. A `pre` block is unaffected either way,
 * because `white-space: pre` does not wrap and every theme keeps
 * `overflow-x: auto` on it.
 *
 * ## Why this reads the fallback and not the built bundle
 *
 * A theme serves two stylesheets: the Vite bundle when a manifest resolves,
 * and `criticalCss()` when it does not. This test reads the fallback, because
 * it is the sheet a checkout carries as text and a reader can open. The built
 * bundle is the same rules compiled, and `*BuildFreezeTest` already asserts
 * that it covers every class the fallback declares. Were the fallback to keep
 * a rule the bundle lost, a no-build page would read differently from a built
 * one — which is the drift those freeze tests exist to catch.
 *
 * Every theme is measured, including `jednotka`: it borrows the kernel's nine
 * sheets, so the declaration that covers it is the kernel's `base.css`. That
 * is not a loophole. The kernel sheet is what a no-build jednotka page
 * actually serves, and a theme that inherits a rule is covered by it.
 *
 * Kernel-only: no module is imported by name, and an empty registry skips
 * rather than passes.
 */
final class ThemeTokenBreakTest extends TestCase
{
    #[Test]
    public function everyThemeBreaksATokenRatherThanWideningThePage(): void
    {
        $themes = ThemeRegistry::all();

        if ([] === $themes) {
            self::markTestSkipped('No theme installed — no stylesheet is measurable.');
        }

        $missing = [];

        foreach ($themes as $name => $fqcn) {
            $theme = new $fqcn();
            $css = InlineCss::files($theme->criticalCss());

            foreach (PageSurface::all() as $surface) {
                $css .= InlineCss::files($theme->criticalCss($surface));
            }

            // The kernel's sheet is minified and a theme's is not, so the
            // declaration is matched with the whitespace it may or may not
            // carry rather than as one spelled string.
            if (1 !== preg_match('/overflow-wrap\s*:\s*break-word/', $css)) {
                $missing[] = $name;
            }
        }

        self::assertSame(
            [],
            $missing,
            "These themes declare no word breaker:\n  " . implode("\n  ", $missing)
            . "\n\nAn inline `code` sample wider than the column then pushes the whole"
            . ' document sideways. Add `overflow-wrap: break-word` to the sheet the'
            . " theme's `criticalCss()` names, and rebuild its bundle so the served"
            . ' stylesheet carries the same rule.',
        );
    }
}
