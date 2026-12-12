<?php

declare(strict_types = 1);

namespace Modules\Presentations\Interfaces\HTTP\Actions;

use Modules\Cardboard\Application\Services\CardboardLocale;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\ResolvesRouteUrls;
use Modules\Presentations\Application\Services\PresentationPageCache;
use Modules\Presentations\Application\Services\PresentationService;
use Modules\Presentations\Interfaces\HTTP\PresentationMarkUi;

/**
 * POST /mark/presentations/{id}/delete — the deck and its slides leave one
 * transaction, and the landing's cache is invalidated because the hero may
 * have been this deck.
 */
#[Route(path: '/mark/presentations/{id}/delete', method: 'POST', name: 'presentations.admin.delete')]
final class MarkPresentationDeleteAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $id = (int) ($request->routeParam('id') ?? '0');
        $service = new PresentationService();
        $deck = $service->find($id);
        $locale = $deck['locale'] ?? CardboardLocale::canonical($request->bodyString('locale', 'sk'));

        $service->delete($id);
        PresentationPageCache::invalidate();

        return Response::redirect(
            $this->url('presentations.admin.index')
            . '?locale=' . PresentationMarkUi::language($locale)
            . '&toast=' . rawurlencode('Presentation deleted'),
        );
    }
}
