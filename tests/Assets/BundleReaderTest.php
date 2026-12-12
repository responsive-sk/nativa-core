<?php

declare(strict_types = 1);

namespace Tests\Assets;

use Modules\Core\Application\Services\AssetManager;
use Modules\Core\Application\Services\View\InlineCss;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Core\Interfaces\HTTP\ThemeResolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * BundleReaderTest: the reader half of a module bundle.
 *
 * A module owns a bundle name (`presentations`), and the reader for it is
 * `AssetManager::forBundle()`. That name is deliberately not in
 * `AssetManager::knownBundles()`, which is the theme list: a module naming its
 * own bundle must bypass the whitelist without widening it, because widening it
 * would make the theme fallback answer for a name no theme owns.
 *
 * The subject is the built manifest under `public/dist/presentations/`. A tree
 * without a build skips, like the rest of the theme-facing reader tests; the
 * rows are read from that manifest rather than pinned as hashes.
 *
 * `InlineCss::urls()` is pinned here too, because it is the other reader a
 * module bundle needs: the landing band inlines these bytes, so the joining
 * rule (exactly one newline per file) has to be one function and not a copy.
 */
final class BundleReaderTest extends TestCase
{
    protected function setUp(): void
    {
        if (!is_file(self::manifestPath())) {
            $this->markTestSkipped('public/dist/' . self::bundle() . '/manifest.json is absent; run `make assets`.');
        }
    }

    protected function tearDown(): void
    {
        // PHPUnit runs tearDown() even after a skipped setUp(); keep it a no-op
        // so the skip is not followed by a second failure.
    }

    #[Test]
    public function aModuleBundleIsReadByName(): void
    {
        $assets = (new AssetManager())->forBundle(self::bundle());

        $this->assertTrue(
            $assets->isAvailable(),
            'forBundle() did not read public/dist/' . self::bundle() . '/manifest.json.',
        );

        $manifest = self::manifest();

        foreach (['hero', 'deck', 'index'] as $key) {
            $row = $manifest['src/' . $key . '.ts'] ?? [];
            $cssFiles = $row['css'] ?? [];

            $this->assertNotSame([], $cssFiles, 'The ' . $key . ' row names no CSS file.');

            $this->assertSame(
                array_map(
                    static fn (string $file): string => '/dist/' . self::bundle() . '/' . $file,
                    $cssFiles,
                ),
                $assets->entryCssUrls($key),
                'The reader did not answer the ' . $key . ' row\'s CSS URLs.',
            );

            foreach ($assets->entryCssUrls($key) as $url) {
                $this->assertFileExists(
                    AppPaths::instance()->public(ltrim($url, '/')),
                    'The reader answered a URL whose file is not on disk: ' . $url,
                );
            }
        }

        foreach (['hero', 'deck'] as $key) {
            $script = $assets->entryScript($key);

            $this->assertNotNull($script, 'The ' . $key . ' row names a script and the reader answered nothing.');
            $this->assertNotSame('', trim($script), 'The ' . $key . ' script is empty.');
            $this->assertStringNotContainsString(
                'import ',
                $script,
                'The ' . $key . ' chunk carries module syntax, which the inline hero block cannot execute.',
            );
        }

        // The index entry is CSS-only; the build still writes an empty
        // `index-*.js` beside its sheet (measured 2026-12-09). It must never be
        // served, so the reader may answer '' or null, never bytes.
        $indexScript = $assets->entryScript('index');

        $this->assertTrue(
            null === $indexScript || '' === $indexScript,
            'The index entry answered a script, but that entry is a stylesheet.',
        );
    }

    #[Test]
    public function aMissingBundleAnswersEmptyRatherThanAnotherBundle(): void
    {
        $assets = (new AssetManager())->forBundle('no-such-module-bundle');

        $this->assertFalse($assets->isAvailable(), 'A missing bundle answered a manifest.');
        $this->assertSame([], $assets->entryCssUrls('hero'), 'A missing bundle answered CSS URLs.');
        $this->assertNull($assets->jsUrl('hero'), 'A missing bundle answered a script URL.');
        $this->assertNull($assets->entryScript('hero'), 'A missing bundle answered script bytes.');
    }

    #[Test]
    public function theThemeConstructorStillFallsBackToTheKernel(): void
    {
        $kernel = new AssetManager(ThemeResolver::KERNEL_THEME);
        $unknown = new AssetManager('no-such-theme');
        $module = new AssetManager(self::bundle());

        $this->assertSame(
            $kernel->isAvailable(),
            $unknown->isAvailable(),
            'An unknown theme name stopped resolving to the kernel bundle.',
        );

        $this->assertSame(
            $kernel->isAvailable(),
            $module->isAvailable(),
            'The theme constructor accepted the module bundle name, so the whitelist is no longer the theme list.',
        );

        $this->assertTrue(
            (new AssetManager())->forBundle(self::bundle())->isAvailable(),
            'forBundle() rejected the module bundle name.',
        );
    }

    #[Test]
    public function inlineUrlsJoinsWithExactlyOneNewline(): void
    {
        $heroFile = self::manifest()['src/hero.ts']['css'][0] ?? '';
        $indexFile = self::manifest()['src/index.ts']['css'][0] ?? '';

        $this->assertNotSame('', $heroFile, 'The hero row names no CSS file.');
        $this->assertNotSame('', $indexFile, 'The index row names no CSS file.');

        $heroUrl = '/dist/' . self::bundle() . '/' . $heroFile;
        $indexUrl = '/dist/' . self::bundle() . '/' . $indexFile;

        $one = InlineCss::urls([$heroUrl]);

        $this->assertStringEndsWith("\n", $one, 'The inlined block does not end with one newline.');
        $this->assertStringNotContainsString("\n\n", $one, 'The inlined block carries a blank line between rules.');

        $two = InlineCss::urls([$heroUrl, $indexUrl]);

        $this->assertSame(
            $one . InlineCss::urls([$indexUrl]),
            $two,
            'Two files are not joined by exactly one newline.',
        );

        $this->assertSame('', InlineCss::urls(['/dist/' . self::bundle() . '/assets/missing.css']), 'A missing file answered bytes.');
        $this->assertSame('', InlineCss::urls([]), 'An empty list answered bytes.');
    }

    private static function bundle(): string
    {
        return 'presentations';
    }

    private static function manifestPath(): string
    {
        return AppPaths::instance()->public('dist/' . self::bundle() . '/manifest.json');
    }

    /**
     * @return array<string, array{file?: string, css?: list<string>}>
     */
    private static function manifest(): array
    {
        /** @var array<string, array{file?: string, css?: list<string>}>|null $decoded */
        $decoded = json_decode((string) file_get_contents(self::manifestPath()), true);

        return $decoded ?? [];
    }
}
