<?php

declare(strict_types = 1);

namespace Modules\Presentations\Interfaces\HTTP;

use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Markdown\Application\Services\MarkdownRenderer;
use Modules\Core\Domain\Contracts\HomepageSection;
use Modules\Core\Infrastructure\Attributes\AsHomepageSection;
use Modules\Core\Interfaces\HTTP\PageContext;
use Modules\Presentations\Application\PresentationAssets;
use Modules\Presentations\Application\PresentationsCopy;
use Modules\Presentations\Application\Services\DeckRenderer;
use Modules\Presentations\Application\Services\PresentationService;
use Modules\Presentations\Domain\SlideSectionKind;

/**
 * PresentationHeroSection — the landing's opening band, filled by a deck.
 *
 * The section claims one name, `hero`, the name the landing owns. The Site
 * surface keeps its own band when this returns null: no published deck is
 * flagged, the deck has no slides, or the module is removed. A flag is one
 * explicit click in the panel, not a behaviour of the site.
 *
 * The band carries its own sheet, so it looks the same under Boson, Griffe or
 * the kernel's theme, and it never inherits a theme's hero rules. When the
 * deck has more than one slide the section also carries a small script that
 * rotates them; it is server-rendered with the first slide, so a reader
 * without JavaScript, a crawler and a reduced-motion visitor all get that
 * slide and no timer.
 */
#[AsHomepageSection(name: 'hero')]
final readonly class PresentationHeroSection implements HomepageSection
{
    public function render(PageContext $context): ?string
    {
        // The homepage context carries the language (`sk`, `en`); a deck row
        // stores the canonical code (`sk_SK`, `en_US`). The mapper owns the
        // mapping, so this is the only place the hero asks for it.
        $locale = ContentLocaleServices::mapper()->code($context->locale);
        $service = new PresentationService();
        $hero = $service->hero($locale);

        if (null === $hero) {
            return null;
        }

        $presentation = $hero['presentation'];
        $slides = $service->slides((int) $presentation['id']);
        $sections = $service->sectionsOf((int) $presentation['id']);
        $first = $slides[0] ?? $hero['slide'];
        $copy = PresentationsCopy::for($locale);
        $href = $context->request->absoluteUrl(self::deckPath($locale, $presentation['slug']));
        $cta = '' !== $presentation['cta_label']
            ? $presentation['cta_label']
            : PresentationsCopy::text($copy, 'open');
        $eyebrow = '' !== $first['eyebrow'] ? $first['eyebrow'] : $presentation['eyebrow'];
        $media = self::media($presentation, $first);
        // The band reads the slide body the deck page renders, so the summary
        // stays optional and the band cannot state a second, drifting line.
        $renderer = new MarkdownRenderer();
        $body = self::body($renderer, $first, $sections[(int) $first['id']] ?? []);

        $rotation = count($slides) > 1 ? $this->rotation($presentation, $slides, $copy, $renderer, $sections) : '';
        $motion = $presentation['mono_motion'] ? ' pr-hero--mono-motion' : '';
        $layout = $presentation['split'] ? ' pr-hero--split' : ' pr-hero--stack';

        // The band is the first viewport, so its sheet stays inline; when the
        // module's package is built, the bytes are the compiled ones.
        $assets = new PresentationAssets();

        return '<style nonce="__CSP_NONCE_PLACEHOLDER__">'
            . $assets->heroCss()
            . '</style>'
            . '<section class="pr-hero' . $motion . $layout . '" id="prezentacia"'
            // 7000ms stays a literal here: a constant would be one more
            // declaration for a number with one reader and one writer.
            . ('' === $rotation ? '' : ' data-hero data-hero-interval="7000"'
                . ' data-label-pause="' . self::e(PresentationsCopy::text($copy, 'pause')) . '"'
                . ' data-label-play="' . self::e(PresentationsCopy::text($copy, 'play')) . '"'
                . ' data-hero-slides="' . self::e($rotation) . '"')
            . '>'
            . '<span class="pr-hero__fallback" aria-hidden="true"></span>'
            . '<img class="pr-hero__media" data-hero-media'
            . ('' === $media ? ' hidden' : ' src="' . self::e($media) . '" alt="' . self::e(self::alt($presentation, $first)) . '"')
            . ' loading="eager" fetchpriority="high">'
            . '<span class="pr-hero__scrim" aria-hidden="true"></span>'
            . '<div class="pr-hero__inner">'
            . '<p class="pr-hero__eyebrow" data-hero-eyebrow' . ('' === $eyebrow ? ' hidden' : '') . '>' . self::e($eyebrow) . '</p>'
            . '<h1 class="pr-hero__title" data-hero-title>' . self::e($first['title']) . '</h1>'
            . ('' === $body ? '' : '<div class="pr-hero__text" data-hero-text>' . $body . '</div>')
            . '<p class="pr-hero__actions">'
            . '<a class="pr-hero__button" href="' . self::e($href) . '">' . self::e($cta) . '</a>'
            . '<span class="pr-hero__meta">' . self::e(PresentationsCopy::slideCount($copy, count($slides))) . '</span>'
            . ('' === $rotation
                ? ''
                : '<button class="pr-hero__pause" type="button" data-hero-pause aria-pressed="false" hidden>'
                    . self::e(PresentationsCopy::text($copy, 'pause')) . '</button>')
            . '</p>'
            . ('' === $rotation ? '' : self::dots($slides, $copy))
            . '</div>'
            // The band fills the screen, so its foot says the page keeps
            // going: a drawn mouse with a falling wheel, wrapped in a link
            // to the landing's first band. The id belongs to the landing
            // (the Site surface renders it under the hero), which is why
            // this module links to it by name instead of importing Site.
            . '<a class="pr-hero__cue" href="#sluzby">'
            . '<span class="pr-hero__cue-mouse" aria-hidden="true">'
            . '<span class="pr-hero__cue-wheel"></span></span>'
            . '<span class="pr-hero__cue-label">' . self::e(PresentationsCopy::text($copy, 'scroll')) . '</span>'
            . '</a>'
            . '</section>'
            . ('' === $rotation
                ? ''
                : '<script nonce="__CSP_NONCE_PLACEHOLDER__">'
                    . $assets->heroScript()
                    . '</script>');
    }

    /**
     * One dot per slide, hidden until the script reveals it: without
     * JavaScript the hero has a first slide and no control that jumps to a
     * slide that would not change.
     *
     * @param list<array<string, mixed>> $slides
     * @param array<string, mixed>       $copy
     */
    private static function dots(array $slides, array $copy): string
    {
        $label = PresentationsCopy::text($copy, 'slide');
        $dots = '';

        foreach (array_keys($slides) as $index) {
            $dots .= '<button class="pr-hero__dot" type="button" data-hero-dot="' . $index . '"'
                . ' aria-label="' . self::e($label . ' ' . ($index + 1)) . '"'
                . (0 === $index ? ' aria-current="true"' : '') . '>'
                . '<span class="pr-hero__dot-track"><span class="pr-hero__dot-fill"></span></span>'
                . '</button>';
        }

        return '<div class="pr-hero__dots" data-hero-dots hidden>' . $dots . '</div>';
    }

    /**
     * @param array<string, mixed>                 $presentation
     * @param list<array<string, mixed>>           $slides
     * @param array<int, list<array<string, mixed>>> $sections
     */
    private function rotation(array $presentation, array $slides, array $copy, MarkdownRenderer $renderer, array $sections): string
    {
        $rows = [];

        foreach ($slides as $slide) {
            $rows[] = [
                'media' => self::media($presentation, $slide),
                'alt' => self::alt($presentation, $slide),
                'eyebrow' => '' !== (string) $slide['eyebrow'] ? (string) $slide['eyebrow'] : (string) $presentation['eyebrow'],
                'title' => (string) $slide['title'],
                'body' => self::body($renderer, $slide, $sections[(int) $slide['id']] ?? []),
            ];
        }

        return (string) json_encode(
            $rows,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
        );
    }

    /**
     * The slide body, rendered by the module that also renders the deck page:
     * the band and the slide cannot disagree about what the Markdown means.
     *
     * A grid slide may have no body of its own, so the band reads the first
     * text or quote cell instead of opening empty. The cells are read in the
     * order the renderer prints them, so the band quotes the slide.
     *
     * @param array<string, mixed>       $slide
     * @param list<array<string, mixed>> $sections
     */
    private static function body(MarkdownRenderer $renderer, array $slide, array $sections = []): string
    {
        if ('' !== (string) $slide['body']) {
            return $renderer->render((string) $slide['body']);
        }

        foreach ($sections as $section) {
            $kind = SlideSectionKind::tryFrom((string) ($section['kind'] ?? ''));

            if (SlideSectionKind::Text !== $kind && SlideSectionKind::Quote !== $kind) {
                continue;
            }

            if ('' !== trim((string) ($section['body'] ?? ''))) {
                return $renderer->render((string) $section['body']);
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $presentation
     * @param array<string, mixed> $slide
     */
    private static function media(array $presentation, array $slide): string
    {
        $path = DeckRenderer::mediaPath(
            '' !== (string) $slide['media'] ? (string) $slide['media'] : (string) $presentation['hero_media'],
        );

        if (!DeckRenderer::isVideoPath($path)) {
            return $path;
        }

        // The band is an image with a scrim and a claim over it; a video
        // pauses behind a visitor who did not ask for one.
        error_log('[presentations] the hero band keeps a still, not a video: ' . $path);
        $path = DeckRenderer::mediaPath((string) $presentation['hero_media']);

        return DeckRenderer::isVideoPath($path) ? '' : $path;
    }

    /**
     * @param array<string, mixed> $presentation
     * @param array<string, mixed> $slide
     */
    private static function alt(array $presentation, array $slide): string
    {
        return '' !== (string) $slide['media_alt'] ? (string) $slide['media_alt'] : (string) $presentation['title'];
    }

    private static function deckPath(string $locale, string $slug): string
    {
        return ContentLocaleServices::mapper()->urlPrefix($locale) . '/prezentacie/' . rawurlencode($slug);
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
