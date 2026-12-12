<?php

declare(strict_types = 1);

namespace Modules\RestApi\Interfaces\HTTP\Actions;

use Modules\Cardboard\Interfaces\HTTP\CardboardLayout;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\ResolvesRouteUrls;
use Modules\RestApi\Application\Mapping\ApiException;
use Modules\RestApi\Application\Mapping\FieldMapper;
use Modules\RestApi\Application\Mapping\MappingException;
use Modules\RestApi\Domain\Model\FieldContext;
use Modules\RestApi\Domain\Model\ResourceSpec;
use Modules\RestApi\Domain\Model\ServiceSpec;
use Modules\RestApi\Interfaces\HTTP\Panel;
use Modules\RestApi\Interfaces\HTTP\PanelHtml;
use Modules\RestApi\Interfaces\HTTP\RestApiServices;

/**
 * ItemDetailAction — one member, as the service answered.
 *
 * Every stored field is shown, not only the list's columns: the detail page is
 * where an operator looks when a list cell is surprising, so hiding the fields
 * that are not in the table would hide the answer. A field the API did not send
 * renders as an em dash, the same mark `FieldMapper`'s absence rule gives the
 * form, so "null" and "absent" do not silently become "empty".
 *
 * Edit and delete appear only when the resource's action set allows them. The
 * forms post to routes that check the same allowlist again — a hidden button is
 * not a permission.
 */
#[Route(path: '/mark/rest/services/{id}/resources/{resource}/items/{item}', method: 'GET', name: 'mark.rest.item', handlerMethod: 'handle')]
final class ItemDetailAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $spec = Panel::service((string) $request->routeParam('id'));
        $resource = null === $spec ? null : $this->resource($spec, (string) $request->routeParam('resource'));

        if (null === $spec || null === $resource) {
            return Panel::notFound($this->router(), 'That resource does not exist.');
        }

        $id = (string) $request->routeParam('item');

        try {
            $item = RestApiServices::itemReader()->read($spec->service, $resource, $id);
        } catch (ApiException $exception) {
            if ('not_found' === $exception->error->kind) {
                return Panel::notFound($this->router(), $exception->error->message);
            }

            return Panel::error($this->router(), 'The service refused the request', $exception->error->message);
        } catch (MappingException $exception) {
            return Panel::error($this->router(), 'The answer is not an item', $exception->getMessage());
        }

        $mapper = new FieldMapper();
        $details = '<dl class="m-dl">';

        foreach ($resource->fields as $field) {
            if (!$field->visibleIn(FieldContext::Detail)) {
                continue;
            }

            $details .= '<dt>' . CardboardLayout::e($field->label) . '</dt><dd>'
                . CardboardLayout::e($mapper->has($item, $field->name) ? PanelHtml::format($mapper->read($item, $field->name)) : CardboardLayout::EMPTY_VALUE)
                . '</dd>';
        }

        $details .= '</dl>';

        $actions = '';

        if ($resource->actions->allows('update') || $resource->actions->allows('delete')) {
            $actions = '<div class="m-actions-row m-btn-group">';

            if ($resource->actions->allows('update')) {
                $actions .= '<a class="m-btn" href="' . CardboardLayout::e($this->url('mark.rest.item.edit', ['id' => $spec->service->id, 'resource' => $resource->name, 'item' => $id])) . '">Edit</a>';
            }

            if ($resource->actions->allows('delete')) {
                $actions .= '<form class="m-inline-form" method="post" action="' . CardboardLayout::e($this->url('mark.rest.item.delete', ['id' => $spec->service->id, 'resource' => $resource->name, 'item' => $id])) . '" data-confirm="Delete this item?">'
                    . CardboardLayout::csrfField()
                    . '<button class="m-btn m-btn-error" type="submit">Delete</button>'
                    . '</form>';
            }

            $actions .= '</div>';
        }

        $content = '<h1 class="m-heading">' . CardboardLayout::e($resource->name) . ' · ' . CardboardLayout::e($id) . '</h1>'
            . '<p><a href="' . CardboardLayout::e($this->url('mark.rest.items', ['id' => $spec->service->id, 'resource' => $resource->name])) . '">Back to the collection</a></p>'
            . $details
            . $actions;

        return Panel::render($this->router(), $resource->name . ' ' . $id, $content);
    }

    private function resource(ServiceSpec $spec, string $name): ?ResourceSpec
    {
        foreach ($spec->resources as $resource) {
            if ($resource->name === $name) {
                return $resource;
            }
        }

        return null;
    }
}
