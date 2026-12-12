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
 * Create a gallery — POST /mark/media/galleries/create.
 *
 * A slug is refused rather than coerced: `Galashow` or `..` is a message, not
 * a second slug the editor did not ask for. The uniqueness race is handled by
 * the service through the unique index, so two editors submitting one slug get
 * a refusal instead of a 500.
 */
#[Route(path: '/mark/media/galleries/create', method: 'POST', name: 'media.gallery-create')]
final class MediaGalleryCreateAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $result = MediaServices::galleries()->create(
            $request->bodyString('title'),
            $request->bodyString('slug'),
        );

        $listUrl = $this->url('media.galleries');

        if (!$result->ok) {
            return MediaWriteResponses::refusal($request, $result->error(), $listUrl);
        }

        $slug = $result->context['slug'];
        $title = $result->context['title'];

        CacheInvalidator::flush();
        AuditServices::log(
            'media.gallery-create',
            'media',
            'Created gallery: ' . $slug,
            $request->getClientIp(),
        );

        return MediaWriteResponses::success(
            $request,
            'Gallery "' . $title . '" created.',
            $listUrl,
        );
    }
}
