<?php

declare(strict_types = 1);

namespace Modules\Presentations\Interfaces\HTTP\Actions;

use Modules\Cardboard\Interfaces\HTTP\CardboardLayout;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\ResolvesRouteUrls;
use Modules\Presentations\Application\Services\PresentationService;
use Modules\Presentations\Interfaces\HTTP\PresentationMarkUi;

/**
 * GET /mark/presentations/{id}/slides — the deck's ordered slides.
 */
#[Route(path: '/mark/presentations/{id}/slides', method: 'GET', name: 'presentations.admin.slides')]
final class MarkSlidesAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $locale = PresentationMarkUi::requestLocale($request);
        $id = (int) ($request->routeParam('id') ?? '0');
        $service = new PresentationService();
        $deck = $service->find($id);

        if (null === $deck) {
            return Response::html(
                CardboardLayout::render('Not found', CardboardLayout::emptyState('Presentation not found'), 'presentations', router: $this->router()),
                404,
            );
        }

        $toast = $request->queryString('toast');
        $content = ('' === $toast ? '' : CardboardLayout::toast(urldecode($toast)))
            . PresentationMarkUi::slides($deck, $service->slides($id), $locale, $this->router());

        return Response::html($content);
    }
}
