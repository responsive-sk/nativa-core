<?php

declare(strict_types = 1);

namespace Modules\Media\Interfaces\HTTP;

use Modules\Cardboard\Interfaces\HTTP\CardboardLayout;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;

/**
 * MediaWriteResponses: how a media write answers, in one place.
 *
 * Folder and gallery actions ask the same two questions ("did it work?",
 * "what do I say about it?"), and the answer has to be given twice: once as an
 * HTMX fragment for a panel that swapped its own content, and once as a
 * redirect for a native form POST. Two copies of that branch is how one of
 * them ends up returning a bare fragment to a browser navigation, a white page
 * with a toast script on it.
 *
 * The redirect target is an argument because the two features return to
 * different screens: a folder operation returns to the media index with the
 * folder it touched, a gallery operation returns to the gallery it edited.
 * The query array is merged with the toast, so a refusal can keep the state
 * the user was looking at.
 *
 * `toast()` is the other half. `MediaIndexAction` used to own a private copy
 * of the `?toast=` parsing, which meant a gallery list could render the
 * redirect and keep the message invisible until someone copied the parser a
 * second time. One owner, two callers.
 */
final class MediaWriteResponses
{
    /**
     * The operation succeeded: say so and return to the screen it affects.
     *
     * @param array<string, string> $query
     */
    public static function success(Request $request, string $message, string $url, array $query = []): Response
    {
        return self::answer($request, $message, 'ok', $url, $query);
    }

    /**
     * The operation was refused: the message names the problem, and nothing
     * was written.
     *
     * @param array<string, string> $query
     */
    public static function refusal(Request $request, string $message, string $url, array $query = []): Response
    {
        return self::answer($request, $message, 'err', $url, $query);
    }

    /**
     * The toast a `?toast=` redirect carries, rendered where it lands.
     *
     * A redirect nobody renders is a silent no-op: the user would return to
     * the screen with no sign the save took, which is indistinguishable from a
     * failure. Same wire format the users and roles screens use.
     */
    public static function toast(Request $request): string
    {
        $message = $request->query('toast');

        if (!is_string($message) || '' === $message) {
            return '';
        }

        $isError = 'error' === $request->query('toast-type');

        return CardboardLayout::toast(urldecode($message), $isError ? 'err' : 'ok');
    }

    /**
     * @param array<string, string> $query
     */
    private static function answer(
        Request $request,
        string $message,
        string $type,
        string $url,
        array $query,
    ): Response {
        if (CardboardLayout::isHtmx($request)) {
            return Response::html(CardboardLayout::toast($message, $type));
        }

        $query['toast'] = $message;

        if ('err' === $type) {
            $query['toast-type'] = 'error';
        }

        return Response::redirect($url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }
}
