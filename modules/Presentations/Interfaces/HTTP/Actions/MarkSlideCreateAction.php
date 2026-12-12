<?php

declare(strict_types = 1);

namespace Modules\Presentations\Interfaces\HTTP\Actions;

use Modules\Cardboard\Interfaces\HTTP\CardboardLayout;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\ResolvesRouteUrls;
use Modules\Presentations\Application\Services\PresentationPageCache;
use Modules\Presentations\Application\Services\PresentationService;
use Modules\Presentations\Interfaces\HTTP\PresentationMarkUi;

/**
 * GET|POST /mark/presentations/{id}/slides/create — a new slide at the end.
 */
#[Route(path: '/mark/presentations/{id}/slides/create', method: 'GET|POST', name: 'presentations.admin.slide.create')]
final class MarkSlideCreateAction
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

        if (!$request->isMethod('POST')) {
            return Response::html(PresentationMarkUi::slideForm($deck, null, [], [], $locale, $this->router()));
        }

        ['data' => $data, 'errors' => $errors, 'stage' => $refusedStage] = PresentationMarkUi::slideRequest($request);

        if ([] !== $errors) {
            return Response::html(
                PresentationMarkUi::slideForm($deck, null, $data, $errors, $locale, $this->router(), [], $refusedStage),
                400,
            );
        }

        $service->addSlide($id, $data);
        PresentationPageCache::invalidate();

        return Response::redirect(
            $this->url('presentations.admin.slides', ['id' => $id])
            . '?locale=' . PresentationMarkUi::language($locale)
            . '&toast=' . rawurlencode('Slide created'),
        );
    }
}
