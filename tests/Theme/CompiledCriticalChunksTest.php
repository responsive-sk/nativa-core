<?php

declare(strict_types = 1);

namespace Tests\Theme;

use Modules\Core\Application\Services\AssetManager;
use Modules\Core\Application\Services\View\InlineCss;
use Modules\Core\Application\Services\View\InlineJs;
use Modules\Core\Domain\Contracts\ThemeModule;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Core\Interfaces\HTTP\FrontendLayout;
use Modules\Core\Interfaces\HTTP\ThemeRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * CompiledCriticalChunksTest: the reader half of the compiled `critical` row.
 *
 * A theme's build can carry one reserved entry, `critical`, whose row names a
 * CSS file and a JavaScript file from the same build. `AssetManager` is the
 * only reader of that row, so this file pins what it answers: the row's CSS
 * URLs, the row's script bytes, and empty answers when either the row or its
 * file is absent. The layout preference and the rendered page are pinned by
 * this class too, once the shell reads the row.
 *
 * The subject is discovered, never named: every bundle `AssetManager` knows is
 * asked for a manifest on disk, and the built ones are read. A tree with no
 * build skips, like the rest of `tests/Theme/`.
 *
 * One case needs a manifest the build did not write: a row whose asset was
 * pruned. It edits the built manifest, asserts, and restores the exact bytes in
 * `finally`, because `public/dist` is build output and a test may not leave it
 * describing files it does not have.
 */
final class CompiledCriticalChunksTest extends TestCase
{
    /** @var list<string>|null built bundle names, resolved once */
    private static ?array $bundles = null;

    protected function setUp(): void
    {
        if ([] === self::builtBundles()) {
            $this->markTestSkipped('No known bundle has a manifest under public/dist, so there is no row to read; run `make assets`.');
        }
    }

    protected function tearDown(): void
    {
        // PHPUnit runs tearDown() even after a skipped setUp(); keep it a no-op
        // so the skip is not followed by a second failure.
    }

    #[Test]
    public function aBuiltCriticalEntryAnswersItsCssAndItsScript(): void
    {
        $bundle = $this->bundleWithCriticalRow();

        if (null === $bundle) {
            $this->markTestSkipped('No built bundle carries a `critical` row, so the compiled path has nothing to read.');
        }

        $row = self::manifest($bundle)['src/critical.ts'];
        $cssFiles = $row['css'] ?? [];
        $scriptFile = $row['file'] ?? '';

        $this->assertNotSame([], $cssFiles, 'The `critical` row names no CSS file, so the reader would inline the fallback.');
        $this->assertNotSame('', $scriptFile, 'The `critical` row names no script file.');

        $assets = new AssetManager($bundle);

        $this->assertSame(
            array_map(static fn (string $file): string => '/dist/' . $bundle . '/' . $file, $cssFiles),
            $assets->entryCssUrls('critical'),
            'The reader does not answer the row\'s own CSS files in manifest order.',
        );

        $script = $assets->entryScript('critical');

        $this->assertNotNull($script, 'The row names a script and the reader answered nothing.');
        $this->assertSame(
            (string) file_get_contents(self::path($bundle, $scriptFile)),
            $script,
            'The reader does not answer the row\'s script bytes.',
        );

        foreach ($cssFiles as $file) {
            $this->assertFileExists(self::path($bundle, $file), sprintf('The manifest names %s, which is not on disk.', $file));
        }
    }

    #[Test]
    public function aBundleWithoutTheCompiledEntryAnswersEmpty(): void
    {
        $bundles = array_values(array_filter(
            self::builtBundles(),
            static fn (string $bundle): bool => !isset(self::manifest($bundle)['src/critical.ts']),
        ));

        if ([] === $bundles) {
            $this->markTestSkipped('Every built bundle carries a `critical` row, so the absent-row answer has no subject here.');
        }

        foreach ($bundles as $bundle) {
            $assets = new AssetManager($bundle);

            $this->assertSame([], $assets->entryCssUrls('critical'), sprintf('`%s` has no `critical` row and the reader answered CSS.', $bundle));
            $this->assertNull($assets->entryScript('critical'), sprintf('`%s` has no `critical` row and the reader answered a script.', $bundle));
        }
    }

    #[Test]
    public function aRowWhoseFileIsGoneAnswersEmpty(): void
    {
        $bundle = $this->bundleWithCriticalRow();

        if (null === $bundle) {
            $this->markTestSkipped('No built bundle carries a `critical` row, so the pruned-asset case has no manifest to edit.');
        }

        $manifestPath = self::bundlePath($bundle) . '/manifest.json';
        $original = (string) file_get_contents($manifestPath);

        $decoded = self::manifest($bundle);
        $decoded['src/critical-gone.ts'] = [
            'file' => 'assets/critical-gone-00000000.js',
            'css' => ['assets/critical-gone-00000000.css'],
            'isEntry' => true,
        ];
        // A CSS-only row names its sheet in `file`; the script reader must not
        // answer it, which is the shape that keeps the two readers apart.
        $decoded['src/critical-css.ts'] = ['file' => 'assets/critical-css-00000000.css', 'isEntry' => true];

        try {
            file_put_contents(
                $manifestPath,
                (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            );

            $assets = new AssetManager($bundle);

            $this->assertSame(
                [],
                $assets->entryCssUrls('critical-gone'),
                'A row whose CSS file is gone answered a URL the page cannot read.',
            );
            $this->assertNull(
                $assets->entryScript('critical-gone'),
                'A row whose script file is gone answered bytes the page cannot read.',
            );
            $this->assertNull(
                $assets->entryScript('critical-css'),
                'A CSS-only row answered a script; the `.js` guard did not hold.',
            );
        } finally {
            file_put_contents($manifestPath, $original);
        }
    }

    #[Test]
    public function theInlineStyleIsTheBuiltCriticalChunk(): void
    {
        $row = $this->criticalRow();

        if (null === $row) {
            $this->markTestSkipped('No built theme carries a `critical` row, so the page has no compiled stylesheet to inline.');
        }

        [$bundle, $theme, $entry] = $row;

        $html = FrontendLayout::render('Test', '<p>x</p>', theme: $theme->name());
        $expected = '';

        foreach ($entry['css'] ?? [] as $file) {
            $bytes = (string) file_get_contents(self::path($bundle, $file));
            $expected .= str_ends_with($bytes, "\n") ? $bytes : $bytes . "\n";
        }

        $this->assertNotSame('', $expected, 'The `critical` row names no stylesheet to compare against.');
        $this->assertSame(
            $expected,
            $this->inlinedCss($html),
            sprintf('The `%s` page does not inline the compiled `critical` CSS: another route answered.', $theme->name()),
        );
    }

    #[Test]
    public function thePrePaintScriptIsTheBuiltCriticalChunk(): void
    {
        $row = $this->criticalRow();

        if (null === $row) {
            $this->markTestSkipped('No built theme carries a `critical` row, so the page has no compiled pre-paint script to inline.');
        }

        [$bundle, $theme, $entry] = $row;
        $scriptFile = $entry['file'] ?? '';

        $html = FrontendLayout::render('Test', '<p>x</p>', theme: $theme->name());

        $this->assertSame(
            self::scriptProgramme((string) file_get_contents(self::path($bundle, $scriptFile))),
            self::scriptProgramme($this->firstInlineScript($html)),
            sprintf('The `%s` pre-paint block is not the compiled `critical` script.', $theme->name()),
        );
    }

    /**
     * The tree the change must not move: no build, so no row, and the page is
     * the one this theme rendered before the entry existed.
     *
     * The bundle directory is moved aside for the render and restored in
     * `finally`; `public/dist` is build output, and a test may not leave it
     * renamed.
     */
    #[Test]
    public function aTreeWithoutTheBuildInlinesTheAuthoredFiles(): void
    {
        $row = $this->criticalRow();

        if (null === $row) {
            $this->markTestSkipped('No built theme carries a `critical` row, so there is no compiled page to fall back from.');
        }

        [$bundle, $theme] = $row;

        // A theme with its own pre-paint block keeps it without a build; the
        // shared-script expectation below belongs to the compiled theme.
        if ('' !== $theme->themeInitScript()) {
            $this->markTestSkipped(sprintf('`%s` ships its own pre-paint script, so the shared fallback has no subject here.', $theme->name()));
        }

        $dist = self::bundlePath($bundle);
        $aside = $dist . '.test-away';

        rename($dist, $aside);

        try {
            $html = FrontendLayout::render('Test', '<p>x</p>', theme: $theme->name());

            $this->assertSame(
                InlineCss::files($theme->criticalCss()),
                $this->inlinedCss($html),
                sprintf('The `%s` page without its build does not inline the authored critical files.', $theme->name()),
            );

            $this->assertSame(
                self::scriptProgramme(InlineJs::file('Modules/Core/Interfaces/HTTP/assets/scripts/theme-init.js')),
                self::scriptProgramme($this->firstInlineScript($html)),
                'The pre-paint block without a build is not the shared authored script.',
            );
        } finally {
            rename($aside, $dist);
        }
    }

    /**
     * The built bundle that carries the row, its theme and the row itself.
     *
     * @return array{string, ThemeModule, array{file?: string, css?: list<string>}}|null
     */
    private function criticalRow(): ?array
    {
        $bundle = $this->bundleWithCriticalRow();

        if (null === $bundle) {
            return null;
        }

        $theme = self::themeForBundle($bundle);

        if (null === $theme) {
            return null;
        }

        return [$bundle, $theme, self::manifest($bundle)['src/critical.ts']];
    }

    /**
     * The bytes between the tags, the file's own trailing newline included.
     */
    private function inlinedCss(string $html): string
    {
        $matched = preg_match('#<style nonce="__CSP_NONCE_PLACEHOLDER__">\n(.*?)</style>#s', $html, $matches);

        $this->assertSame(1, $matched, 'The rendered document has no inlined `<style>` block.');

        return $matches[1];
    }

    /**
     * A script's programme with the block's indentation removed.
     *
     * The layout indents every line of the body by four spaces to sit with the
     * rest of `<head>`, so the bytes differ from the file by leading whitespace
     * alone. The programme is what the block must carry, so that is what is
     * compared.
     */
    private static function scriptProgramme(string $body): string
    {
        return (string) preg_replace('/^[ \t]+/m', '', trim($body));
    }

    /**
     * The first inline `<script>` of the document: the pre-paint block. A block
     * with `type=` is data (JSON-LD) and is skipped.
     */
    private function firstInlineScript(string $html): string
    {
        $matched = preg_match('#<script nonce="__CSP_NONCE_PLACEHOLDER__">(.*?)</script>#s', $html, $matches);

        $this->assertSame(1, $matched, 'The rendered document has no inline `<script>` block.');

        return $matches[1];
    }

    /**
     * The first built bundle whose manifest carries a resolved `critical` entry.
     */
    private function bundleWithCriticalRow(): ?string
    {
        foreach (self::builtBundles() as $bundle) {
            if (isset(self::manifest($bundle)['src/critical.ts'])) {
                return $bundle;
            }
        }

        return null;
    }

    /**
     * Bundles `AssetManager` resolves and whose manifest is on disk.
     *
     * @return list<string>
     */
    private static function builtBundles(): array
    {
        if (null !== self::$bundles) {
            return self::$bundles;
        }

        $built = [];
        foreach (AssetManager::knownBundles() as $bundle) {
            if (is_file(self::bundlePath($bundle) . '/manifest.json')) {
                $built[] = $bundle;
            }
        }

        return self::$bundles = $built;
    }

    /**
     * @return array<string, array{file?: string, css?: list<string>}>
     */
    private static function manifest(string $bundle): array
    {
        $decoded = json_decode((string) file_get_contents(self::bundlePath($bundle) . '/manifest.json'), true);

        if (!is_array($decoded)) {
            return [];
        }

        /** @var array<string, array{file?: string, css?: list<string>}> $decoded */
        return $decoded;
    }

    private static function bundlePath(string $bundle): string
    {
        return AppPaths::instance()->public('dist/' . $bundle);
    }

    private static function path(string $bundle, string $file): string
    {
        return self::bundlePath($bundle) . '/' . $file;
    }

    /**
     * The theme whose `bundle()` is this bundle.
     */
    private static function themeForBundle(string $bundle): ?ThemeModule
    {
        foreach (array_keys(ThemeRegistry::all()) as $name) {
            $theme = ThemeRegistry::get($name);

            if (null !== $theme && $theme->bundle() === $bundle) {
                return $theme;
            }
        }

        return null;
    }
}
