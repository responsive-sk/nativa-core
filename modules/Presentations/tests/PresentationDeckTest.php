<?php

declare(strict_types = 1);

namespace Modules\Presentations\Tests;

use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Kernel;
use Modules\Core\Interfaces\HTTP\Router;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Presentations\Application\PresentationsCopy;
use Modules\Presentations\Application\Services\PresentationService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SqliteDatabase;

/**
 * PresentationDeckTest — a deck is a page you can send, read and print.
 *
 * The deck is its own document, so this test reads the HTML the server
 * rendered, not a theme's render. Everything asserted here is in the body the
 * server sent: without JavaScript the slides are stacked, the controls are
 * hidden, and the sheet's print rules are the ones a printer gets.
 *
 * `DB_PRESENTATIONS` points at a throwaway file: the rows the deck tests
 * write are theirs, and deleting them still moves the install's id counters.
 */
final class PresentationDeckTest extends TestCase
{
    use SqliteDatabase;

    /** @var list<int> */
    private array $ids = [];

    private ?string $database = null;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        if (!class_exists(PresentationService::class)) {
            $this->markTestSkipped('Presentations is not installed — the deck lives in this module.');
        }

        $this->pinSqliteDatabase();

        $file = tempnam(sys_get_temp_dir(), 'pr-deck-');

        self::assertIsString($file, 'the deck needs a presentations database of its own.');

        $this->database = $file;
        putenv('DB_PRESENTATIONS=' . $file);
        DatabaseConnectionManager::resetInstance();
    }

    protected function tearDown(): void
    {
        if (!class_exists(PresentationService::class)) {
            return;
        }

        $service = new PresentationService();

        foreach ($this->ids as $id) {
            $service->delete($id);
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
    }

    #[Test]
    public function aPublishedDeckRendersItsSlidesInOrder(): void
    {
        [$slug] = $this->deck();

        $html = $this->html('/prezentacie/' . $slug);

        self::assertSame(3, substr_count($html, 'class="pr-slide pr-slide--split"'), 'Every slide is in the document.');
        self::assertSame(
            3,
            substr_count($html, '<h1 class="pr-slide__title">') + substr_count($html, '<h2 class="pr-slide__title">'),
            'Every slide has one title.',
        );
        self::assertTrue(strpos($html, 'Slide one') < strpos($html, 'Slide two'), 'Slides render in their stored order.');
        self::assertTrue(strpos($html, 'Slide two') < strpos($html, 'Slide three'));
    }

    #[Test]
    public function aDraftDeckIsANotFound(): void
    {
        [$slug] = $this->deck(status: 'draft');

        $response = $this->response('/prezentacie/' . $slug);

        self::assertSame(404, $response->getStatusCode(), 'A draft deck is not a public page.');
        self::assertStringNotContainsString('class="pr-deck"', $response->getContent());
        self::assertStringNotContainsString('Slide one', $response->getContent());
    }

    #[Test]
    public function theDeckIsResolvedInItsOwnLocale(): void
    {
        [$slug] = $this->deck();

        self::assertSame(200, $this->response('/prezentacie/' . $slug)->getStatusCode());
        self::assertSame(
            404,
            $this->response('/en/prezentacie/' . $slug)->getStatusCode(),
            'A Slovak deck has no English page.',
        );
    }

    #[Test]
    public function theDeckReadsWithoutJavaScriptAndKeepsItsPrintRules(): void
    {
        [$slug] = $this->deck();

        $html = $this->html('/prezentacie/' . $slug);

        self::assertSame(3, substr_count($html, 'data-slide '), 'No slide text is built in JavaScript.');
        self::assertStringContainsString('data-deck-controls hidden', $html, 'The controls wait for the script.');
        self::assertSame(0, preg_match('#<main class="pr-deck"[^>]*data-deck-ready#', $html), 'The script is what marks the deck ready.');
        self::assertMatchesRegularExpression(
            '/break-after:\s*page/',
            $this->deckSheet($html),
            'The sheet breaks a slide per printed page.',
        );
        self::assertStringContainsString('<progress', $html, 'The progress indicator is markup, not a widget.');
        self::assertStringContainsString('<script type="module"', $html);
        self::assertStringContainsString('data-note="p1"', $html);
        self::assertStringContainsString(
            '<section class="pr-slide pr-slide--split" id="p1" data-slide data-tone="dark"',
            $html,
            'The tone is a token on the slide, so a theme swap cannot restyle it.',
        );
    }

    #[Test]
    public function theDeckScriptCarriesEveryControl(): void
    {
        $file = AppPaths::instance()->src('Modules/Presentations/Interfaces/HTTP/assets/scripts/deck.js');
        $script = file_get_contents($file);

        self::assertIsString($script);

        foreach (['ArrowRight', 'ArrowDown', 'PageDown', 'ArrowLeft', 'ArrowUp', 'PageUp', "'Home'", "'End'", 'requestFullscreen', 'touchstart'] as $key) {
            self::assertStringContainsString($key, $script, 'The deck script documents ' . $key . '.');
        }

        self::assertStringContainsString("'#p'", $script, 'The hash deep link opens the slide it names.');
        self::assertStringContainsString('data-deck-count', $script, 'The counter is the script’s announcement.');
    }

    #[Test]
    public function theHeadKeepsTheDeckOutOfTheIndex(): void
    {
        [$slug] = $this->deck();

        $html = $this->html('/prezentacie/' . $slug);

        self::assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $html, 'A deck is a link you send.');
        self::assertStringContainsString('<link rel="canonical" href="http', $html);
        self::assertStringContainsString('/prezentacie/' . $slug . '">', $html);
        self::assertStringContainsString('<html lang="sk">', $html);
    }

    #[Test]
    public function theDeckCarriesItsTransition(): void
    {
        [$fade] = $this->deck(transition: 'fade');
        [$none] = $this->deck();

        self::assertStringContainsString(
            '<main class="pr-deck" data-deck data-slide-count="3" data-transition="fade">',
            $this->html('/prezentacie/' . $fade),
        );
        self::assertStringContainsString(
            'data-transition="none"',
            $this->html('/prezentacie/' . $none),
            'A deck that chose no motion says so, and cuts.',
        );
    }

    #[Test]
    public function theSheetCrossfadesAndRestoresPrint(): void
    {
        $file = AppPaths::instance()->src('Modules/Presentations/Interfaces/HTTP/assets/styles/deck.css');
        $sheet = file_get_contents($file);

        self::assertIsString($sheet);
        self::assertStringContainsString(
            ".pr-deck[data-deck-ready] {\n    position: relative;\n    height: 100svh;\n    overflow: hidden;\n}",
            $sheet,
            'The ready deck is the stage its slides are stacked in.',
        );
        self::assertStringContainsString(
            ".pr-deck[data-deck-ready] .pr-slide {\n    position: absolute;",
            $sheet,
            'Every slide leaves the flow before it fades.',
        );
        self::assertStringContainsString(
            'visibility 0s linear 0.34s',
            $sheet,
            'An inactive slide leaves the accessibility tree after its fade.',
        );
        self::assertStringContainsString(
            'translateY(2.2rem)',
            $sheet,
            'The rise starts the slide below its place.',
        );
        self::assertStringContainsString(
            '.pr-deck[data-transition="none"][data-deck-ready] .pr-slide {'
            . "\n    transition: none;\n}",
            $sheet,
            'A deck that chose no motion cuts rather than compositing.',
        );

        $printStart = strpos($sheet, '@media print {');
        $reducedStart = strpos($sheet, '@media (prefers-reduced-motion: reduce)');

        self::assertIsInt($printStart);
        self::assertIsInt($reducedStart);
        self::assertTrue($printStart < $reducedStart, 'Print comes before reduced motion in the sheet.');

        $print = substr($sheet, $printStart, $reducedStart - $printStart);
        $reduced = substr($sheet, $reducedStart);

        foreach (['position: static', 'inset: auto', 'visibility: visible', 'opacity: 1', 'transform: none', 'transition: none', 'animation: none'] as $reset) {
            self::assertStringContainsString($reset, $print, 'Print resets the stage: ' . $reset . '.');
        }

        self::assertStringContainsString('transition: none !important', $reduced, 'Reduced motion turns transitions off.');
        self::assertStringContainsString('animation: none !important', $reduced, 'Reduced motion turns animations off.');
    }

    #[Test]
    public function theContentEntersInOrderOnItsSlide(): void
    {
        $file = AppPaths::instance()->src('Modules/Presentations/Interfaces/HTTP/assets/styles/deck.css');
        $sheet = file_get_contents($file);

        self::assertIsString($sheet);
        self::assertStringContainsString(
            implode("\n", [
                '.pr-deck[data-transition="fade"] .pr-slide--active .pr-slide__inner > :not(.pr-slide__number),',
                '.pr-deck[data-transition="rise"] .pr-slide--active .pr-slide__inner > :not(.pr-slide__number) {',
                '    animation: pr-enter 0.55s ease both;',
                '}',
            ]),
            $sheet,
            'The slide’s children arrive with the transition, and the number is furniture.',
        );

        foreach ([[2, '90ms'], [3, '180ms']] as [$child, $delay]) {
            self::assertStringContainsString(
                implode("\n", [
                    '.pr-deck[data-transition="fade"] .pr-slide--active .pr-slide__inner > :nth-child(' . $child . '),',
                    '.pr-deck[data-transition="rise"] .pr-slide--active .pr-slide__inner > :nth-child(' . $child . ') {',
                    '    animation-delay: ' . $delay . ';',
                    '}',
                ]),
                $sheet,
                'The ' . $child . 'th child waits ' . $delay . '.',
            );
        }

        self::assertSame(
            2,
            substr_count($sheet, 'animation-delay:'),
            'The first child starts at once; only the next two wait.',
        );
        self::assertStringContainsString(
            implode("\n", [
                '@keyframes pr-enter {',
                '    from {',
                '        opacity: 0;',
                '        transform: translateY(0.8rem);',
                '    }',
                '}',
            ]),
            $sheet,
            'The entry starts transparent and below its place.',
        );

        $reducedStart = strpos($sheet, '@media (prefers-reduced-motion: reduce)');

        self::assertIsInt($reducedStart);
        self::assertStringContainsString(
            '.pr-slide__inner > *',
            substr($sheet, $reducedStart),
            'Reduced motion reaches the children the stagger animates.',
        );
    }

    #[Test]
    public function theSlideSplitsItsBodyIntoTheRightHalf(): void
    {
        [$slug] = $this->deck();

        $html = $this->html('/prezentacie/' . $slug);

        self::assertStringContainsString(
            '<section class="pr-slide pr-slide--split" id="p1"',
            $html,
            'A slide is split until the deck says otherwise.',
        );
        self::assertStringContainsString('<div class="pr-slide__body">', $html, 'The slide keeps its body element.');

        $sheet = $this->sheet();

        self::assertStringContainsString(
            implode("\n", [
                '.pr-slide--split .pr-slide__inner {',
                '    display: grid;',
                '    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);',
                '    grid-template-areas:',
                '        "eyebrow body"',
                '        "title body";',
            ]),
            $sheet,
            'The title keeps the first column and the body the second.',
        );
        self::assertStringContainsString(
            implode("\n", [
                '.pr-slide--split .pr-slide__body {',
                '    grid-area: body;',
                '    margin-top: 0;',
                '    align-self: center;',
            ]),
            $sheet,
            'The body sits in the second area and centres against the title.',
        );

        $noBody = $this->deckWithSlide(['title' => 'No words', 'body' => '']);
        $noBodyHtml = $this->html('/prezentacie/' . $noBody);

        self::assertStringContainsString('class="pr-slide pr-slide--split"', $noBodyHtml, 'The empty right half is still the split stage.');
        self::assertStringNotContainsString('<div class="pr-slide__body">', $noBodyHtml, 'A slide without a body emits no body block.');
    }

    #[Test]
    public function theSheetStacksAColumnOnANarrowPage(): void
    {
        $sheet = $this->sheet();
        $narrow = substr($sheet, (int) strpos($sheet, '@media (max-width: 900px)'));
        $print = substr($sheet, (int) strpos($sheet, '@media print {'));

        self::assertStringContainsString(
            implode("\n", [
                '    .pr-slide--split .pr-slide__inner {',
                '        grid-template-columns: minmax(0, 1fr);',
                '        grid-template-areas:',
                '            "eyebrow"',
                '            "title"',
                '            "body";',
                '    }',
            ]),
            $narrow,
            'A narrow page stacks the eyebrow, the title and the body.',
        );
        self::assertStringContainsString(
            implode("\n", [
                '.pr-slide--split .pr-slide__body {',
                '        margin-top: clamp(1.2rem, 2.6vw, 2.2rem);',
            ]),
            $narrow,
            'The stacked body keeps the gap it has today.',
        );
        self::assertStringContainsString('.pr-slide--split .pr-slide__inner {', $print, 'Print stacks the columns.');
        self::assertStringContainsString('grid-template-areas:', $print);
    }

    #[Test]
    public function aDeckWithTheSplitOffNamesTheStack(): void
    {
        [$split] = $this->deck();
        [$stack] = $this->deck(split: '0');

        self::assertSame(3, substr_count($this->html('/prezentacie/' . $split), 'class="pr-slide pr-slide--split"'), 'A deck starts split.');

        $stacked = $this->html('/prezentacie/' . $stack);

        self::assertSame(3, substr_count($stacked, 'class="pr-slide pr-slide--stack"'), 'Every slide keeps the operator’s stack.');
        self::assertSame(0, substr_count($stacked, 'class="pr-slide pr-slide--split"'), 'A stacked deck names no split.');
    }

    #[Test]
    public function theLayoutAddsNoLogLine(): void
    {
        [$slug] = $this->deck();
        $log = tempnam(sys_get_temp_dir(), 'pr-split-');

        self::assertIsString($log);

        // Routing `error_log()` to a probe file is the only way to assert that
        // the layout wrote nothing; `ini_restore()` puts the old value back.
        // @mago-expect lint:no-ini-set
        ini_set('error_log', $log);

        try {
            $this->html('/prezentacie/' . $slug);
        } finally {
            ini_restore('error_log');
        }

        self::assertSame('', (string) file_get_contents($log), 'A grid rule cannot fail, so the layout logs nothing.');

        unlink($log);
    }

    #[Test]
    public function theScriptCarriesTheIntervalAndThePause(): void
    {
        $file = AppPaths::instance()->src('Modules/Presentations/Interfaces/HTTP/assets/scripts/deck.js');
        $script = file_get_contents($file);

        self::assertIsString($script);

        foreach (['data-deck-interval', 'setInterval', 'clearInterval', 'visibilitychange', 'prefers-reduced-motion', 'data-deck-play', 'data-slide-media', 'slides.length - 1', 'play().catch'] as $marker) {
            self::assertStringContainsString($marker, $script, 'The deck script carries ' . $marker . '.');
        }

        self::assertStringContainsString(
            ') * 1000',
            $script,
            'The attribute carries seconds, the unit the panel validates; the timer counts milliseconds.',
        );
        self::assertStringContainsString("'p' === key", $script, 'P is the clock’s key.');
        self::assertStringContainsString("'P' === key", $script);

        [$timed] = $this->deck(autoplay: '8');
        [$still] = $this->deck();

        $timedHtml = $this->html('/prezentacie/' . $timed);
        $stillHtml = $this->html('/prezentacie/' . $still);

        self::assertStringContainsString('data-deck-interval="8"', $timedHtml);
        self::assertStringContainsString('data-label-pause="Pozastaviť"', $timedHtml);
        self::assertStringContainsString('data-label-play="Prehrať"', $timedHtml);
        self::assertStringContainsString('data-deck-play hidden', $timedHtml, 'The button waits for the script that runs it.');
        self::assertStringContainsString('data-deck-pause-icon', $timedHtml);
        self::assertStringContainsString('data-deck-play-icon', $timedHtml);
        self::assertStringContainsString('Prehrávanie a pauza: P', $timedHtml, 'The help documents the clock.');

        self::assertStringNotContainsString(' data-deck-interval="', $stillHtml, 'A page with no clock carries no clock.');
        self::assertStringNotContainsString('data-deck-play hidden', $stillHtml);
    }

    #[Test]
    public function theStageDoesNotPauseOnAPointerRestingOverIt(): void
    {
        $script = file_get_contents(
            AppPaths::instance()->src('Modules/Presentations/Interfaces/HTTP/assets/scripts/deck.js'),
        );

        self::assertIsString($script);
        self::assertStringNotContainsString(
            "deck.addEventListener('pointerenter'",
            $script,
            'The stage fills the viewport, so a pointer resting over it froze the clock.',
        );
        self::assertStringContainsString(
            "'[data-deck-controls], [data-deck-help]'",
            $script,
            'The deck pauses on its controls only, the rule the landing band keeps.',
        );
    }

    #[Test]
    public function aVideoSlideRendersAVideoElement(): void
    {
        $clip = $this->fixture('clip.mp4');
        $still = $this->fixture('still.png');

        $video = $this->deckWithSlide([
            'title' => 'Plays',
            'media' => '/storage/uploads/' . $clip,
        ]);
        $image = $this->deckWithSlide([
            'title' => 'Shows',
            'media' => '/storage/uploads/' . $still,
            'media_alt' => 'A dusk over the hall',
        ]);

        $videoHtml = $this->html('/prezentacie/' . $video);
        $imageHtml = $this->html('/prezentacie/' . $image);

        self::assertStringContainsString(
            '<video class="pr-slide__media" data-slide-media muted loop playsinline preload="metadata" aria-hidden="true">',
            $videoHtml,
            'A video slide is a player with no autoplay attribute.',
        );
        self::assertStringContainsString('<source src="/storage/uploads/' . $clip . '">', $videoHtml);
        self::assertSame(0, preg_match('#<video[^>]*\bautoplay\b#', $videoHtml), 'Three slides must not start three downloads.');
        self::assertStringContainsString(
            '<img class="pr-slide__media" src="/storage/uploads/' . $still . '" alt="A dusk over the hall"',
            $imageHtml,
            'An image keeps its alt text.',
        );
        self::assertStringNotContainsString('<video', $imageHtml);

        $sheet = file_get_contents(AppPaths::instance()->src('Modules/Presentations/Interfaces/HTTP/assets/styles/deck.css'));

        self::assertIsString($sheet);

        $printStart = strpos($sheet, '@media print {');
        $reducedStart = strpos($sheet, '@media (prefers-reduced-motion: reduce)');

        self::assertIsInt($printStart);
        self::assertIsInt($reducedStart);
        self::assertStringContainsString(
            implode("\n", [
                '    .pr-slide video.pr-slide__media {',
                '        display: none;',
                '    }',
            ]),
            substr($sheet, $printStart, $reducedStart - $printStart),
            'A printed slide is its words, not a paused frame.',
        );
    }

    #[Test]
    public function aRemoteHttpsImageIsRenderedAndOtherSchemesAreNot(): void
    {
        $remote = $this->deckWithSlide([
            'title' => 'From the CDN',
            'media' => 'https://res.cloudinary.com/epithemic/image/upload/blog/ebpf-attestation',
            'media_alt' => 'Attestation',
        ]);
        $script = $this->deckWithSlide(['title' => 'Scheme', 'media' => 'javascript:alert(1)']);
        $relative = $this->deckWithSlide(['title' => 'Host', 'media' => '//example.test/a.jpg']);

        self::assertStringContainsString(
            '<img class="pr-slide__media" src="https://res.cloudinary.com/epithemic/image/upload/blog/ebpf-attestation" alt="Attestation"',
            $this->html('/prezentacie/' . $remote),
            'A pasted CDN URL is the image, not a broken local path.',
        );
        self::assertStringNotContainsString('javascript:', $this->html('/prezentacie/' . $script));
        self::assertStringNotContainsString('example.test/a.jpg', $this->html('/prezentacie/' . $relative));
    }

    #[Test]
    public function theIndexListsPublishedDecksOnly(): void
    {
        [$published] = $this->deck();
        [$draft] = $this->deck(status: 'draft');

        $html = $this->html('/prezentacie');

        self::assertStringContainsString('href="http', $html);
        self::assertStringContainsString('/prezentacie/' . $published . '"', $html, 'A published deck is listed.');
        self::assertStringNotContainsString('/prezentacie/' . $draft . '"', $html, 'A draft deck is not a public link.');
    }

    #[Test]
    public function noDeckCopyCarriesAnEmDash(): void
    {
        foreach (['sk_SK', 'en_US'] as $locale) {
            $json = json_encode(PresentationsCopy::for($locale), JSON_UNESCAPED_UNICODE);

            self::assertIsString($json);
            self::assertStringNotContainsString(
                "\u{2014}",
                $json,
                $locale . ' copy carries an em dash, which the prose rule bans.',
            );
        }
    }

    /**
     * @return array{0: string}
     */
    private function deckWithSlide(array $slide): string
    {
        $slug = 'test-' . bin2hex(random_bytes(5));
        $service = new PresentationService();
        $id = $service->create([
            'locale' => 'sk_SK',
            'slug' => $slug,
            'title' => 'Test deck ' . $slug,
            'eyebrow' => 'Prezentácia',
            'summary' => 'A deck for the test suite.',
            'cta_label' => 'Otvoriť prezentáciu',
            'hero_media' => '',
            'status' => 'published',
        ]);

        $this->ids[] = $id;

        $service->addSlide($id, $slide + [
            'eyebrow' => '01',
            'body' => 'One sentence.',
            'media' => '',
            'media_alt' => '',
            'tone' => 'dark',
            'notes' => '',
        ]);

        return $slug;
    }

    private function fixture(string $name): string
    {
        $file = 'test-' . bin2hex(random_bytes(5)) . '-' . $name;
        $path = AppPaths::instance()->storage('uploads/' . $file);

        file_put_contents($path, $name);
        $this->files[] = $path;

        return $file;
    }

    private function sheet(): string
    {
        $sheet = file_get_contents(
            AppPaths::instance()->src('Modules/Presentations/Interfaces/HTTP/assets/styles/deck.css'),
        );

        self::assertIsString($sheet);

        return $sheet;
    }

    private function deck(string $status = 'published', string $transition = 'none', string $autoplay = '0', string $split = '1'): array
    {
        $slug = 'test-' . bin2hex(random_bytes(5));
        $service = new PresentationService();
        $id = $service->create([
            'locale' => 'sk_SK',
            'slug' => $slug,
            'title' => 'Test deck ' . $slug,
            'eyebrow' => 'Prezentácia',
            'summary' => 'A deck for the test suite.',
            'cta_label' => 'Otvoriť prezentáciu',
            'hero_media' => '',
            'transition' => $transition,
            'autoplay' => $autoplay,
            'split' => $split,
            'status' => $status,
        ]);

        $this->ids[] = $id;

        foreach (['Slide one', 'Slide two', 'Slide three'] as $index => $title) {
            $service->addSlide($id, [
                'eyebrow' => '0' . ($index + 1),
                'title' => $title,
                'body' => 'One sentence.',
                'media' => '',
                'media_alt' => '',
                'tone' => 0 === $index ? 'dark' : 'accent',
                'notes' => 'Note ' . ($index + 1) . '.',
            ]);
        }

        return [$slug];
    }

    /**
     * The deck's sheet, wherever the document carries it: the built stylesheet
     * is a linked file, and a tree without a build keeps the inline block.
     */
    private function deckSheet(string $html): string
    {
        if (1 === preg_match('#<link rel="stylesheet" href="(/dist/[^\"]+)">#', $html, $match)) {
            $bytes = file_get_contents(AppPaths::instance()->public(ltrim($match[1], '/')));

            return is_string($bytes) ? $bytes : '';
        }

        return 1 === preg_match('#<style[^>]*>(.*?)</style>#s', $html, $match) ? $match[1] : '';
    }

    private function response(string $path): Response
    {
        $kernel = new Kernel(new Router([APP_BASE_PATH . '/src/Modules']));

        return $kernel->handle(Request::create('GET', $path));
    }

    private function html(string $path): string
    {
        $response = $this->response($path);

        self::assertSame(200, $response->getStatusCode(), $path . ' must render.');

        return $response->getContent();
    }
}
