<?php

declare(strict_types = 1);

namespace Modules\Presentations\Interfaces\HTTP\Actions;

use Modules\Cardboard\Interfaces\HTTP\CardboardLayout;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\ResolvesRouteUrls;
use Modules\Presentations\Application\Port\DeckMarkdown;
use Modules\Presentations\Application\Services\PresentationService;

/**
 * GET /mark/presentations/{id}/download — one deck as the file the export
 * would write, sent to the browser instead of a directory.
 *
 * The codec owns the bytes and `portable()` owns how a stored deck becomes its
 * input, so this route is a read: no file is written, no row is touched and no
 * cache is invalidated.
 *
 * The filename is `<slug>.md` because that is the name the import reads back:
 * a deck is `<dir>/<locale>/<slug>.md`, so the operator saves the file into the
 * locale's folder and the directory then agrees with the front matter.
 */
#[Route(path: '/mark/presentations/{id}/download', method: 'GET', name: 'presentations.admin.download')]
final class MarkPresentationDownloadAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $id = (int) ($request->routeParam('id') ?? '0');
        $service = new PresentationService();
        $deck = $service->find($id);

        if (null === $deck) {
            return Response::html(
                CardboardLayout::render(
                    'Not found',
                    CardboardLayout::emptyState('Presentation not found'),
                    'presentations',
                    router: $this->router(),
                ),
                404,
            );
        }

        $response = new Response(
            (new DeckMarkdown())->write($service->portable($deck)),
        );

        $response->setHeader('Content-Type', 'text/markdown; charset=UTF-8');
        $response->setHeader('Content-Disposition', 'attachment; filename="' . $deck['slug'] . '.md"');

        return $response;
    }
}
