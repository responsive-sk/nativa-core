<?php

declare(strict_types = 1);

namespace Tests\Theme;

use Modules\Core\Interfaces\HTTP\FrontendLayout;
use Modules\Core\Interfaces\HTTP\ThemeRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ThemeToggleRegistrationTest — one listener per toggle, not two.
 *
 * The shared handler inlines `theme-toggle.js` once and binds every
 * `[data-theme-toggle]` control. Two bindings on the same button flip the
 * attribute twice per click, so light goes to dark and back to light and the
 * control looks inert. That is exactly the bug the handler's own comment
 * records, and it returns the moment a theme bundle or a second inline block
 * wires the same selector.
 *
 * The check reads the rendered document, not the script sources: the selector
 * belongs once in the inlined handler, and no tagged `<script src>` file may
 * name it at all. A theme renders the button markup and nothing else.
 */
final class ThemeToggleRegistrationTest extends TestCase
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
    public function aPageWiresTheToggleExactlyOnce(): void
    {
        $wrong = [];

        foreach (self::themes() as $theme) {
            $html = FrontendLayout::render('Test', '<p>x</p>', theme: $theme);
            $selectors = substr_count($html, "querySelectorAll('[data-theme-toggle]')");

            if (1 !== $selectors) {
                $wrong[] = sprintf('%s inlines the selector %d times', $theme, $selectors);
            }

            foreach ($this->taggedScripts($html) as $url) {
                $path = APP_BASE_PATH . '/public/' . ltrim($url, '/');
                $bytes = is_file($path) ? (string) file_get_contents($path) : '';

                if (str_contains($bytes, 'data-theme-toggle')) {
                    $wrong[] = sprintf('%s also wires the toggle in %s', $theme, $url);
                }
            }
        }

        self::assertSame(
            [],
            $wrong,
            'A page registers the theme toggle more than once, so one click flips the attribute twice and the control appears inert: '
            . implode('; ', $wrong),
        );
    }

    /**
     * Deferred `<script src>` URLs, in document order.
     *
     * @return list<string>
     */
    private function taggedScripts(string $html): array
    {
        preg_match_all('#<script src="([^"]+)"#', $html, $matches);

        /** @var list<string> $urls */
        $urls = $matches[1];

        return $urls;
    }

    /**
     * Installed theme names, resolved once.
     *
     * @return list<string>
     */
    private static function themes(): array
    {
        self::$themes ??= array_keys(ThemeRegistry::all());

        return self::$themes;
    }
}
