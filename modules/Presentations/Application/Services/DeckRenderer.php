<?php

declare(strict_types = 1);

namespace Modules\Presentations\Application\Services;

use Modules\Core\Application\Services\View\InlineCss;
use Modules\Core\Application\Services\View\InlineJs;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Markdown\Application\Services\MarkdownRenderer;
use Modules\Presentations\Application\PresentationAssets;
use Modules\Presentations\Application\PresentationsCopy;
use Modules\Presentations\Domain\SlideLayout;
use Modules\Presentations\Domain\SlideSectionBackground;
use Modules\Presentations\Domain\SlideSectionKind;

/**
 * DeckRenderer — the deck as one standalone document.
 *
 * Not `FrontendLayout`: a projector is not the site's shell, and the shell's
 * header, footer and theme sheet would fight the slides. The document carries
 * its own head, its own sheet and its own script, so it looks the same under
 * every theme and no theme swap can restyle a client presentation.
 *
 * Every slide is in the HTML. Without JavaScript the sheet stacks them in
 * order and the deck is a readable long page; the script only enhances the
 * page into one slide at a time. No slide text is built in JavaScript.
 *
 * @phpstan-import-type Presentation from PresentationService
 * @phpstan-import-type Slide from PresentationService
 * @phpstan-import-type Section from PresentationService
 */
final readonly class DeckRenderer
{
    /**
     * @param Presentation              $presentation
     * @param list<Slide>               $slides
     * @param array<int, list<Section>> $sectionMap
     */
    public function __construct(
        private Request $request,
        private string $locale,
        private array $presentation,
        private array $slides,
        private array $sectionMap = [],
    ) {
    }

    public function render(): string
    {
        $copy = PresentationsCopy::for($this->locale);
        $language = $this->language();
        $title = $this->presentation['title'];
        $total = count($this->slides);
        $autoplay = (int) $this->presentation['autoplay'];
        $clock = $autoplay > 0
            ? ' data-deck-interval="' . $autoplay . '"'
                . ' data-label-pause="' . self::e(PresentationsCopy::text($copy, 'pause')) . '"'
                . ' data-label-play="' . self::e(PresentationsCopy::text($copy, 'play')) . '"'
            : '';

        // The deck is standalone, so it writes its own link and script. A
        // build answers both as hashed URLs; a tree without one keeps the
        // inline pair, which is the document this module always produced.
        $assets = new PresentationAssets();
        $deckCss = $assets->deckCssUrl();
        $deckScript = $assets->deckScriptUrl();

        $head = '<!DOCTYPE html>'
            . '<html lang="' . self::e($language) . '">'
            . '<head>'
            . '<meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<title>' . self::e($title) . '</title>'
            . ('' === $this->presentation['summary'] ? '' : '<meta name="description" content="' . self::e($this->presentation['summary']) . '">')
            . '<link rel="canonical" href="' . self::e($this->canonical()) . '">'
            . (null === $deckCss
                ? '<style nonce="__CSP_NONCE_PLACEHOLDER__">'
                    . InlineCss::file('Modules/Presentations/Interfaces/HTTP/assets/styles/deck.css')
                    . '</style>'
                : '<link rel="stylesheet" href="' . self::e($deckCss) . '">')
            . '</head>'
            . '<body class="pr-body">';

        $body = '<main class="pr-deck" data-deck data-slide-count="' . $total . '"'
            . ' data-transition="' . self::e($this->presentation['transition']) . '"'
            . $clock . '>'
            . ([] === $this->slides
                ? '<section class="pr-slide pr-slide--empty"><div class="pr-slide__inner"><p class="pr-slide__eyebrow">' . self::e($title) . '</p><h1 class="pr-slide__title">' . self::e(PresentationsCopy::text($copy, 'no_slides')) . '</h1></div></section>'
                : implode('', $this->sections($copy)))
            . '</main>'
            . $this->controls($copy)
            . $this->help($copy)
            . $this->notes($copy)
            . (null === $deckScript
                ? '<script type="module" nonce="__CSP_NONCE_PLACEHOLDER__">'
                    . InlineJs::file('Modules/Presentations/Interfaces/HTTP/assets/scripts/deck.js')
                    . '</script>'
                : '<script type="module" src="' . self::e($deckScript) . '"></script>')
            . '</body></html>';

        return $head . $body;
    }

    /**
     * @param array<string, mixed> $copy
     *
     * @return list<string>
     */
    private function sections(array $copy): array
    {
        $sections = [];
        $total = count($this->slides);
        $layout = ' pr-slide--' . ($this->presentation['split'] ? 'split' : 'stack');

        foreach ($this->slides as $index => $slide) {
            $number = $index + 1;
            $slideLayout = SlideLayout::tryFrom($slide['layout']) ?? SlideLayout::Auto;

            if ($slideLayout->isGrid()) {
                $sections[] = $this->gridSlide($slide, $slideLayout, $number, $total);

                continue;
            }

            $sections[] = '<section class="pr-slide' . $layout . '" id="p' . $number . '" data-slide data-tone="' . self::e($slide['tone']) . '"'
                . ' role="group" aria-roledescription="slide"'
                . ' aria-label="' . $number . ' / ' . $total . '">'
                . $this->media($slide, $number)
                . '<div class="pr-slide__inner">'
                . ('' === $slide['eyebrow'] ? '' : '<p class="pr-slide__eyebrow">' . self::e($slide['eyebrow']) . '</p>')
                . ($number === 1 ? '<h1 class="pr-slide__title">' : '<h2 class="pr-slide__title">')
                . self::e($slide['title'])
                . ($number === 1 ? '</h1>' : '</h2>')
                . ('' === $slide['body'] ? '' : '<div class="pr-slide__body">' . (new MarkdownRenderer())->render($slide['body']) . '</div>')
                . '<p class="pr-slide__number" aria-hidden="true">' . $number . ' / ' . $total . '</p>'
                . '</div>'
                . '</section>';
        }

        return $sections;
    }

    /**
     * One slide as a grid, its sections placed by the cell each names.
     *
     * A section covers the rectangle its row, column and spans name. A
     * rectangle the layout does not cover is skipped rather than clamped, and
     * a section that renders nothing (an empty kind, an empty body, a media
     * path the uploads root refuses) leaves no element. A grid with nothing
     * left falls back to the slide's own words, so choosing a layout can never
     * blank a slide.
     *
     * @param Slide $slide
     */
    private function gridSlide(array $slide, SlideLayout $layout, int $number, int $total): string
    {
        $cells = '';

        foreach ($this->sectionMap[$slide['id']] ?? [] as $section) {
            $rowSpan = max(1, (int) ($section['row_span'] ?? 1));
            $columnSpan = max(1, (int) ($section['column_span'] ?? 1));

            if (!$layout->coversArea(
                $section['grid_row'],
                $section['grid_column'],
                $rowSpan,
                $columnSpan,
            )) {
                continue;
            }

            $inner = $this->sectionContent($section);

            if ('' === $inner) {
                continue;
            }

            $span = (1 < $rowSpan ? ' pr-span-r' . $rowSpan : '')
                . (1 < $columnSpan ? ' pr-span-c' . $columnSpan : '');
            $background = SlideSectionBackground::normalize((string) ($section['background'] ?? ''))
                ?? '';
            $image = self::mediaPath((string) ($section['background_image'] ?? ''));
            $surfaceClass = '';
            $rules = [];

            if ('' !== $background) {
                $surfaceClass .= ' pr-slide__section--tinted'
                    . (SlideSectionBackground::isLight($background) ? ' pr-section--ink-dark' : ' pr-section--ink-light');
                $rules[] = 'background-color:' . self::e($background);
            }

            if ('' !== $image) {
                $surfaceClass .= ' pr-slide__section--image';

                // An image alone is the deck's dark surface, so its words keep
                // the sheet's ink. A colour beside it still owns the ink.
                if ('' === $background) {
                    $surfaceClass .= ' pr-section--ink-light';
                }

                // The quotes are entities so the attribute's own delimiter
                // survives, and the browser hands the sheet a quoted url.
                $rules[] = 'background-image:url(&quot;' . self::e($image) . '&quot;)';
                $rules[] = 'background-size:cover';
                $rules[] = 'background-position:center';
            }

            $surface = [] === $rules ? '' : ' style="' . implode(';', $rules) . '"';

            $cells .= '<div class="pr-slide__section pr-section--' . self::e($section['kind'])
                . ' pr-cell-r' . $section['grid_row'] . ' pr-cell-c' . $section['grid_column'] . $span . $surfaceClass . '"'
                . ' data-section data-kind="' . self::e($section['kind']) . '"' . $surface . '>' . $inner . '</div>';
        }

        if ('' === $cells) {
            $cells = $this->fallbackCell($slide, $number);
        }

        return '<section class="pr-slide pr-slide--grid" id="p' . $number . '" data-slide data-tone="' . self::e($slide['tone']) . '"'
            . ' role="group" aria-roledescription="slide"'
            . ' aria-label="' . $number . ' / ' . $total . '">'
            . '<div class="pr-slide__inner">'
            . '<div class="pr-slide__grid pr-grid--' . $layout->value . '">' . $cells . '</div>'
            . '<p class="pr-slide__number" aria-hidden="true">' . $number . ' / ' . $total . '</p>'
            . '</div>'
            . '</section>';
    }

    /**
     * @param Section $section
     */
    private function sectionContent(array $section): string
    {
        $kind = SlideSectionKind::tryFrom($section['kind']);

        if (null === $kind) {
            return '';
        }

        if (SlideSectionKind::Media === $kind) {
            return $this->sectionMedia($section);
        }

        if ('' === trim($section['body'])) {
            return '';
        }

        $rendered = (new MarkdownRenderer())->render($section['body']);

        return match ($kind) {
            SlideSectionKind::Heading => '<p class="pr-slide__section-heading">' . self::e($section['body']) . '</p>',
            SlideSectionKind::Text => '<div class="pr-slide__section-body">' . $rendered . '</div>',
            SlideSectionKind::Quote => '<blockquote class="pr-slide__section-quote">' . $rendered . '</blockquote>',
            SlideSectionKind::Media => '',
        };
    }

    /**
     * The still or clip a media cell shows, through the same two checks the
     * slide's own media uses. A path outside the uploads root is logged and
     * dropped, and the cell is not emitted.
     *
     * @param Section $section
     */
    private function sectionMedia(array $section): string
    {
        $path = self::mediaPath($section['media']);

        if ('' === $path) {
            return '';
        }

        if (self::isVideoPath($path)) {
            return '<video class="pr-section__media" data-slide-media muted loop playsinline'
                . ' preload="metadata" aria-hidden="true">'
                . '<source src="' . self::e($path) . '"></video>';
        }

        return '<img class="pr-section__media" src="' . self::e($path) . '"'
            . ' alt="' . self::e($section['media_alt']) . '"'
            . ' loading="lazy" decoding="async">';
    }

    /**
     * The slide's own words in the first cell of a grid with nothing else.
     *
     * The title keeps the element it has on an `auto` slide, because the first
     * slide of a deck is its document heading and the others are not.
     *
     * @param Slide $slide
     */
    private function fallbackCell(array $slide, int $number): string
    {
        return '<div class="pr-slide__section pr-section--fallback pr-cell-r1 pr-cell-c1" data-section>'
            . ('' === $slide['eyebrow'] ? '' : '<p class="pr-slide__eyebrow">' . self::e($slide['eyebrow']) . '</p>')
            . (1 === $number ? '<h1 class="pr-slide__title">' : '<h2 class="pr-slide__title">')
            . self::e($slide['title'])
            . (1 === $number ? '</h1>' : '</h2>')
            . ('' === $slide['body'] ? '' : '<div class="pr-slide__body">' . (new MarkdownRenderer())->render($slide['body']) . '</div>')
            . '</div>';
    }

    /**
     * @param Slide $slide
     */
    private function media(array $slide, int $number): string
    {
        $path = self::mediaPath($slide['media']);

        if ('' === $path) {
            return '';
        }

        if (self::isVideoPath($path)) {
            return '<video class="pr-slide__media" data-slide-media muted loop playsinline'
                . ' preload="metadata" aria-hidden="true">'
                . '<source src="' . self::e($path) . '">'
                . '</video>'
                . '<span class="pr-slide__scrim" aria-hidden="true"></span>';
        }

        return '<img class="pr-slide__media" src="' . self::e($path) . '"'
            . ' alt="' . self::e($slide['media_alt']) . '"'
            . ' loading="' . (1 === $number ? 'eager' : 'lazy') . '"'
            . (1 === $number ? ' fetchpriority="high"' : ' decoding="async"')
            . '>'
            . '<span class="pr-slide__scrim" aria-hidden="true"></span>';
    }

    /**
     * A slide's media is a player when its suffix says video. The path has
     * already been proved to exist under the uploads root, so this only
     * decides which element renders.
     */
    public static function isVideoPath(string $path): bool
    {
        $lower = strtolower($path);

        return str_ends_with($lower, '.mp4') || str_ends_with($lower, '.webm');
    }

    /**
     * @param array<string, mixed> $copy
     */
    private function controls(array $copy): string
    {
        $total = count($this->slides);
        $autoplay = (int) $this->presentation['autoplay'];

        return '<nav class="pr-controls" data-deck-controls hidden aria-label="' . self::e(PresentationsCopy::text($copy, 'deck_controls')) . '">'
            . '<button type="button" class="pr-controls__button" data-deck-prev aria-label="' . self::e(PresentationsCopy::text($copy, 'prev')) . '">'
            . '<span aria-hidden="true">&larr;</span></button>'
            . (0 === $autoplay
                ? ''
                : '<button type="button" class="pr-controls__button" data-deck-play hidden aria-pressed="false" aria-label="' . self::e(PresentationsCopy::text($copy, 'pause')) . '">'
                    . '<span data-deck-pause-icon aria-hidden="true">&#10073;&#10073;</span>'
                    . '<span data-deck-play-icon aria-hidden="true" hidden>&#9654;</span>'
                    . '</button>')
            . '<span class="pr-controls__count" data-deck-count aria-live="polite">1 / ' . $total . '</span>'
            . '<progress class="pr-controls__progress" data-deck-progress max="' . $total . '" value="1">1 / ' . $total . '</progress>'
            . '<button type="button" class="pr-controls__button" data-deck-next aria-label="' . self::e(PresentationsCopy::text($copy, 'next')) . '">'
            . '<span aria-hidden="true">&rarr;</span></button>'
            . '<button type="button" class="pr-controls__button" data-deck-fullscreen aria-pressed="false" aria-label="' . self::e(PresentationsCopy::text($copy, 'fullscreen')) . '">'
            . '<span aria-hidden="true">&#x26F6;</span></button>'
            . '<button type="button" class="pr-controls__button" data-deck-notes aria-pressed="false" aria-label="' . self::e(PresentationsCopy::text($copy, 'notes')) . '">'
            . '<span aria-hidden="true">N</span></button>'
            . '<button type="button" class="pr-controls__button" data-deck-help-toggle aria-label="' . self::e(PresentationsCopy::text($copy, 'help')) . '">'
            . '<span aria-hidden="true">?</span></button>'
            . '</nav>';
    }

    /**
     * @param array<string, mixed> $copy
     */
    private function help(array $copy): string
    {
        $keys = is_array($copy['help_keys'] ?? null) ? $copy['help_keys'] : [];
        $items = '';

        foreach ($keys as $key) {
            $items .= '<li>' . self::e(is_string($key) ? $key : '') . '</li>';
        }

        return '<div class="pr-help" data-deck-help hidden>'
            . '<h2 class="pr-help__title">' . self::e(PresentationsCopy::text($copy, 'help_title')) . '</h2>'
            . '<ul class="pr-help__keys">' . $items . '</ul>'
            . '<button type="button" class="pr-help__close" data-deck-help-close aria-label="' . self::e(PresentationsCopy::text($copy, 'close')) . '">'
            . '<span aria-hidden="true">&times;</span></button>'
            . '</div>';
    }

    /**
     * @param array<string, mixed> $copy
     */
    private function notes(array $copy): string
    {
        $items = '';

        foreach ($this->slides as $index => $slide) {
            $items .= '<div class="pr-notes__note" data-note="p' . ($index + 1) . '">'
                . ('' === $slide['notes'] ? '<p>' . self::e(PresentationsCopy::text($copy, 'notes_empty')) . '</p>' : (new MarkdownRenderer())->render($slide['notes']))
                . '</div>';
        }

        return '<aside class="pr-notes" data-notes hidden aria-label="' . self::e(PresentationsCopy::text($copy, 'notes_title')) . '">'
            . '<h2 class="pr-notes__title">' . self::e(PresentationsCopy::text($copy, 'notes_title')) . '</h2>'
            . $items
            . '</aside>';
    }

    /**
     * The path or URL a slide can render, or nothing.
     *
     * A local media path must stay under the uploads directory: an outside
     * path is dropped with a log line, never rendered as a broken image or as
     * an open redirect. An absolute `https://` URL is content an operator
     * pasted, a CDN asset such as a Cloudinary image, and it renders as it was
     * stored. The kernel's CSP owns the hosts the browser may load, so this
     * only proves the scheme and the host are there.
     */
    public static function mediaPath(string $path): string
    {
        if (self::isRemotePath($path)) {
            return $path;
        }

        if (!str_starts_with($path, '/storage/uploads/') || str_contains($path, '..')) {
            return '';
        }

        $file = AppPaths::instance()->storage('uploads/' . substr($path, strlen('/storage/uploads/')));

        if (!is_file($file)) {
            error_log('[presentations] media file is missing: ' . $path);

            return '';
        }

        return $path;
    }

    /**
     * An absolute https URL with a host, and no whitespace or markup that
     * could end the attribute it is written into.
     */
    private static function isRemotePath(string $path): bool
    {
        if (!str_starts_with($path, 'https://') || 1 === preg_match("/[\\s\"'<>]/", $path)) {
            return false;
        }

        $parts = parse_url($path);

        return is_array($parts)
            && 'https' === ($parts['scheme'] ?? '')
            && '' !== ($parts['host'] ?? '');
    }

    private function canonical(): string
    {
        $prefix = ContentLocaleServices::mapper()->urlPrefix($this->presentation['locale']);
        $path = $prefix . '/prezentacie/' . rawurlencode($this->presentation['slug']);

        return $this->request->absoluteUrl($path);
    }

    private function language(): string
    {
        return ContentLocaleServices::mapper()->languageCode($this->locale);
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
