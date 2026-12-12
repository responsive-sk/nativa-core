<?php

declare(strict_types = 1);

namespace Modules\Themes\Iskra\Tests;

use Modules\Core\Application\Services\AssetManager;
use Modules\Core\Application\Services\View\InlineCss;
use Modules\Core\Domain\ShellNavItem;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Core\Interfaces\HTTP\FrontendLayout;
use Modules\Core\Interfaces\HTTP\PageContext;
use Modules\Core\Interfaces\HTTP\ShellContext;
use Modules\Core\Interfaces\HTTP\ThemeRegistry;
use Modules\Themes\Iskra\Theme\IskraTheme;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * IskraThemeTest: the Svelte theme's contracts, and the line it holds.
 *
 * A framework-carried theme is easy to overstate. The two claims worth a test
 * are the ones a reader would otherwise take on trust:
 *
 * 1. **The page works without JavaScript.** Every FAQ answer is a `<details>`,
 *    the markup is server-rendered, and the hint the island reveals is
 *    `hidden` until the island is running.
 * 2. **The island is a real build, not a copy of the markup.** The bundle
 *    ships JavaScript only, so the page's stylesheet is the module's own
 *    critical sheet whether or not `public/dist/iskra` exists.
 *
 * Plus the gates every theme pays: `is-` classes only, the three shared font
 * names at `:root`, and a bundle the layout can resolve.
 *
 * Skips when the module is not installed, like every module test here. The
 * tearDown guard is deliberate: PHPUnit runs it even after a skipped setUp.
 */
final class IskraThemeTest extends TestCase
{
    protected function setUp(): void
    {
        if (!is_dir(APP_BASE_PATH . '/src/Modules/Themes/Iskra')) {
            $this->markTestSkipped('Iskra is not installed, the `iskra` theme ships with this module.');
        }
    }

    protected function tearDown(): void
    {
        if (!is_dir(APP_BASE_PATH . '/src/Modules/Themes/Iskra')) {
            $this->markTestSkipped('Iskra is not installed, the `iskra` theme ships with this module.');
        }
    }

    #[Test]
    public function theRegistryDiscoversTheTheme(): void
    {
        self::assertTrue(ThemeRegistry::has('iskra'), 'Iskra ships a theme; discovery did not find it.');
        self::assertInstanceOf(IskraTheme::class, ThemeRegistry::get('iskra'));
    }

    #[Test]
    public function theThreeNamesAgreeAndTheBundleIsKnown(): void
    {
        $theme = new IskraTheme();

        self::assertSame('iskra', $theme->name());
        self::assertSame('iskra', $theme->bundle());
        self::assertSame('iskra', $theme->jsKey());
        self::assertSame('is', $theme->prefix());
        self::assertContains($theme->bundle(), AssetManager::knownBundles());
    }

    #[Test]
    public function everySurfaceSpeaksTheThemesPrefixAndItsStylesheetExists(): void
    {
        $theme = new IskraTheme();

        $surfaces = [
            'header' => $theme->header(self::shell()),
            'footer' => $theme->footer(self::shell()),
            'wrap' => $theme->pageWrap('<p>Content</p>'),
            'homepage' => $theme->homepage(self::homepageContext()),
            'blog index' => $theme->blogIndex(self::indexContext()),
            'blog search' => $theme->blogSearch(self::searchContext()),
            'blog article' => $theme->blogArticle(self::articleContext()),
            'article tail' => $theme->articleTail('<p>A comment.</p>'),
            'blog tags' => $theme->blogTags(self::tagsContext()),
            'blog categories' => $theme->blogCategories(self::categoriesContext()),
            'author profile' => $theme->authorProfile(self::authorContext()),
            'error' => $theme->errorContent(404, 'Not found', 'No page here.'),
        ];

        foreach ($surfaces as $surface => $html) {
            self::assertNotSame('', $html, sprintf('The %s surface rendered nothing.', $surface));

            preg_match_all('/class="([^"]*)"/', $html, $attributes);
            $classes = array_filter(explode(' ', implode(' ', $attributes[1])));

            self::assertNotSame([], $classes, sprintf('The %s surface renders no class at all.', $surface));

            foreach (array_unique($classes) as $class) {
                self::assertStringStartsWith(
                    $theme->prefix() . '-',
                    $class,
                    sprintf('The %s surface emits `%s`, which does not carry the theme prefix.', $surface, $class),
                );
            }
        }

        $files = $theme->criticalCss();

        self::assertNotSame([], $files, 'The theme declares no stylesheet.');

        foreach ($files as $file) {
            // `moduleFile()` is the resolver `InlineCss` uses: the path names the
            // module, never the layout, so a theme installed under a group still
            // resolves. Reading it off `modules/` would pass only in the catalogue.
            self::assertFileExists(AppPaths::instance()->moduleFile($file), $file . ' is declared and missing.');
        }
    }

    /**
     * The two controls a reader expects from a public theme, asserted because
     * both fail silently: a toggle with no `data-theme-toggle` is an inert
     * button, and a switcher with one locale is simply absent.
     */
    #[Test]
    public function theHeaderCarriesTheThemeToggleAndTheLanguageSwitch(): void
    {
        $header = (new IskraTheme())->header(self::shell());

        self::assertStringContainsString(
            'data-theme-toggle',
            $header,
            'FrontendLayout wires every [data-theme-toggle]; without the button it has nothing to flip.',
        );
        self::assertStringContainsString('is-theme-toggle__sun', $header);
        self::assertStringContainsString('is-theme-toggle__moon', $header);
        self::assertStringContainsString(
            'aria-label="Toggle light and dark mode"',
            $header,
            'A glyph-only control has no accessible name without the label.',
        );

        self::assertSame(
            2,
            substr_count($header, 'is-locale__link'),
            'The shell reports two locales, so the switcher renders both as links.',
        );
    }

    /**
     * The narrow-screen menu, and the order of the two switches.
     *
     * The button is markup, the collapse is CSS, and the thing that turns both
     * on is one attribute the entry script writes. A tree with no build or a
     * reader without JavaScript keeps the wrapped inline nav and never sees a
     * burger, which is why the sheet must not collapse under the media query
     * alone: that would leave the nav unreachable and a dead button beside it.
     */
    #[Test]
    public function theMenuButtonIsInertUntilTheEntryScriptRevealsIt(): void
    {
        $header = (new IskraTheme())->header(self::shell());

        self::assertStringContainsString('data-iskra-menu', $header, 'The entry script looks for this hook.');
        self::assertStringContainsString('aria-controls="is-nav"', $header, 'The button has to name the nav it opens.');
        self::assertStringContainsString('aria-expanded="false"', $header, 'The closed state is the one the markup ships.');
        self::assertStringContainsString('aria-label="Menu"', $header, 'A glyph-only control has no accessible name without the label.');
        self::assertStringContainsString('id="is-nav"', $header, 'The id the button points at is the nav\'s own.');

        $css = file_get_contents(APP_BASE_PATH . '/modules/Themes/Iskra/assets/critical/iskra.css');
        $script = file_get_contents(APP_BASE_PATH . '/Frontend/packages/iskra/src/iskra.ts');

        self::assertIsString($css);
        self::assertIsString($script);

        self::assertMatchesRegularExpression(
            '/\n\.is-menu \{\s*display: none;/',
            $css,
            'The burger is hidden by default, so no build and no script means no dead control.',
        );
        self::assertMatchesRegularExpression(
            '/html\[data-iskra-menu-ready\] \.is-nav \{\s*display: none;/',
            $css,
            'The nav may only collapse under the attribute the script writes, never under the media query alone.',
        );
        self::assertStringContainsString(
            "setAttribute('data-iskra-menu-ready', '')",
            $script,
            'The script is the switch; without this line the burger never appears.',
        );
        self::assertStringContainsString("setAttribute('data-iskra-menu-open', '')", $script);
        self::assertStringContainsString('aria-expanded', $script, 'The button has to report the state it toggles.');
    }

    /**
     * The locale code is not the label. `sk_sk` and `en_us` name a language and
     * a market, and a reader choosing a language sees the language; the code
     * stays in the href, which is the address the switch has to land on.
     */
    #[Test]
    public function theLanguagePillShowsTheLanguageNotTheLocaleCode(): void
    {
        $shell = ShellContext::from(
            'Iskra',
            [new ShellNavItem('Articles', '/blog')],
            [],
            '/',
            ['sk_sk' => '/', 'en_us' => '/en/'],
            'sk_sk',
            ['sk_sk', 'en_us'],
            false,
        );

        $header = (new IskraTheme())->header($shell);

        self::assertStringContainsString('>SK</a>', $header, 'The pill reads SK, not SK_SK.');
        self::assertStringContainsString('>EN</a>', $header, 'The pill reads EN, not EN_US.');
        self::assertStringNotContainsString('SK_SK', $header, 'The market separator belongs in the URL, not in the label.');
        self::assertStringContainsString('hreflang="sk"', $header, 'The link still names the language it switches to.');
    }

    #[Test]
    public function theStylesheetCarriesADarkPaletteForKeyedOnTheSharedAttribute(): void
    {
        $css = file_get_contents(APP_BASE_PATH . '/modules/Themes/Iskra/assets/critical/iskra.css');

        self::assertIsString($css);
        self::assertMatchesRegularExpression(
            '/\[data-theme="dark"\] \{/',
            $css,
            'The pre-paint script writes data-theme; a palette keyed on anything else never applies.',
        );
        self::assertStringContainsString('--is-surface:', $css);
    }

    /**
     * One block owns the column, and the blocks inside it do not repeat it.
     *
     * The defect this pins is measured: five nested selectors carried the same
     * `width: min(...)` rule, so each level subtracted the gutter again and a
     * phone paid three of them.
     */
    #[Test]
    public function theColumnHasOneOwner(): void
    {
        $css = self::stylesheet();

        self::assertSame(
            1,
            substr_count($css, 'width: min('),
            'One declaration sets the column; a second copy subtracts the gutter again.',
        );

        $at = strpos($css, 'width: min(');
        self::assertIsInt($at);

        $previousClose = strrpos(substr($css, 0, $at), '}');
        $from = false === $previousClose ? 0 : $previousClose;
        $rule = substr($css, $from, $at - $from);

        self::assertStringContainsString('.is-main', $rule, 'The column block carries the width.');

        foreach (['.is-hero__inner', '.is-island__inner', '.is-section', '.is-article', '.is-error'] as $inner) {
            self::assertStringNotContainsString(
                $inner,
                $rule,
                $inner . ' sits inside the column and must not set a width of its own.',
            );
        }
    }

    /**
     * The gutter is one token with one narrow value, so a phone reads the
     * column the wide screen reads minus a smaller inset.
     */
    #[Test]
    public function thePhoneGutterIsTwoRem(): void
    {
        $css = self::stylesheet();
        $flat = preg_replace('/\s+/', ' ', $css) ?? $css;

        self::assertStringContainsString('--is-gutter: 3rem;', $flat, 'A wide screen keeps the three rem gutter.');
        self::assertStringContainsString(
            '@media (max-width: 40rem) { :root { --is-gutter: 2rem; } }',
            $flat,
            'The phone pays one rem each side, in the one place the token is declared.',
        );
    }

    #[Test]
    public function theStylesheetDeclaresTheThreeSharedFontNames(): void
    {
        $css = file_get_contents(APP_BASE_PATH . '/modules/Themes/Iskra/assets/critical/iskra.css');

        self::assertIsString($css);

        foreach (['--theme-font-title', '--theme-font-body', '--theme-font-mono'] as $name) {
            self::assertStringContainsString($name . ':', $css, $name . ' is the shared contract a module surface reads.');
        }
    }

    #[Test]
    public function theFaqOpensWithoutJavaScript(): void
    {
        $html = (new IskraTheme())->homepage(self::homepageContext());

        self::assertSame(
            3,
            substr_count($html, '<details'),
            'Every question is a server-rendered <details>, so a reader without scripts still gets the answer.',
        );
        self::assertStringContainsString('data-iskra-faq', $html, 'The island needs the hook it mounts over.');
        self::assertStringContainsString(
            'data-iskra-hint hidden',
            $html,
            'The hint is hidden until the island runs; promising behaviour without it is the claim this guards.',
        );
    }

    #[Test]
    public function theShellCopyWinsAndTheThemeIsTheFloor(): void
    {
        $own = (new IskraTheme())->homepage(PageContext::forHomepage(
            Request::create('GET', '/'),
            'iskra',
            'sk',
            copy: [
                'home.title' => 'Nadpis zo schránky',
                'home.faq0_question' => 'Otázka z prekladov',
            ],
        ));

        self::assertStringContainsString('Nadpis zo schránky', $own);
        self::assertStringContainsString('Otázka z prekladov', $own);
        self::assertStringContainsString('The questions answer themselves without it.', $own, 'A key the shell does not resolve keeps the theme default.');
    }

    #[Test]
    public function theRenderedPageInlinesTheThemesOwnStylesheet(): void
    {
        $html = FrontendLayout::render('Test', '<p>x</p>', theme: 'iskra');

        self::assertStringContainsString('<body class="iskra-shell">', $html);

        $theme = new IskraTheme();
        $authored = InlineCss::files($theme->criticalCss());
        $chunk = (new AssetManager($theme->bundle()))->entryCssUrls('critical')[0] ?? null;

        // The four module sheets are the theme's only stylesheet, inlined on
        // every surface. With a build the page carries what the bundler made of
        // them; without one it carries the sources, byte for byte.
        if (null === $chunk) {
            self::assertSame(
                $authored,
                self::inlinedCss($html),
                'The page without a build must carry the module sheets, which are the theme\'s only stylesheet.',
            );

            return;
        }

                // The file's bytes, with the single trailing newline it already carries:
        // the same joining rule the shell uses for every built stylesheet.
        self::assertSame(
            (string) file_get_contents(AppPaths::instance()->public(ltrim($chunk, '/'))),
            self::inlinedCss($html),
            'The page must inline the compiled `critical` chunk, not the module sources.',
        );
        self::assertStringNotContainsString(
            $authored,
            $html,
            'The page carries both the chunk and the sources it compiles: the shell answered twice.',
        );
    }

    /**
     * The bytes between the tags, the last file's trailing newline included.
     */
    private static function inlinedCss(string $html): string
    {
        $matched = preg_match('#<style nonce="__CSP_NONCE_PLACEHOLDER__">\n(.*?)</style>#s', $html, $matches);

        self::assertSame(1, $matched, 'The rendered document has no inlined `<style>` block.');

        return $matches[1];
    }

    private static function shell(): ShellContext
    {
        return ShellContext::from(
            'Iskra',
            [new ShellNavItem('Articles', '/blog')],
            [],
            '/',
            null,
            'sk',
            ['sk', 'en'],
            false,
        );
    }

    private static function article(string $slug, string $title): object
    {
        return (object) ['slug' => $slug, 'title' => $title, 'date' => '2026-12-08'];
    }

    /**
     * The sheet without its comments: a comment that names `width: min(...)`
     * must not read as a second declaration.
     */
    private static function stylesheet(): string
    {
        $css = file_get_contents(APP_BASE_PATH . '/modules/Themes/Iskra/assets/critical/iskra.css');

        self::assertIsString($css);

        return preg_replace('~/\*.*?\*/~s', '', $css) ?? $css;
    }

    private static function homepageContext(): PageContext
    {
        return PageContext::forHomepage(
            Request::create('GET', '/'),
            'iskra',
            'sk',
            latestArticles: [self::article('a', 'Prvý článok')],
        );
    }

    private static function indexContext(): PageContext
    {
        return PageContext::forBlogIndex(Request::create('GET', '/blog'), 'iskra', 'sk', [self::article('a', 'Prvý článok')]);
    }

    private static function searchContext(): PageContext
    {
        return PageContext::forBlogSearch(Request::create('GET', '/blog?q=x'), 'iskra', 'sk', 'x', [self::article('a', 'Prvý článok')]);
    }

    private static function articleContext(): PageContext
    {
        return PageContext::forBlogArticle(
            Request::create('GET', '/blog/a'),
            'iskra',
            'sk',
            'a',
            'Prvý článok',
            '<p>Body</p>',
            '2026-12-08',
            '',
            '',
            '',
            [],
            [],
        );
    }

    private static function tagsContext(): PageContext
    {
        return PageContext::forBlogTags(Request::create('GET', '/blog/tags'), 'iskra', 'sk', ['php'], ['php' => 1]);
    }

    private static function categoriesContext(): PageContext
    {
        return PageContext::forBlogCategories(Request::create('GET', '/blog/categories'), 'iskra', 'sk', ['web'], ['web' => 1]);
    }

    private static function authorContext(): PageContext
    {
        return PageContext::forAuthorProfile(
            Request::create('GET', '/authors/x'),
            'iskra',
            'sk',
            ['id' => 'x', 'name' => 'Autor', 'avatar' => null],
            [self::article('a', 'Prvý článok')],
            '2026',
        );
    }
}