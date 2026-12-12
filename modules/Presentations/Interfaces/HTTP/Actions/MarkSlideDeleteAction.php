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
 * POST /mark/presentations/{id}/slides/{slideId}/delete — the slide leaves and
 * the rest keep 1..n, so the deck never renders a hole.
 */
#[Route(path: '/mark/presentations/{id}/slides/{slideId}/delete', method: 'POST', name: 'presentations.admin.slide.delete')]
final class MarkSlideDeleteAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $id = (int) ($request->routeParam('id') ?? '0');
        $slideId = (int) ($request->routeParam('slideId') ?? '0');
        $locale = PresentationMarkUi::requestLocale($request);

        (new PresentationService())->deleteSlide($slideId);
        PresentationPageCache::invalidate();

        return Response::redirect(
            $this->url('presentations.admin.slides', ['id' => $id])
            . '?locale=' . PresentationMarkUi::language($locale)
            . '&toast=' . rawurlencode('Slide deleted'),
        );
    }
}
