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
 * POST /mark/presentations/{id}/order — a deck's slides in one posted order.
 *
 * The path is not `/slides/order`, which the screen's own shape suggests:
 * `MarkSlideEditAction` answers `GET|POST /mark/presentations/{id}/slides/{slideId}`,
 * and `Router::matchPass()` takes the first pattern that matches both the path
 * and the method in scan order, which is filesystem order. A checkout that
 * scanned the edit route first would read `order` as a slide id and answer 404,
 * so the order route stands one segment higher where no other pattern reaches.
 *
 * The service refuses a list that is not exactly this deck's slides, because a
 * form is an input and not a guarantee: a hand posted `order` cannot move a
 * slide out of its deck.
 */
#[Route(path: '/mark/presentations/{id}/order', method: 'POST', name: 'presentations.admin.slide.order')]
final class MarkSlideOrderAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $id = (int) ($request->routeParam('id') ?? '0');
        $locale = PresentationMarkUi::requestLocale($request);
        $service = new PresentationService();
        $deck = $service->find($id);

        if (null === $deck) {
            return Response::html(
                CardboardLayout::render('Not found', CardboardLayout::emptyState('Presentation not found'), 'presentations', router: $this->router()),
                404,
            );
        }

        $order = self::order($request->bodyString('order'));

        if (null === $order || !$service->reorderSlides($id, $order)) {
            return Response::html(
                PresentationMarkUi::slides(
                    $deck,
                    $service->slides($id),
                    $locale,
                    $this->router(),
                    ['That list is not this deck\'s slides. Nothing was moved.'],
                ),
                400,
            );
        }

        PresentationPageCache::invalidate();

        return Response::redirect(
            $this->url('presentations.admin.slides', ['id' => $id])
            . '?locale=' . PresentationMarkUi::language($locale)
            . '&toast=' . rawurlencode('Slides reordered'),
        );
    }

    /**
     * The posted list, or null when a part is empty or not a number.
     *
     * An `(int)` cast alone would turn `order=abc` into slide 0 and let the
     * service's set check answer a refusal with the wrong reason. Refusing the
     * parse keeps the two answers apart: a malformed body is not a list that
     * named a foreign slide.
     *
     * @return list<int>|null
     */
    private static function order(string $raw): ?array
    {
        $ids = [];

        foreach (explode(',', $raw) as $part) {
            $part = trim($part);

            if ('' === $part || 1 !== preg_match('/^[0-9]+$/', $part)) {
                return null;
            }

            $ids[] = (int) $part;
        }

        return $ids;
    }
}
