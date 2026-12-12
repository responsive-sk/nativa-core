<?php

declare(strict_types = 1);

namespace Modules\Site\Tests;

use Modules\Core\Application\Services\View\InlineCss;
use Modules\Core\Application\Services\View\InlineJs;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Core\Interfaces\HTTP\Kernel;
use Modules\Core\Interfaces\HTTP\Router;
use Modules\PageCache\Application\Services\CacheInvalidator;
use Modules\Site\Application\SiteAssets;
use Modules\Site\Interfaces\HTTP\SiteHomepageSurface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SiteAssetsTest — the landing's sheet and diagram loader, built or authored.
 *
 * `Frontend/packages/site` compiles `homepage.css` and the `diagram` loader.
 * The landing keeps both inline, so the only difference a build makes is the
 * bytes between the tags: minified when `public/dist/site` exists, authored
 * when it does not. No `/dist/site/` URL reaches the page either way.
 *
 * The loader is read through `SiteAssets` directly, because the landing emits
 * it only for a theme whose bundle carries a `diagram` chunk; the default
 * theme of the database jobs does not, and the sheet is the half every theme
 * renders.
 */
final class SiteAssetsTest extends TestCase
{
    private ?string $movedBuild = null;

    protected function setUp(): void
    {
        if (!class_exists(SiteHomepageSurface::class)) {
            $this->markTestSkipped('Site is not installed — the landing lives in this module.');
        }
    }

    protected function tearDown(): void
    {
        // PHPUnit runs tearDown() even after a skipped setUp().
        $this->restoreBuild();
    }

    #[Test]
    public function theLandingCarriesTheCompiledSheet(): void
    {
        $manifest = $this->manifest();
        $css = $this->builtFile((string) ($manifest['src/homepage.ts']['css'][0] ?? ''));

        $html = $this->page();

        self::assertStringContainsString(
            trim($css),
            $html,
            'The landing does not carry the compiled sheet byte for byte.',
        );
        self::assertStringNotContainsString(
            InlineCss::file(self::homepageCssPath()),
            $html,
            'The authored sheet survived, so the page carries its formatting.',
        );
        self::assertStringNotContainsString(
            '/dist/site/',
            $html,
            'The landing links a bundle URL, but the sheet stays inline.',
        );
    }

    #[Test]
    public function theDiagramLoaderAnswersTheCompiledChunk(): void
    {
        $manifest = $this->manifest();
        $js = $this->builtFile((string) ($manifest['src/diagram.ts']['file'] ?? ''));

        $assets = new SiteAssets();

        self::assertSame(trim($js), trim($assets->diagramScript()), 'The loader does not answer the compiled bytes.');
        self::assertStringNotContainsString(
            InlineJs::file(self::diagramJsPath()),
            $assets->diagramScript(),
            'The loader still answers the authored file.',
        );
        self::assertStringContainsString(
            'dataset.diagramChunk',
            $js,
            'The compiled loader must keep the runtime target it imports.',
        );
        self::assertSame(
            1,
            preg_match_all('/\bimport\s*\(/', $js),
            'The loader carries one dynamic import and no static module edge.',
        );
    }

    #[Test]
    public function withoutTheBuildBothAssetsAnswerTheAuthoredBytes(): void
    {
        $authoredCss = InlineCss::file(self::homepageCssPath());
        $authoredJs = InlineJs::file(self::diagramJsPath());

        self::assertNotSame('', $authoredCss, 'The authored sheet is missing.');
        self::assertNotSame('', $authoredJs, 'The authored loader is missing.');

        $this->moveBuild();

        $assets = new SiteAssets();

        self::assertSame($authoredCss, $assets->homepageCss(), 'Without the build the sheet is not the authored file.');
        self::assertSame($authoredJs, $assets->diagramScript(), 'Without the build the loader is not the authored file.');

        $html = $this->page();

        self::assertStringContainsString($authoredCss, $html, 'Without the build the landing does not carry the authored sheet.');
        self::assertStringNotContainsString('/dist/site/', $html, 'Without the build the landing names a compiled file.');
    }

    private static function homepageCssPath(): string
    {
        return 'Modules/Site/Interfaces/HTTP/assets/styles/homepage.css';
    }

    private static function diagramJsPath(): string
    {
        return 'Modules/Site/Interfaces/HTTP/assets/scripts/homepage-diagram.js';
    }

    /**
     * @return array<string, array{file?: string, css?: list<string>}>
     */
    private function manifest(): array
    {
        $path = AppPaths::instance()->public('dist/site/manifest.json');

        if (!is_file($path)) {
            $this->markTestSkipped('public/dist/site/manifest.json is absent; run `make assets`.');
        }

        /** @var array<string, array{file?: string, css?: list<string>}>|null $decoded */
        $decoded = json_decode((string) file_get_contents($path), true);

        self::assertIsArray($decoded, 'The site manifest is not JSON.');
        self::assertNotSame([], $decoded, 'The site manifest is empty.');

        return $decoded;
    }

    private function builtFile(string $file): string
    {
        self::assertNotSame('', $file, 'The manifest names no file.');

        $bytes = file_get_contents(AppPaths::instance()->public('dist/site/' . $file));

        self::assertIsString($bytes, 'The manifest names a file that is not on disk: ' . $file);

        return $bytes;
    }

    private function page(): string
    {
        $this->invalidate();

        $kernel = new Kernel(new Router([APP_BASE_PATH . '/src/Modules']));
        $response = $kernel->handle(Request::create('GET', '/'));

        self::assertSame(200, $response->getStatusCode(), 'The landing must render.');

        return $response->getContent();
    }

    /**
     * Move the built bundle aside for one assertion, restoring it in
     * `tearDown()` even when the test fails. The move stays inside
     * `public/dist`, so it is a rename on one filesystem.
     */
    private function moveBuild(): void
    {
        $build = AppPaths::instance()->public('dist/site');

        if (!is_dir($build)) {
            $this->markTestSkipped('public/dist/site is absent, so there is no build to move.');
        }

        $aside = AppPaths::instance()->public('dist/.site-off');

        if (is_dir($aside)) {
            self::fail('A previous run left ' . $aside . ' behind; remove it before trusting this test.');
        }

        self::assertTrue(rename($build, $aside), 'The built bundle could not be moved aside.');

        $this->movedBuild = $aside;
        $this->invalidate();
    }

    private function restoreBuild(): void
    {
        if (null === $this->movedBuild) {
            return;
        }

        rename($this->movedBuild, AppPaths::instance()->public('dist/site'));
        $this->movedBuild = null;
        $this->invalidate();
    }

    /**
     * A cached page is the whole answer, so a test that swaps the build under
     * the route must drop the page that was built against the other one.
     */
    private function invalidate(): void
    {
        if (class_exists(CacheInvalidator::class)) {
            CacheInvalidator::invalidate('/');
        }
    }
}
