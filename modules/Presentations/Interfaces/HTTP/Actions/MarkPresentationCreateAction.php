<?php

declare(strict_types = 1);

namespace Modules\Presentations\Interfaces\HTTP\Actions;

use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\ResolvesRouteUrls;
use Modules\Markdown\Application\Services\MarkdownRenderer;
use Modules\Presentations\Application\Services\PresentationPageCache;
use Modules\Presentations\Application\Services\PresentationService;
use Modules\Presentations\Interfaces\HTTP\PresentationMarkUi;

/**
 * GET|POST /mark/presentations/create — a new deck.
 *
 * A duplicate slug in one language is refused at the boundary with the form's
 * own message, because the database's unique constraint is the backstop and
 * the user needs a sentence, not an exception.
 */
#[Route(path: '/mark/presentations/create', method: 'GET|POST', name: 'presentations.admin.create')]
final class MarkPresentationCreateAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $locale = PresentationMarkUi::requestLocale($request);

        if (!$request->isMethod('POST')) {
            return Response::html(PresentationMarkUi::deckForm(null, ['locale' => $locale], [], $locale, $this->router()));
        }

        ['data' => $data, 'errors' => $errors] = PresentationMarkUi::deckRequest($request);

        if ([] !== $errors) {
            return Response::html(PresentationMarkUi::deckForm(null, $data, $errors, $locale, $this->router()), 400);
        }

        $slug = '' !== $data['slug'] ? $data['slug'] : MarkdownRenderer::slugify($data['title']);
        $service = new PresentationService();

        if ($service->existsSlug($slug, $data['locale'])) {
            return Response::html(
                PresentationMarkUi::deckForm(null, array_merge($data, ['slug' => $slug]), ['A deck with this slug already exists in this language.'], $locale, $this->router()),
                400,
            );
        }

        $id = $service->create(array_merge($data, ['slug' => $slug]));
        PresentationPageCache::invalidate();

        return Response::redirect(
            $this->url('presentations.admin.slides', ['id' => $id])
            . '?locale=' . PresentationMarkUi::language($data['locale'])
            . '&toast=' . rawurlencode('Presentation created'),
        );
    }
}
