<?php

declare(strict_types = 1);

namespace Modules\Presentations\Interfaces\HTTP\Actions;

use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Core\Application\Services\ShellContextProviderRegistry;
use Modules\Core\Application\Services\View\InlineCss;
use Modules\Core\Domain\PageSurface;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\FrontendLayout;
use Modules\Core\Interfaces\HTTP\ResolvesRouteUrls;
use Modules\Core\Interfaces\HTTP\ThemeResolver;
use Modules\Presentations\Application\PresentationAssets;
use Modules\Presentations\Application\PresentationsCopy;
use Modules\Presentations\Application\Services\DeckRenderer;
use Modules\Presentations\Application\Services\PresentationService;

/**
 * PresentationsIndexAction — GET /prezentacie.
 *
 * The published decks of the visitor's locale, as cards in the site's shell.
 * A deck is a link you send, so the index is `noindex`; the cards are the
 * deck's own, and the shell stays the kernel's.
 */
#[Route(path: '/prezentacie', method: 'GET', name: 'presentations.index')]
final class PresentationsIndexAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $locale = self::requestLocale($request);
        $copy = PresentationsCopy::for($locale);
        $decks = (new PresentationService())->published($locale);
        $theme = (new ThemeResolver())->resolve($request);
        $prefix = ContentLocaleServices::mapper()->urlPrefix($locale);
        $siteName = ShellContextProviderRegistry::siteName() ?? 'responsive.sk';
        $title = PresentationsCopy::text($copy, 'index_title');

        $cards = '';

        foreach ($decks as $deck) {
            $href = $request->absoluteUrl($prefix . '/prezentacie/' . rawurlencode($deck['slug']));
            $media = DeckRenderer::mediaPath($deck['hero_media']);
            $image = '' === $media
                ? '<span class="pr-index__image pr-index__image--empty" aria-hidden="true"></span>'
                : '<img class="pr-index__image" src="' . self::e($media) . '" alt="' . self::e($deck['title']) . '" loading="lazy" decoding="async">';

            $cards .= '<li class="pr-index__item">'
                . '<a class="pr-index__card" href="' . self::e($href) . '">'
                . $image
                . '<span class="pr-index__text">'
                . ('' === $deck['eyebrow'] ? '' : '<span class="pr-index__eyebrow">' . self::e($deck['eyebrow']) . '</span>')
                . '<span class="pr-index__title">' . self::e($deck['title']) . '</span>'
                . ('' === $deck['summary'] ? '' : '<span class="pr-index__summary">' . self::e($deck['summary']) . '</span>')
                . '<span class="pr-index__meta">' . self::e(PresentationsCopy::slideCount($copy, $deck['slide_count'])) . '</span>'
                . '</span></a></li>';
        }

        // The index is composed inside the site shell, so its sheet rides the
        // head when the build has one; without a build the inline block is the
        // page it always was.
        $indexCss = (new PresentationAssets())->indexCssUrl();

        $content = (null === $indexCss
            ? '<style nonce="__CSP_NONCE_PLACEHOLDER__">'
                . InlineCss::file('Modules/Presentations/Interfaces/HTTP/assets/styles/index.css')
                . '</style>'
            : '')
            . '<section class="pr-index">'
            . '<p class="pr-index__label">' . self::e($siteName) . '</p>'
            . '<h1 class="pr-index__heading">' . self::e($title) . '</h1>'
            . '<p class="pr-index__lead">' . self::e(PresentationsCopy::text($copy, 'index_lead')) . '</p>'
            . ([] === $decks
                ? '<p class="pr-index__empty">' . self::e(PresentationsCopy::text($copy, 'index_empty')) . '</p>'
                : '<ul class="pr-index__grid">' . $cards . '</ul>')
            . '</section>';

        return Response::html(FrontendLayout::render(
            $title . ' · ' . $siteName,
            $content,
            currentPath: $prefix . '/prezentacie',
            surface: PageSurface::LISTING,
            canonicalUrl: $request->absoluteUrl($prefix . '/prezentacie'),
            hreflangLinks: self::hreflang($request),
            noindex: true,
            theme: $theme,
            headStylesheets: null === $indexCss ? null : [$indexCss],
        ));
    }

    /**
     * @return array<string, string>
     */
    private static function hreflang(Request $request): array
    {
        $mapper = ContentLocaleServices::mapper();
        $base = $request->absoluteUrl('');
        $links = [];

        foreach ($mapper->locales() as $code) {
            $links[$mapper->languageCode($code)] = $base . $mapper->urlPrefix($code) . '/prezentacie';
        }

        $links['x-default'] = $base . $mapper->urlPrefix($mapper->defaultLocale()) . '/prezentacie';

        return $links;
    }

    private static function requestLocale(Request $request): string
    {
        $locale = $request->getAttribute('locale');

        return is_string($locale) && '' !== $locale
            ? $locale
            : ContentLocaleServices::mapper()->defaultLocale();
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
