<?php

declare(strict_types = 1);

namespace Modules\Presentations\Tests;

use Modules\Core\Application\Services\HomepageSectionRegistry;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Core\Interfaces\HTTP\Kernel;
use Modules\Core\Interfaces\HTTP\Router;
use Modules\Presentations\Application\Services\PresentationService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SqliteDatabase;

/**
 * PresentationHeroTest — the landing opens with a deck only when one is flagged.
 *
 * The hero is the site's most visible band, so the flag is off until the
 * operator turns it on: no flag, a draft flag or an empty deck all leave the
 * site's own hero in place, which is the fallback the landing keeps.
 *
 * `DB_PRESENTATIONS` points at a throwaway file, so a fixture that flags
 * itself hero writes no flag and no `updated_at` into the developer's deck
 * store. The flag is operator state; a test that cleared it and then restored
 * it would still be rewriting the row it never meant to touch.
 */
final class PresentationHeroTest extends TestCase
{
    use SqliteDatabase;

    /** @var list<int> */
    private array $ids = [];

    /** @var list<string> */
    private array $files = [];

    private ?string $database = null;

    protected function setUp(): void
    {
        if (!class_exists(PresentationService::class)) {
            $this->markTestSkipped('Presentations is not installed — the hero lives in this module.');
        }

        $this->pinSqliteDatabase();

        $file = tempnam(sys_get_temp_dir(), 'pr-hero-');

        self::assertIsString($file, 'the hero band needs a presentations database of its own.');

        $this->database = $file;
        putenv('DB_PRESENTATIONS=' . $file);
        DatabaseConnectionManager::resetInstance();

        HomepageSectionRegistry::reset();
    }

    protected function tearDown(): void
    {
        // PHPUnit runs tearDown() even when setUp() skipped, and in an export
        // that carries the catalogue without installing this module the class
        // below does not exist. Every service call is guarded for that reason;
        // the file cleanup is not, because it needs nothing from the module.
        $service = class_exists(PresentationService::class) ? new PresentationService() : null;

        if (null !== $service) {
            foreach ($this->ids as $id) {
                $service->delete($id);
            }
        }

        $this->ids = [];

        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $this->files = [];

        putenv('DB_PRESENTATIONS');
        DatabaseConnectionManager::resetInstance();

        if (null !== $this->database && is_file($this->database)) {
            unlink($this->database);
        }

        $this->database = null;

        $this->restoreDatabaseEnvironment();
        HomepageSectionRegistry::reset();
    }

    #[Test]
    public function theHeroComesFromTheFlaggedDeck(): void
    {
        $slug = $this->deck('published', hero: true);

        $html = $this->page('/');

        self::assertStringContainsString('<section class="pr-hero', $html, 'A flagged deck opens the landing.');
        self::assertStringContainsString('Hero slide one', $html, 'The band carries the deck’s first slide.');
        self::assertStringContainsString('/prezentacie/' . $slug, $html, 'The call opens the deck.');
        self::assertStringContainsString('pr-hero__scrim', $html, 'The media needs its scrim to stay readable.');
    }

    #[Test]
    public function aDraftDeckIsNotAHero(): void
    {
        $slug = $this->deck('draft', hero: true);

        $html = $this->page('/');

        self::assertStringNotContainsString('<section class="pr-hero', $html, 'A draft deck cannot open the landing.');
        self::assertStringNotContainsString('Hero slide one', $html);
        self::assertStringContainsString($this->homePageTitle(), $html, 'The site keeps its own hero.');
        self::assertStringNotContainsString('/prezentacie/' . $slug, $html);
    }

    #[Test]
    public function theHeroIsEscapedAndLocal(): void
    {
        $slug = $this->deck('published', hero: true, title: 'Hero <script>alert(1)</script>', media: '/etc/passwd');

        $html = $this->page('/');

        self::assertStringContainsString('Hero &lt;script&gt;alert(1)&lt;/script&gt;', $html, 'The title is text, not an element.');
        self::assertStringNotContainsString('Hero <script>alert(1)</script>', $html);
        self::assertStringNotContainsString('/etc/passwd', $html, 'A path outside the uploads directory is not rendered.');
        self::assertStringContainsString('<section class="pr-hero', $html);
        self::assertStringContainsString('/prezentacie/' . $slug, $html);
    }

    #[Test]
    public function aRemoteHeroImageIsRendered(): void
    {
        $this->deck('published', hero: true, media: 'https://res.cloudinary.com/epithemic/image/upload/blog/ebpf-attestation');

        $html = $this->page('/');

        self::assertStringContainsString(
            'data-hero-media src="https://res.cloudinary.com/epithemic/image/upload/blog/ebpf-attestation"',
            $html,
            'A hero image on a CDN is the band, not an empty slot.',
        );
    }

    /**
     * The band is a whole screen, so it cannot look like the page ended: the
     * sheet takes the viewport height and the foot carries a cue that links to
     * the first band below the hero.
     */
    #[Test]
    public function theFullScreenBandEndsWithAScrollCue(): void
    {
        $this->deck('published', hero: true);

        $html = $this->page('/');

        self::assertStringContainsString(
            '<a class="pr-hero__cue" href="#sluzby">',
            $html,
            'The cue links to the landing band under the hero.',
        );
        self::assertStringContainsString('Posunúť nižšie', $html, 'The cue speaks the page’s language.');
        self::assertStringContainsString('pr-hero__cue-wheel', $html);

        $sheet = file_get_contents(
            AppPaths::instance()->src('Modules/Presentations/Interfaces/HTTP/assets/styles/hero.css'),
        );

        self::assertIsString($sheet);
        self::assertStringContainsString('min-height: 100svh;', $sheet, 'The band is the window height.');
        self::assertStringContainsString(
            'margin-top: calc(-1 * (var(--theme-header-height, 0px) + var(--theme-page-inset, 0px)));',
            $sheet,
            'The band starts at the top of the window, so the shell header floats over it.',
        );
        self::assertStringContainsString('width: 100vw;', $sheet, 'The band leaves the theme\'s reading column.');
        self::assertStringContainsString(
            "html:has(.pr-hero) {\n    overflow-x: hidden;",
            $sheet,
            'A classic scrollbar makes the band wider than the window, and the window has to hide that overflow or the page slides sideways.',
        );
        self::assertStringContainsString('.pr-hero__cue-wheel {', $sheet);
    }

    #[Test]
    public function theHeroNamesTheDeckCount(): void
    {
        $this->deck('published', hero: true);

        $html = $this->page('/');

        self::assertStringContainsString('pr-hero__meta', $html);
        self::assertStringContainsString('2 slidov', $html, 'The band is honest about what the link opens.');
    }

    /**
     * The band belongs to a module, the faces belong to the theme: the sheet
     * reads the three shared names and never a theme's own prefix, so the same
     * deck looks like the active theme under all seven and not just under
     * Boson.
     */
    #[Test]
    public function theHeroTakesItsFacesFromTheSharedThemeNames(): void
    {
        $this->deck('published', hero: true);

        $html = $this->page('/');

        // The theme's own sheet legitimately spells its own tokens, so the
        // question is about the one block this module inlines.
        preg_match_all('#<style[^>]*>(.*?)</style>#s', $html, $blocks);

        $sheet = '';

        foreach ($blocks[1] as $block) {
            if (str_contains($block, '.pr-hero__title')) {
                $sheet = $block;
            }
        }

        self::assertStringContainsString('.pr-hero__title', $sheet, 'The slice is the module sheet.');

        // The spacing is the minifier's, not the contract's: a built sheet
        // writes `font-family:var(...)` where the authored one has a space.
        // What must survive is the token name, which is the theme's own.
        self::assertMatchesRegularExpression('/font-family:\s*var\(--theme-font-title/', $sheet);
        self::assertMatchesRegularExpression('/font-family:\s*var\(--theme-font-body/', $sheet);
        self::assertMatchesRegularExpression('/font-family:\s*var\(--theme-font-mono/', $sheet);
        self::assertStringNotContainsString(
            'var(--bo-font',
            $sheet,
            'A module sheet names the shared name, never the active theme\'s token.',
        );
    }

    #[Test]
    public function aMultiSlideHeroCarriesItsRotationAndAPause(): void
    {
        $this->deck('published', hero: true);

        $html = $this->page('/');

        self::assertStringContainsString('data-hero data-hero-interval="7000"', $html);
        self::assertStringContainsString('data-hero-pause', $html, 'Motion needs a control that stops it.');
        self::assertStringContainsString('aria-pressed="false"', $html);
        self::assertStringContainsString('data-hero-media', $html);
        self::assertStringContainsString('data-hero-title', $html);
        self::assertStringContainsString(
            '<div class="pr-hero__text" data-hero-text><p>One sentence.</p>',
            $html,
            'The band carries the rendered slide body under its title.',
        );
        self::assertStringNotContainsString('<p class="pr-hero__text">', $html, 'The summary is a line of its own no more.');
        self::assertStringContainsString('Pozastaviť', $html, 'The control speaks the page’s language.');
        self::assertStringContainsString('prefers-reduced-motion', $html, 'The script honours the preference.');
        self::assertStringContainsString('data-hero-dots hidden', $html, 'The dots wait for the script that makes them work.');
        self::assertSame(2, substr_count($html, 'data-hero-dot="'), 'One dot per slide.');
        self::assertStringContainsString('aria-label="Slide 2"', $html);
        self::assertStringContainsString('aria-current="true"', $html, 'The first dot starts as the current slide.');
        self::assertStringContainsString('pr-hero__dot-track', $html, 'The indicator is the mono pill, not a dot.');
        self::assertStringContainsString('pr-hero__dot-fill', $html);

        $payload = $this->payload($html);

        self::assertSame(['Hero slide one', 'Hero slide two'], array_column($payload, 'title'));
        self::assertSame(['01', '02'], array_column($payload, 'eyebrow'));
        self::assertSame(
            ["<p>One sentence.</p>\n", "<p>One sentence.</p>\n"],
            array_column($payload, 'body'),
            'The rotation carries the rendered body, not raw Markdown.',
        );
    }

    /**
     * A deck can carry fifteen slides, and fifteen bars at their full width
     * are wider than the band on a phone. The row must share the width it has
     * instead of cutting the last bar off at the band's edge.
     */
    #[Test]
    public function theDotsShareTheBandWhenADeckCarriesManySlides(): void
    {
        $sheet = file_get_contents(
            AppPaths::instance()->src('Modules/Presentations/Interfaces/HTTP/assets/styles/hero.css'),
        );

        self::assertIsString($sheet);
        self::assertStringContainsString(
            implode("\n", [
                '.pr-hero__dot {',
                '    display: inline-flex;',
                '    flex: 1 1 2.75rem;',
            ]),
            $sheet,
            'A bar keeps its full width only while the row has room for it.',
        );
        self::assertStringContainsString(
            "    min-width: 0;\n    max-width: 2.75rem;",
            $sheet,
            'The button shrinks below its share instead of pushing the row wider.',
        );
        self::assertStringContainsString(
            ".pr-hero__dot-track {\n    display: block;\n    width: 100%;",
            $sheet,
            'The track follows the button, so a shorter button draws a shorter bar.',
        );

        $narrow = substr($sheet, (int) strpos($sheet, '@media (max-width: 640px)'));

        self::assertStringContainsString(
            ".pr-hero__dots {\n        gap: 0.3rem;",
            $narrow,
            'The phone tightens the gaps, which buys the bars room on one line.',
        );
    }

    #[Test]
    public function aDeckWithoutASummaryStillOpensWithItsBody(): void
    {
        $this->deck('published', hero: true, summary: '');

        $html = $this->page('/');

        self::assertStringContainsString('<section class="pr-hero', $html, 'The summary is optional for the band.');
        self::assertStringContainsString(
            '<div class="pr-hero__text" data-hero-text><p>One sentence.</p>',
            $html,
            'The band reads the slide body whether or not a summary is set.',
        );
        self::assertStringNotContainsString('pr-hero__text">A deck that opens the landing', $html);
    }

    #[Test]
    public function theBandSplitsItsBodyIntoTheRightHalf(): void
    {
        $this->deck('published', hero: true);

        $html = $this->page('/');

        self::assertStringContainsString(
            'class="pr-hero pr-hero--split"',
            $html,
            'The band splits until the deck says otherwise.',
        );
        self::assertStringContainsString('<div class="pr-hero__text" data-hero-text>', $html);

        $sheet = file_get_contents(
            AppPaths::instance()->src('Modules/Presentations/Interfaces/HTTP/assets/styles/hero.css'),
        );

        self::assertIsString($sheet);
        self::assertStringContainsString(
            implode("\n", [
                '.pr-hero--split .pr-hero__inner {',
                '    grid-template-columns: minmax(0, 1.05fr) minmax(0, 0.95fr);',
                '    grid-template-areas:',
                '        "eyebrow text"',
                '        "title text"',
                '        "actions text"',
                '        "dots text";',
            ]),
            $sheet,
            'The claim keeps the first column and the body the second.',
        );

        $narrow = substr($sheet, (int) strpos($sheet, '@media (max-width: 900px)'));

        self::assertStringContainsString('.pr-hero--split .pr-hero__inner {', $narrow, 'A narrow band stacks the body.');
        self::assertStringContainsString('grid-template-areas:', $narrow);
    }

    #[Test]
    public function aStackedDeckStacksTheBand(): void
    {
        $this->deck('published', hero: true, split: '0');

        $html = $this->page('/');

        self::assertStringContainsString('class="pr-hero pr-hero--stack"', $html, 'The band follows the deck off.');
        self::assertStringContainsString(
            '<div class="pr-hero__text" data-hero-text>',
            $html,
            'A stacked band still carries the body, under the title.',
        );
    }

    #[Test]
    public function theBandDoesNotPauseOnAPointerRestingOverIt(): void
    {
        $script = file_get_contents(
            AppPaths::instance()->src('Modules/Presentations/Interfaces/HTTP/assets/scripts/hero.js'),
        );

        self::assertIsString($script);
        self::assertStringNotContainsString(
            "hero.addEventListener('pointerenter'",
            $script,
            'A pointer resting over the band froze the rotation on the first move after load.',
        );
        self::assertStringContainsString(
            "'[data-hero-dots], [data-hero-pause]'",
            $script,
            'Hover and focus pause on the controls only.',
        );
    }

    #[Test]
    public function aDeckKeepsTheQuietFadeByDefault(): void
    {
        $this->deck('published', hero: true);

        self::assertStringNotContainsString(
            'class="pr-hero pr-hero--mono-motion"',
            $this->page('/'),
            'A deck keeps the quiet fade until the operator asks for the mono motion.',
        );
    }

    #[Test]
    public function theMonoMotionFollowsItsDeck(): void
    {
        $this->deck('published', hero: true, mono: true);

        self::assertStringContainsString('class="pr-hero pr-hero--mono-motion pr-hero--split"', $this->page('/'));
    }

    #[Test]
    public function aVideoSlideFallsBackToTheStill(): void
    {
        $still = $this->fixture('still.png');
        $clip = $this->fixture('clip.mp4');

        $this->deck('published', hero: true, media: '/storage/uploads/' . $still, slideMedia: '/storage/uploads/' . $clip);

        $html = $this->page('/');

        self::assertStringContainsString(
            '<img class="pr-hero__media" data-hero-media src="/storage/uploads/' . $still . '"',
            $html,
            'The band keeps its still when the slide is a video.',
        );
        self::assertStringNotContainsString('<video', $html, 'The band is an image, not a player.');

        $log = tempnam(sys_get_temp_dir(), 'pr-hero-');

        self::assertIsString($log);

        // Routing `error_log()` to a probe file is the only way to assert what
        // the band wrote; `ini_restore()` puts the previous value back.
        // @mago-expect lint:no-ini-set
        ini_set('error_log', $log);

        try {
            $this->deck('published', hero: true, media: '/storage/uploads/' . $clip, slideMedia: '/storage/uploads/' . $clip);
            $dropped = $this->page('/');
        } finally {
            ini_restore('error_log');
        }

        self::assertStringContainsString(
            '<img class="pr-hero__media" data-hero-media hidden',
            $dropped,
            'A band with no still renders an empty image rather than a player.',
        );
        self::assertStringContainsString('[presentations]', (string) file_get_contents($log), 'A dropped video is reported.');

        unlink($log);
    }

    #[Test]
    public function aOneSlideHeroDoesNotRotate(): void
    {
        $this->deck('published', hero: true);
        $id = (int) end($this->ids);
        $service = new PresentationService();
        $slides = $service->slides($id);
        $service->deleteSlide((int) $slides[1]['id']);

        $html = $this->page('/');

        self::assertStringContainsString('<section class="pr-hero', $html);
        self::assertStringNotContainsString('data-hero-slides', $html, 'One slide has nothing to rotate to.');
        self::assertStringNotContainsString('data-hero-pause', $html, 'A control that pauses nothing is not shipped.');
        self::assertStringNotContainsString('data-hero-dots', $html);
        self::assertStringNotContainsString('Modules/Presentations/Interfaces/HTTP/assets/scripts/hero.js', $html);
    }

    /**
     * A grid slide's band reads its first text cell, not an empty band.
     *
     * The band is an image with one claim over it, so it reads the first cell
     * that is words. A media cell does not become the band's still: that stays
     * the deck's own `hero_media`, which the video rule already guards.
     */
    #[Test]
    public function theBandFallsBackToTheFirstTextSection(): void
    {
        $this->deck('published', hero: true);
        $id = (int) end($this->ids);
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $service->updateSlide($slideId, [
            'eyebrow' => '01',
            'title' => 'Hero slide one',
            'body' => '',
            'media' => '',
            'media_alt' => '',
            'tone' => 'dark',
            'notes' => '',
            'layout' => '2x2',
        ]);
        $service->replaceSections($slideId, [
            [
                'grid_row' => 1,
                'grid_column' => 1,
                'kind' => 'media',
                'body' => '',
                'media' => 'https://example.test/a.jpg',
                'media_alt' => 'A hall',
            ],
            [
                'grid_row' => 1,
                'grid_column' => 2,
                'kind' => 'text',
                'body' => 'A line from the section.',
                'media' => '',
                'media_alt' => '',
            ],
        ]);

        $html = $this->page('/');

        self::assertStringContainsString('A line from the section.', $html, 'The band reads the first text cell.');
    }

    /**
     * @return list<array{media: string, alt: string, eyebrow: string, title: string, body: string}>
     */
    private function payload(string $html): array
    {
        self::assertSame(1, preg_match('/data-hero-slides="([^"]*)"/', $html, $match), 'The rotation payload is one attribute.');
        $decoded = json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
        self::assertIsArray($decoded);

        /** @var list<array{media: string, alt: string, eyebrow: string, title: string, body: string}> $decoded */
        return $decoded;
    }

    private function fixture(string $name): string
    {
        $file = 'test-' . bin2hex(random_bytes(5)) . '-' . $name;
        $path = AppPaths::instance()->storage('uploads/' . $file);

        file_put_contents($path, $name);
        $this->files[] = $path;

        return $file;
    }

    private function deck(string $status, bool $hero, bool $mono = false, string $title = 'Hero slide one', string $media = '', string $slideMedia = '', string $summary = 'A deck that opens the landing for the test suite.', string $split = '1'): string
    {
        $slug = 'test-' . bin2hex(random_bytes(5));
        $service = new PresentationService();
        $id = $service->create([
            'locale' => 'sk_SK',
            'slug' => $slug,
            'title' => 'Test landing deck ' . $slug,
            'eyebrow' => 'Prezentácia',
            'summary' => $summary,
            'cta_label' => 'Otvoriť prezentáciu',
            'hero_media' => $media,
            'mono_motion' => $mono ? '1' : '0',
            'split' => $split,
            'status' => $status,
        ]);

        $this->ids[] = $id;

        $service->addSlide($id, [
            'eyebrow' => '01',
            'title' => $title,
            'body' => 'One sentence.',
            'media' => $slideMedia,
            'media_alt' => '',
            'tone' => 'dark',
            'notes' => '',
        ]);
        $service->addSlide($id, [
            'eyebrow' => '02',
            'title' => 'Hero slide two',
            'body' => 'One sentence.',
            'media' => '',
            'media_alt' => '',
            'tone' => 'accent',
            'notes' => '',
        ]);

        if ($hero) {
            $service->setHero($id, true);
        }

        return $slug;
    }

    /**
     * The landing's own title, read from the page the surface renders.
     *
     * The copy is the site's, and the public export ships its own starter
     * page, so the assertion names what the page says rather than repeating
     * one tree's paragraph.
     */
    private function homePageTitle(): string
    {
        $path = AppPaths::instance()->storage('pages/home.md');

        if (!is_file($path)) {
            self::markTestSkipped('The landing carries no home page in this tree.');
        }

        $page = (string) file_get_contents($path);

        self::assertSame(
            1,
            preg_match('/^title:\s*"([^"]+)"/m', $page, $match),
            'The home page names its title in the front matter.',
        );

        return $match[1];
    }

    private function page(string $path): string
    {
        $kernel = new Kernel(new Router([APP_BASE_PATH . '/src/Modules']));
        $response = $kernel->handle(Request::create('GET', $path));

        self::assertSame(200, $response->getStatusCode(), $path . ' must render.');

        return $response->getContent();
    }
}
