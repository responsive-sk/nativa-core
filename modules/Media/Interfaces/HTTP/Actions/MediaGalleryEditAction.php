<?php

declare(strict_types = 1);

namespace Modules\Media\Interfaces\HTTP\Actions;

use Modules\Audit\Interfaces\HTTP\AuditServices;
use Modules\Cardboard\Interfaces\HTTP\CardboardLayout;
use Modules\Core\Application\Services\View\ViewRenderer;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\ResolvesRouteUrls;
use Modules\Media\Domain\Model\MediaGallery;
use Modules\Media\Domain\Model\MediaGalleryItem;
use Modules\Media\Interfaces\HTTP\MediaWriteResponses;
use Modules\Media\Interfaces\HTTP\MediaServices;
use Modules\PageCache\Application\Services\CacheInvalidator;

/**
 * Edit a gallery — GET|POST /mark/media/galleries/{id}/edit.
 *
 * The row form posts every item at once: its id, its alt text, its position
 * and whether it should be removed. It never posts a URL an editor typed,
 * because a photo enters a gallery only from the media grid; the hidden URL is
 * there to re-render a refused save, not to be trusted by the service.
 *
 * A refusal re-renders the form with the submitted rows and the message,
 * instead of redirecting. A redirect would lose the order and alt text the
 * editor just typed, and "your save was refused" with the work gone is a
 * worse answer than the same form with one line above it.
 */
#[Route(path: '/mark/media/galleries/{id}/edit', method: 'GET|POST', name: 'media.gallery-edit')]
final class MediaGalleryEditAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $id = $request->routeParam('id');

        if (null === $id || '' === $id) {
            return Response::redirect($this->url('media.galleries'));
        }

        $service = MediaServices::galleries();
        $gallery = $service->findById($id);

        if (null === $gallery) {
            return Response::redirect($this->url('media.galleries'));
        }

        if ($request->isMethod('POST')) {
            return $this->save($request, $gallery);
        }

        return $this->renderForm(
            $request,
            $gallery,
            $this->itemRows($service->itemsFor($gallery->id())),
            '',
            $gallery->title(),
        );
    }

    private function save(Request $request, MediaGallery $gallery): Response
    {
        $title = $request->bodyString('title');
        $rawRows = $request->body('items');
        $rows = is_array($rawRows) ? $rawRows : [];

        $result = MediaServices::galleries()->update($gallery->id(), $title, $rows);

        if (!$result->ok) {
            $posted = $this->postedRows($rows);

            return $this->renderForm(
                $request,
                $gallery,
                [] !== $posted ? $posted : $this->itemRows(MediaServices::galleries()->itemsFor($gallery->id())),
                $result->error(),
                $title,
            );
        }

        $slug = $result->context['slug'];
        $items = $result->context['items'];

        CacheInvalidator::flush();
        AuditServices::log(
            'media.gallery-update',
            'media',
            sprintf('Updated gallery: %s (%d items)', $slug, $items),
            $request->getClientIp(),
        );

        return MediaWriteResponses::success(
            $request,
            sprintf('Gallery "%s" saved.', $title),
            $this->url('media.gallery-edit', ['id' => $gallery->id()]),
        );
    }

    /**
     * @param list<array{id: string, url: string, alt: string, position: string, remove: bool}> $rows
     */
    private function renderForm(Request $request, MediaGallery $gallery, array $rows, string $error, string $title): Response
    {
        $content = ViewRenderer::render('Modules/Media/Interfaces/HTTP/templates/media-gallery-edit.phtml', [
            'url'          => $this->urlBuilder(),
            'csrf'         => CardboardLayout::csrfField(),
            'galleryTitle' => CardboardLayout::e('' !== $title ? $title : $gallery->title()),
            'gallerySlug'  => CardboardLayout::e($gallery->slug()),
            'error'        => '' !== $error
                ? '<div class="cba-msg cba-msg--err" role="alert">' . CardboardLayout::e($error) . '</div>'
                : '',
            'rows'         => $this->renderRows($rows),
            'saveUrl'      => CardboardLayout::e($this->url('media.gallery-edit', ['id' => $gallery->id()])),
            'backUrl'      => CardboardLayout::e($this->url('media.galleries')),
            'deleteUrl'    => CardboardLayout::e($this->url('media.gallery-delete', ['id' => $gallery->id()])),
            'toast'        => MediaWriteResponses::toast($request),
        ]);

        if (CardboardLayout::isHtmx($request)) {
            return Response::html($content);
        }

        return Response::html(CardboardLayout::render(
            'Edit gallery',
            $content,
            'media',
            router: $this->router(),
        ));
    }

    /**
     * @param list<MediaGalleryItem> $items
     *
     * @return list<array{id: string, url: string, alt: string, position: string, remove: bool}>
     */
    private function itemRows(array $items): array
    {
        $rows = [];

        foreach ($items as $item) {
            $rows[] = [
                'id'       => $item->id(),
                'url'      => $item->url(),
                'alt'      => $item->alt(),
                'position' => (string) $item->position(),
                'remove'   => false,
            ];
        }

        return $rows;
    }

    /**
     * The rows a refused save posts back, narrowed to the fields the template
     * renders. A value of the wrong type becomes empty rather than a warning:
     * the refusal message already tells the editor the save was refused, and
     * a form cannot be re-rendered from an array.
     *
     * @param array<int|string, mixed> $rows
     *
     * @return list<array{id: string, url: string, alt: string, position: string, remove: bool}>
     */
    private function postedRows(array $rows): array
    {
        $posted = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $remove = $row['remove'] ?? null;

            $posted[] = [
                'id'       => is_string($row['id'] ?? null) ? $row['id'] : '',
                'url'      => is_string($row['url'] ?? null) ? $row['url'] : '',
                'alt'      => is_string($row['alt'] ?? null) ? $row['alt'] : '',
                'position' => is_string($row['position'] ?? null) ? $row['position']
                    : (is_int($row['position'] ?? null) ? (string) $row['position'] : '0'),
                'remove'   => in_array($remove, ['1', 1, true], true),
            ];
        }

        return $posted;
    }

    /**
     * @param list<array{id: string, url: string, alt: string, position: string, remove: bool}> $rows
     */
    private function renderRows(array $rows): string
    {
        if ([] === $rows) {
            return '<tr><td colspan="4" class="m-muted">No photos yet. Select files in the media library and choose "Add to gallery".</td></tr>';
        }

        $html = '';

        foreach (array_values($rows) as $index => $row) {
            $id = CardboardLayout::e($row['id']);
            $url = CardboardLayout::e($row['url']);
            $alt = CardboardLayout::e($row['alt']);
            $position = CardboardLayout::e($row['position']);
            $checked = $row['remove'] ? ' checked' : '';
            $preview = '' !== $row['url']
                ? '<img src="' . $url . '" alt="" loading="lazy" class="m-edit-preview__img">'
                : '<span class="m-muted">No preview</span>';

            $html .= '<tr>'
                . '<td>'
                . '<input type="hidden" name="items[' . $index . '][id]" value="' . $id . '">'
                . '<input type="hidden" name="items[' . $index . '][url]" value="' . $url . '">'
                . $preview
                . '<div class="m-muted m-mono">' . $url . '</div>'
                . '</td>'
                . '<td><input class="m-input m-input--block" type="text" maxlength="512"'
                . ' name="items[' . $index . '][alt]" value="' . $alt . '"></td>'
                . '<td><input class="m-input m-input--compact" type="number" step="1"'
                . ' style="width: 70px;" name="items[' . $index . '][position]" value="' . $position . '"></td>'
                . '<td><label class="m-check"><input type="checkbox" name="items[' . $index . '][remove]"'
                . ' value="1"' . $checked . '> Remove</label></td>'
                . '</tr>';
        }

        return $html;
    }
}
