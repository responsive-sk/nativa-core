<?php

declare(strict_types = 1);

namespace Modules\Presentations\Interfaces\HTTP\Actions;

use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\ResolvesRouteUrls;
use Modules\Presentations\Application\Services\PresentationPageCache;
use Modules\Presentations\Application\Services\PresentationService;
use Modules\Presentations\Interfaces\HTTP\PresentationMarkUi;

/**
 * POST /mark/presentations/{id}/slides/{slideId}/move — one step up or down.
 *
 * The service renumbers the whole list from 1 inside one transaction, so a
 * move can never leave two slides on one position or a hole in the order.
 */
#[Route(path: '/mark/presentations/{id}/slides/{slideId}/move', method: 'POST', name: 'presentations.admin.slide.move')]
final class MarkSlideMoveAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $id = (int) ($request->routeParam('id') ?? '0');
        $slideId = (int) ($request->routeParam('slideId') ?? '0');
        $locale = PresentationMarkUi::requestLocale($request);
        $direction = 'up' === $request->bodyString('direction') ? -1 : 1;

        (new PresentationService())->moveSlide($slideId, $direction);
        PresentationPageCache::invalidate();

        return Response::redirect(
            $this->url('presentations.admin.slides', ['id' => $id])
            . '?locale=' . PresentationMarkUi::language($locale)
            . '&toast=' . rawurlencode('Slide moved'),
        );
    }
}
