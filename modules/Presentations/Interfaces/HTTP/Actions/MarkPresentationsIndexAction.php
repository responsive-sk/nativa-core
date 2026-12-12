<?php

declare(strict_types = 1);

namespace Modules\Presentations\Interfaces\HTTP\Actions;

use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\ResolvesRouteUrls;
use Modules\Presentations\Application\Services\PresentationService;
use Modules\Presentations\Interfaces\HTTP\PresentationMarkUi;

/**
 * GET /mark/presentations — the panel's deck list, one language at a time.
 */
#[Route(path: '/mark/presentations', method: 'GET', name: 'presentations.admin.index')]
final class MarkPresentationsIndexAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $locale = PresentationMarkUi::requestLocale($request);
        $toast = $request->queryString('toast');

        // The UI renders the page whole, shell included. Wrapping it in
        // another layout nested a second sidebar and a second `.cba-wrap`,
        // and the deck table measured 644 px inside the shell's 912 px.
        return Response::html(PresentationMarkUi::index(
            (new PresentationService())->all($locale),
            $locale,
            $this->router(),
            '' === $toast ? '' : urldecode($toast),
        ));
    }
}
