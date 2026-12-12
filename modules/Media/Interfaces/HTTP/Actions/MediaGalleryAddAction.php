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
 * Append selected media assets to a gallery — POST /mark/media/galleries/add.
 *
 * The grid posts `ids[]` in the order the boxes appear; this action resolves
 * those ids to URLs and hands them to the service, which owns the dedupe and
 * the position arithmetic. An id the library no longer holds is skipped, not
 * fatal: a stale grid tab must not fail the whole batch.
 *
 * The URL is resolved here rather than stored from the form, and an asset
 * whose provider cannot be built in this environment resolves to `''`. That
 * one is skipped by the service and counted, exactly like the grid's own
 * placeholder, instead of leaving a broken image in the gallery.
 */
#[Route(path: '/mark/media/galleries/add', method: 'POST', name: 'media.gallery-add')]
final class MediaGalleryAddAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $galleryId = $request->bodyString('gallery_id');
        $listUrl = $this->url('media.galleries');
        $editUrl = '' !== $galleryId
            ? $this->url('media.gallery-edit', ['id' => $galleryId])
            : $listUrl;

        if ('' === $galleryId) {
            return MediaWriteResponses::refusal($request, 'Choose a gallery first.', $listUrl);
        }

        $rawIds = $request->body('ids');
        $ids = [];

        foreach (is_array($rawIds) ? $rawIds : [] as $rawId) {
            if (is_string($rawId) && '' !== $rawId) {
                $ids[] = $rawId;
            }
        }

        if ([] === $ids) {
            return MediaWriteResponses::refusal($request, 'Select at least one file.', $editUrl);
        }

        $found = [];

        foreach (MediaServices::repository()->findByIds($ids) as $asset) {
            $found[$asset->id()] = $asset;
        }

        $items = [];

        // Submission order, not the database's order: the editor chose the
        // thumbnails in a sequence and the appended items follow it.
        foreach ($ids as $id) {
            if (!isset($found[$id])) {
                continue;
            }

            $asset = $found[$id];
            $items[] = [
                'url' => MediaServices::urlFor($asset),
                'alt' => $asset->altText(),
            ];
        }

        if ([] === $items) {
            return MediaWriteResponses::refusal(
                $request,
                'None of the selected files are in the media library.',
                $editUrl,
            );
        }

        $result = MediaServices::galleries()->addAssets($galleryId, $items);

        if (!$result->ok) {
            return MediaWriteResponses::refusal($request, $result->error(), $listUrl);
        }

        $slug = $result->context['slug'];
        $added = $result->context['added'];
        $skipped = $result->context['skipped'];

        CacheInvalidator::flush();
        AuditServices::log(
            'media.gallery-add',
            'media',
            sprintf('Added %d asset(s) to gallery: %s', $added, $slug),
            $request->getClientIp(),
        );

        $message = sprintf('Added %d file(s) to "%s".', $added, $slug);

        if ($skipped > 0) {
            $message .= sprintf(' %d skipped.', $skipped);
        }

        return MediaWriteResponses::success($request, $message, $editUrl);
    }
}
