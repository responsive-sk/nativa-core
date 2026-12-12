<?php

declare(strict_types = 1);

namespace Modules\Nativella\Interfaces\HTTP\Actions;

use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;

/**
 * NativellaEventAction: the events the NATIVELLA desktop runtime sends PHP,
 * POST /_nativella/event.
 *
 * The runtime calls this path once per native event: `app.booted`,
 * `window.focused`, `menu.itemClicked`, `timer.fired` and the rest of its
 * vocabulary. Without the route the request matched nothing, and
 * `CsrfMiddleware` refused it before dispatch because the runtime carries no
 * session to mint a token from, so every event was answered 403 and the
 * runtime logged it. The endpoint accepts the runtime's own requests and
 * answers 204, which is the acknowledgement its protocol expects.
 *
 * ## Why this lives in a module and not in the kernel
 *
 * The runtime is optional. A tree that never runs NATIVELLA needs no route
 * for it, so the kernel does not carry one: this slice is installed with
 * `php bin/nativa module:add Nativella` when a desktop build wants it. The only
 * part the kernel keeps is the seam `CsrfMiddleware` needs to recognise the
 * runtime at all, `Request::isNativellaInternalRequest()`. That is a method
 * on a kernel type, not a class, and it stays inert outside NATIVELLA.
 *
 * ## What reaches the 204
 *
 * Only the runtime. A page can POST here, but the CSRF gate still refuses it
 * unless it carries a token, and a token-carrying page lands on the 404 below
 * because only the runtime sets `NATIVELLA_INTERNAL`. Both refusals are
 * deliberate: the path must not become a second, unguarded way into the
 * application. A header that spells the marker cannot stand in for it,
 * because a header arrives as `HTTP_NATIVELLA_INTERNAL`.
 *
 * The body is not decoded yet. Nativella dispatches its events through the
 * framework's event bus, and this kernel has none; a listener contract, so a
 * module can react to a menu click, is a separate change. Until then the
 * endpoint exists so events are acknowledged rather than refused, and a
 * module that needs one reads it from a future port, not from this action.
 */
#[Route(path: '/_nativella/event', method: 'POST', name: 'nativella.event')]
final readonly class NativellaEventAction
{
    public function handle(Request $request): Response
    {
        if (!$request->isNativellaInternalRequest()) {
            return new Response('Not Found', 404);
        }

        return new Response('', 204);
    }
}
