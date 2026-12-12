<?php

declare(strict_types = 1);

namespace Modules\Presentations\Interfaces\HTTP\Actions;

use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\ErrorPageRenderer;
use Modules\Core\Interfaces\HTTP\ResolvesRouteUrls;
use Modules\Presentations\Application\PresentationsCopy;
use Modules\Presentations\Application\Services\DeckRenderer;
use Modules\Presentations\Application\Services\PresentationService;

/**
 * PresentationDeckAction — GET /prezentacie/{slug}.
 *
 * A deck is its own document, not a themed page: the route is the deck's
 * address, and the URL is what the presentation is sent as. A draft or an
 * unknown slug is the site's 404, so a link that stopped working does not
 * answer with a broken deck.
 */
#[Route(path: '/prezentacie/{slug}', method: 'GET', name: 'presentations.deck')]
final class PresentationDeckAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $slug = $request->routeParam('slug');
        $slug = is_string($slug) ? $slug : '';
        $locale = self::requestLocale($request);

        if (1 !== preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $slug)) {
            return self::notFound($request, $locale);
        }

        $service = new PresentationService();
        $presentation = $service->findBySlug($slug, $locale);

        if (null === $presentation) {
            return self::notFound($request, $locale);
        }

        $slides = $service->slides($presentation['id']);
        $sections = $service->sectionsOf($presentation['id']);

        return Response::html((new DeckRenderer($request, $locale, $presentation, $slides, $sections))->render());
    }

    private static function notFound(Request $request, string $locale): Response
    {
        $copy = PresentationsCopy::for($locale);

        return ErrorPageRenderer::response(
            404,
            PresentationsCopy::text($copy, 'not_found_title'),
            PresentationsCopy::text($copy, 'not_found_text'),
            $request->getPathInfo(),
        );
    }

    private static function requestLocale(Request $request): string
    {
        $locale = $request->getAttribute('locale');

        return is_string($locale) && '' !== $locale
            ? $locale
            : ContentLocaleServices::mapper()->defaultLocale();
    }
}
