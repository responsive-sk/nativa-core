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
 * POST /mark/presentations/{id}/hero — set or clear the landing's deck.
 *
 * The form says which way it goes: `hero=1` (the default, so the plain
 * "Use as hero" form keeps working) flags the deck, and `hero=0` from the
 * same cell clears it.
 *
 * The service clears the previous hero in the same locale inside the same
 * transaction, so the locale holds one hero and the partial index is the
 * backstop rather than the error.
 */
#[Route(path: '/mark/presentations/{id}/hero', method: 'POST', name: 'presentations.admin.hero')]
final class MarkPresentationHeroAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $id = (int) ($request->routeParam('id') ?? '0');
        $service = new PresentationService();
        $locale = $service->localeOf($id);

        if (null === $locale) {
            // No deck means nothing was flagged or cleared, so the redirect
            // carries the language and no toast sentence about the band.
            return $this->back('sk_SK', null);
        }

        $hero = '0' !== $request->bodyString('hero', '1');
        $service->setHero($id, $hero);
        PresentationPageCache::invalidate();

        return $this->back($locale, $hero);
    }

    private function back(string $locale, ?bool $hero): Response
    {
        $toast = match ($hero) {
            true => '&toast=' . rawurlencode('The landing now opens with this deck'),
            false => '&toast=' . rawurlencode('The landing no longer opens with this deck'),
            null => '',
        };

        return Response::redirect(
            $this->url('presentations.admin.index')
            . '?locale=' . PresentationMarkUi::language($locale)
            . $toast,
        );
    }
}
