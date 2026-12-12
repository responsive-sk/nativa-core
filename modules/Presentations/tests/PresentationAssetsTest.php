<?php

declare(strict_types = 1);

namespace Modules\Presentations\Tests;

use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Core\Interfaces\HTTP\Kernel;
use Modules\Core\Interfaces\HTTP\Router;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\PageCache\Application\Services\CacheInvalidator;
use Modules\Presentations\Application\Services\PresentationPageCache;
use Modules\Presentations\Application\Services\PresentationService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SqliteDatabase;

/**
 * PresentationAssetsTest — the three public surfaces and their build.
 *
 * The hero band, the deck document and the deck index each inline their own
 * sheet. Once `Frontend/packages/presentations` builds, the same three read the
 * compiled files instead: the band stays inline because it is the first
 * viewport, the deck links and scripts the hashed files, and the index adds one
 * stylesheet to the shell's head. The index build also emits an empty
 * `index-*.js`, which must never be served.
 *
 * The fallback is the other half: with `public/dist/presentations` moved away,
 * every page carries exactly the authored bytes it carried before the build
 * existed, and no `/dist/presentations/` URL appears anywhere. That half is
 * what makes the build an enhancement and not a dependency.
 */
final class PresentationAssetsTest extends TestCase
{
    use SqliteDatabase;

    /** @var list<int> */
    private array $ids = [];

    private ?string $database = null;

    private string $slug = '';

    private ?string $movedBuild = null;

    protected function setUp(): void
    {
        if (!class_exists(PresentationService::class)) {
            $this->markTestSkipped('Presentations is not installed — these surfaces live in this module.');
        }

        $this->pinSqliteDatabase();

        $file = tempnam(sys_get_temp_dir(), 'pr-assets-');

        self::assertIsString($file, 'the surfaces need a presentations database of their own.');

        $this->database = $file;
        putenv('DB_PRESENTATIONS=' . $file);
        DatabaseConnectionManager::resetInstance();

        $this->slug = 'test-' . bin2hex(random_bytes(5));

        $service = new PresentationService();
        $id = $service->create([
            'locale' => 'sk_SK',
            'slug' => $this->slug,
            'title' => 'Assets deck ' . $this->slug,
            'eyebrow' => 'Prezentácia',
            'summary' => 'A deck that the asset tests render.',
            'cta_label' => 'Otvoriť prezentáciu',
            'hero_media' => '',
            'mono_motion' => '0',
            'split' => '1',
            'status' => 'published',
        ]);

        $this->ids[] = $id;

        $service->addSlide($id, [
            'eyebrow' => '01',
            'title' => 'First slide',
            'body' => 'One sentence.',
            'media' => '',
            'media_alt' => '',
            'tone' => 'dark',
            'notes' => '',
        ]);
        $service->addSlide($id, [
            'eyebrow' => '02',
            'title' => 'Second slide',
            'body' => 'One sentence.',
            'media' => '',
            'media_alt' => '',
            'tone' => 'accent',
            'notes' => '',
        ]);

        $service->setHero($id, true);
    }

    protected function tearDown(): void
    {
        // PHPUnit runs tearDown() even after a skipped setUp().
        $this->restoreBuild();

        if (class_exists(PresentationService::class)) {
            $service = new PresentationService();

            foreach ($this->ids as $id) {
                $service->delete($id);
            }
        }

        $this->ids = [];

        putenv('DB_PRESENTATIONS');
        DatabaseConnectionManager::resetInstance();

        if (null !== $this->database && is_file($this->database)) {
            unlink($this->database);
        }

        $this->database = null;

        $this->restoreDatabaseEnvironment();
    }

    #[Test]
    public function theLandingCarriesTheCompiledHeroBytes(): void
    {
        $manifest = $this->manifest();
        $css = $this->builtFile((string) ($manifest['src/hero.ts']['css'][0] ?? ''));
        $js = $this->builtScript((string) ($manifest['src/hero.ts']['file'] ?? ''));

        $html = $this->html('/');

        self::assertStringContainsString(
            trim($css),
            $html,
            'The band does not carry the compiled hero sheet byte for byte.',
        );
        self::assertStringContainsString(
            trim($js),
            $html,
            'The band does not carry the compiled hero script byte for byte.',
        );
        self::assertStringNotContainsString(
            ".pr-hero {\n    position: relative;\n    display: grid;",
            $html,
            'The authored sheet survived, so the page carries its formatting.',
        );
        self::assertStringNotContainsString(
            'The landing hero, when a deck has more than one slide.',
            $html,
            'The authored script survived, so the page carries the authored motion.',
        );
        self::assertStringNotContainsString('import ', $js, 'The hero chunk must run as a classic inline script.');
        self::assertStringNotContainsString('export ', $js, 'The hero chunk must run as a classic inline script.');
    }

    #[Test]
    public function theDeckLinksAndScriptsTheHashedFiles(): void
    {
        $manifest = $this->manifest();
        $cssUrl = '/dist/' . self::bundle() . '/' . (string) ($manifest['src/deck.ts']['css'][0] ?? '');
        $jsUrl = '/dist/' . self::bundle() . '/' . (string) ($manifest['src/deck.ts']['file'] ?? '');

        self::assertNotSame('/dist/' . self::bundle() . '/', $cssUrl, 'The deck row names no CSS file.');
        self::assertNotSame('/dist/' . self::bundle() . '/', $jsUrl, 'The deck row names no script file.');

        $html = $this->html('/prezentacie/' . $this->slug);

        self::assertStringContainsString(
            '<link rel="stylesheet" href="' . $cssUrl . '">',
            $html,
            'The deck document does not link its hashed sheet.',
        );
        self::assertStringContainsString(
            '<script type="module" src="' . $jsUrl . '"></script>',
            $html,
            'The deck document does not tag its hashed script.',
        );
        self::assertStringNotContainsString(
            ":root {\n    --pr-bg: #08090c;",
            $html,
            'The authored deck sheet survived, so the document still inlines it.',
        );
    }

    #[Test]
    public function theIndexHeadLinksTheHashedSheetAndTagsNoScript(): void
    {
        $manifest = $this->manifest();
        $cssUrl = '/dist/' . self::bundle() . '/' . (string) ($manifest['src/index.ts']['css'][0] ?? '');
        $scriptUrl = '/dist/' . self::bundle() . '/' . (string) ($manifest['src/index.ts']['file'] ?? '');

        self::assertNotSame('/dist/' . self::bundle() . '/', $cssUrl, 'The index row names no CSS file.');

        $html = $this->html('/prezentacie');
        $head = substr($html, 0, (int) strpos($html, '</head>'));
        $link = '<link rel="stylesheet" href="' . $cssUrl . '">';

        self::assertStringContainsString($link, $head, 'The index sheet did not reach the shell head.');
        self::assertGreaterThan(
            strrpos($head, '</style>'),
            strpos($head, $link),
            'The index sheet is linked before the theme block, so the theme wins the cascade.',
        );
        self::assertStringNotContainsString(
            ".pr-index {\n    width: min(72rem, 100% - 3rem);",
            $html,
            'The authored index sheet survived, so the page still inlines it.',
        );
        self::assertStringNotContainsString(
            $scriptUrl,
            $html,
            'The index page tags the empty build chunk, which must never be served.',
        );
    }

    #[Test]
    public function withoutTheBuildEverySurfaceCarriesTheAuthoredBytes(): void
    {
        $this->moveBuild();

        $landing = $this->html('/');
        $deck = $this->html('/prezentacie/' . $this->slug);
        $index = $this->html('/prezentacie');

        self::assertStringContainsString(
            ".pr-hero {\n    position: relative;\n    display: grid;",
            $landing,
            'Without the build the band does not carry the authored sheet.',
        );
        self::assertStringContainsString(
            ":root {\n    --pr-bg: #08090c;",
            $deck,
            'Without the build the deck does not carry the authored sheet.',
        );
        self::assertStringContainsString(
            ".pr-index {\n    width: min(72rem, 100% - 3rem);",
            $index,
            'Without the build the index does not carry the authored sheet.',
        );

        foreach (['the landing' => $landing, 'the deck' => $deck, 'the index' => $index] as $surface => $html) {
            self::assertStringNotContainsString(
                '/dist/' . self::bundle() . '/',
                $html,
                'Without the build, ' . $surface . ' still names a compiled file.',
            );
        }

        self::assertStringContainsString('<script type="module"', $deck, 'The authored deck script stays inline.');
        self::assertStringNotContainsString(
            'href="/dist/' . self::bundle() . '/',
            $index,
            'Without the build the index head carries a compiled stylesheet.',
        );
    }

    private static function bundle(): string
    {
        return 'presentations';
    }

    /**
     * @return array<string, array{file?: string, css?: list<string>}>
     */
    private function manifest(): array
    {
        $path = AppPaths::instance()->public('dist/' . self::bundle() . '/manifest.json');

        if (!is_file($path)) {
            $this->markTestSkipped('public/dist/' . self::bundle() . '/manifest.json is absent; run `make assets`.');
        }

        /** @var array<string, array{file?: string, css?: list<string>}>|null $decoded */
        $decoded = json_decode((string) file_get_contents($path), true);

        self::assertIsArray($decoded, 'The presentations manifest is not JSON.');
        self::assertNotSame([], $decoded, 'The presentations manifest is empty.');

        return $decoded;
    }

    private function builtFile(string $file): string
    {
        self::assertNotSame('', $file, 'The manifest names no file.');

        $bytes = file_get_contents(AppPaths::instance()->public('dist/' . self::bundle() . '/' . $file));

        self::assertIsString($bytes, 'The manifest names a file that is not on disk: ' . $file);

        return $bytes;
    }

    private function builtScript(string $file): string
    {
        self::assertStringEndsWith('.js', $file, 'The hero row names no script.');

        return $this->builtFile($file);
    }

    /**
     * Move the built bundle aside for one assertion, restoring it in
     * `tearDown()` even when the test fails. The move stays inside
     * `public/dist`, so it is a rename on one filesystem.
     */
    private function moveBuild(): void
    {
        $build = AppPaths::instance()->public('dist/' . self::bundle());

        if (!is_dir($build)) {
            $this->markTestSkipped('public/dist/' . self::bundle() . ' is absent, so there is no build to move.');
        }

        $aside = AppPaths::instance()->public('dist/.' . self::bundle() . '-off');

        if (is_dir($aside)) {
            self::fail('A previous run left ' . $aside . ' behind; remove it before trusting this test.');
        }

        self::assertTrue(rename($build, $aside), 'The built bundle could not be moved aside.');

        $this->movedBuild = $aside;
        $this->invalidatePages();
    }

    private function restoreBuild(): void
    {
        if (null === $this->movedBuild) {
            return;
        }

        $build = AppPaths::instance()->public('dist/' . self::bundle());
        rename($this->movedBuild, $build);
        $this->movedBuild = null;
        $this->invalidatePages();
    }

    /**
     * A cached page is the whole answer, so a test that swaps the build under
     * the routes must drop the pages that were built against the other one.
     */
    private function invalidatePages(): void
    {
        if (class_exists(PresentationPageCache::class) && class_exists(CacheInvalidator::class)) {
            PresentationPageCache::invalidate();
        }
    }

    private function html(string $path): string
    {
        $kernel = new Kernel(new Router([APP_BASE_PATH . '/src/Modules']));
        $response = $kernel->handle(Request::create('GET', $path));

        self::assertSame(200, $response->getStatusCode(), $path . ' must render.');

        return $response->getContent();
    }
}
