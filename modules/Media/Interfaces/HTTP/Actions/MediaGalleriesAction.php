<?php

declare(strict_types = 1);

namespace Modules\Media\Interfaces\HTTP\Actions;

use Modules\Cardboard\Interfaces\HTTP\CardboardLayout;
use Modules\Core\Application\Services\View\ViewRenderer;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\ResolvesRouteUrls;
use Modules\Media\Domain\Model\MediaGallery;
use Modules\Media\Interfaces\HTTP\MediaWriteResponses;
use Modules\Media\Interfaces\HTTP\MediaServices;

/**
 * Galleries list — GET /mark/media/galleries.
 *
 * The list and the create form share one screen on purpose: a gallery is a
 * name and a slug, and making an editor visit a second page to create one is
 * a navigation cost with nothing behind it. The edit page is where the rows
 * live, and that is a real second step because it needs a gallery id.
 */
#[Route(path: '/mark/media/galleries', method: 'GET', name: 'media.galleries')]
final class MediaGalleriesAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $content = ViewRenderer::render('Modules/Media/Interfaces/HTTP/templates/media-galleries.phtml', [
            'url'   => $this->urlBuilder(),
            'csrf'  => CardboardLayout::csrfField(),
            'rows'  => $this->rows(MediaServices::galleries()->all()),
            'toast' => MediaWriteResponses::toast($request),
        ]);

        if (CardboardLayout::isHtmx($request)) {
            return Response::html($content);
        }

        return Response::html(CardboardLayout::render(
            'Galleries',
            $content,
            'media',
            router: $this->router(),
        ));
    }

    /**
     * @param list<MediaGallery> $galleries
     */
    private function rows(array $galleries): string
    {
        if ([] === $galleries) {
            return '<tr><td colspan="4" class="m-muted">No galleries yet. Create one above, then add photos from the media library.</td></tr>';
        }

        $csrf = CardboardLayout::csrfField();
        $rows = '';

        foreach ($galleries as $gallery) {
            $title = CardboardLayout::e($gallery->title());
            $slug = CardboardLayout::e($gallery->slug());
            $editUrl = CardboardLayout::e($this->url('media.gallery-edit', ['id' => $gallery->id()]));
            $deleteUrl = CardboardLayout::e($this->url('media.gallery-delete', ['id' => $gallery->id()]));

            $rows .= '<tr>'
                . '<td><a href="' . $editUrl . '">' . $title . '</a>'
                . '<div class="m-muted m-mono">' . $slug . '</div></td>'
                . '<td><span class="m-badge m-badge-gray">' . $gallery->itemCount() . '</span></td>'
                . '<td><code class="m-mono">{{gallery:' . $slug . '}}</code></td>'
                . '<td><div class="cba-actions-row">'
                . '<a class="m-btn m-btn-sm" href="' . $editUrl . '">Edit</a>'
                . '<form method="post" action="' . $deleteUrl . '" data-confirm="Delete this gallery and all its items?">'
                . $csrf
                . '<button class="m-btn m-btn-sm m-btn-error" type="submit">Delete</button>'
                . '</form>'
                . '</div></td>'
                . '</tr>';
        }

        return $rows;
    }
}
