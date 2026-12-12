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
use Modules\Presentations\Domain\SlideLayout;
use Modules\Presentations\Interfaces\HTTP\PresentationMarkUi;

/**
 * GET|POST /mark/presentations/{id}/slides/{slideId} — edit one slide.
 */
#[Route(path: '/mark/presentations/{id}/slides/{slideId}', method: 'GET|POST', name: 'presentations.admin.slide.edit')]
final class MarkSlideEditAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $locale = PresentationMarkUi::requestLocale($request);
        $id = (int) ($request->routeParam('id') ?? '0');
        $slideId = (int) ($request->routeParam('slideId') ?? '0');
        $service = new PresentationService();
        $deck = $service->find($id);
        $slide = $service->findSlide($slideId);

        if (null === $deck || null === $slide || $slide['presentation_id'] !== $id) {
            return Response::html(
                CardboardLayout::render('Not found', CardboardLayout::emptyState('Slide not found'), 'presentations', router: $this->router()),
                404,
            );
        }

        if (!$request->isMethod('POST')) {
            return Response::html(PresentationMarkUi::slideForm(
                $deck,
                $slide,
                self::slideData($slide),
                [],
                $locale,
                $this->router(),
                $service->sections($slideId),
            ));
        }

        [
            'data' => $data,
            'errors' => $errors,
            'sections' => $postedSections,
            'stage' => $refusedStage,
        ] = PresentationMarkUi::slideRequest($request);

        if ([] !== $errors) {
            return Response::html(
                PresentationMarkUi::slideForm(
                    $deck,
                    $slide,
                    $data,
                    $errors,
                    $locale,
                    $this->router(),
                    $postedSections,
                    $refusedStage,
                ),
                400,
            );
        }

        $storedLayout = SlideLayout::tryFrom($slide['layout']) ?? SlideLayout::Auto;
        $postedLayout = SlideLayout::tryFrom($data['layout']) ?? SlideLayout::Auto;

        $service->updateSlide($slideId, $data);

        // Only a slide that was already a grid rendered its cells, so only
        // that save posts a complete cell list. An `auto` form renders no
        // field sets and posts no `cells`, and replacing the rows with that
        // empty list would delete the dormant sections the operator kept.
        $dropped = $storedLayout->isGrid() && $postedLayout->isGrid()
            ? $service->replaceSections($slideId, $postedSections)
            : 0;

        PresentationPageCache::invalidate();

        $toast = 'Slide saved';

        if ($dropped > 0) {
            $toast .= '. Sections outside the new layout were dropped: ' . $dropped;
        }

        return Response::redirect(
            $this->url('presentations.admin.slides', ['id' => $id])
            . '?locale=' . PresentationMarkUi::language($locale)
            . '&toast=' . rawurlencode($toast),
        );
    }

    /**
     * @param array<string, mixed> $slide
     *
     * @return array<string, string>
     */
    private static function slideData(array $slide): array
    {
        return [
            'eyebrow' => (string) $slide['eyebrow'],
            'title' => (string) $slide['title'],
            'body' => (string) $slide['body'],
            'media' => (string) $slide['media'],
            'media_alt' => (string) $slide['media_alt'],
            'tone' => (string) $slide['tone'],
            'notes' => (string) $slide['notes'],
            'layout' => (string) $slide['layout'],
        ];
    }
}
