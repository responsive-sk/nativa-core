<?php

declare(strict_types = 1);

namespace Modules\Media\Interfaces\HTTP\Actions;

use Modules\Audit\Interfaces\HTTP\AuditServices;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\ResolvesRouteUrls;
use Modules\Media\Interfaces\HTTP\MediaWriteResponses;
use Modules\Media\Interfaces\HTTP\MediaServices;
use Modules\PageCache\Application\Services\CacheInvalidator;

/**
 * Delete a gallery — POST /mark/media/galleries/{id}/delete.
 *
 * The items go with the gallery in one transaction. A gallery row that
 * vanished while its items stayed would be unreachable from every screen,
 * and no later request would ever clean them up.
 */
#[Route(path: '/mark/media/galleries/{id}/delete', method: 'POST', name: 'media.gallery-delete')]
final class MediaGalleryDeleteAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $id = $request->routeParam('id');
        $listUrl = $this->url('media.galleries');

        if (null === $id || '' === $id) {
            return MediaWriteResponses::refusal($request, 'No gallery was found.', $listUrl);
        }

        $result = MediaServices::galleries()->delete($id);

        if (!$result->ok) {
            return MediaWriteResponses::refusal($request, $result->error(), $listUrl);
        }

        $slug = $result->context['slug'];
        $items = $result->context['items'];

        CacheInvalidator::flush();
        AuditServices::log(
            'media.gallery-delete',
            'media',
            'Deleted gallery: ' . $slug,
            $request->getClientIp(),
        );

        return MediaWriteResponses::success(
            $request,
            sprintf('Gallery "%s" deleted (%d item(s)).', $slug, $items),
            $listUrl,
        );
    }
}
