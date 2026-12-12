<?php

declare(strict_types = 1);

namespace Modules\Core\Interfaces\HTTP\Actions;

use Modules\Core\Application\Services\DiscoveryEntryRegistry;
use Modules\Core\Application\Services\ShellContextProviderRegistry;
use Modules\Core\Domain\DiscoverySpec;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\FrontendLayout;

/**
 * DiscoveryManifestAction: the agentic resource manifest at both well-known
 * paths and at its dot-free fallback.
 *
 * ARD v0.91 names `/.well-known/ard.json` as the canonical path and calls
 * `/.well-known/ai-catalog.json` its predecessor. Lighthouse 13.6 reads the
 * ARD name first and the old name last, so a deployment that answers only one
 * of them is invisible to half the readers. The bytes are the same document;
 * only the media type differs.
 *
 * A hosting that refuses every request whose first path segment begins with
 * a dot answers the canonical path before PHP runs, so the manifest would be
 * unreachable on it. `FALLBACK_PATH` is the same document at a name no such
 * rule can match, and it is the name the shell and `robots.txt` advertise:
 * a pointer to a path the host answers with 403 is a pointer to nothing.
 *
 * `entries` is what the installed modules contribute through
 * `Modules\Core\Domain\Contracts\DiscoveryContributor`. The kernel names no
 * module's artifact and guesses no path: a module that serves an artifact an
 * agent can fetch owns the entry for it, and a tree that serves none answers
 * with an empty array rather than an invented one. Every entry needs
 * `identifier`, `displayName`, `type` and exactly one of `url` or `data`; the
 * three that can only be built from the request (the `urn:air:` publisher
 * segment, the absolute URL and the document shape) are this action's half.
 */
#[Route(path: self::ARD_PATH, name: 'ard-manifest')]
#[Route(path: self::AI_CATALOG_PATH, name: 'ai-catalog')]
#[Route(path: self::FALLBACK_PATH, name: 'ard-manifest-fallback')]
final readonly class DiscoveryManifestAction
{
    public const string ARD_PATH = '/.well-known/ard.json';

    public const string AI_CATALOG_PATH = '/.well-known/ai-catalog.json';

    /**
     * The same manifest under a name no leading-dot rule can match.
     */
    public const string FALLBACK_PATH = '/ard.json';

    public function __construct(private ?DiscoveryEntryRegistry $entries = null)
    {
    }

    public function handle(Request $request): Response
    {
        $manifest = [
            'specVersion' => DiscoverySpec::AiCatalog->value,
            'host' => [
                'displayName' => ShellContextProviderRegistry::siteName()
                    ?? FrontendLayout::DEFAULT_SITE_NAME,
            ],
            'entries' => $this->entries($request),
        ];

        $content = json_encode(
            $manifest,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        $response = new Response($content . "\n");
        $response->setHeader(
            'Content-Type',
            self::AI_CATALOG_PATH === $request->getPathInfo()
                ? 'application/ai-catalog+json; charset=utf-8'
                : 'application/json; charset=utf-8',
        );
        $response->setHeader('Cache-Control', 'public, max-age=3600');

        return $response;
    }

    /**
     * The contributed entries as ARD terms.
     *
     * The publisher segment is the request's host without its port, because a
     * URN segment may not carry one and a registry that verifies the publisher
     * checks it against the domain that served the document. The URL is
     * absolute for the same reason: an entry is read outside the page that
     * linked it.
     *
     * @return list<array<string, string|list<string>>>
     */
    private function entries(Request $request): array
    {
        $base = $request->absoluteUrl('');
        $publisher = strtolower((string) parse_url($base, PHP_URL_HOST));

        if ('' === $publisher) {
            $publisher = 'localhost';
        }

        $entries = [];

        foreach (($this->entries ?? DiscoveryEntryRegistry::fromModules())->entries() as $entry) {
            $terms = [
                'identifier' => 'urn:air:' . $publisher . ':' . $entry->name,
                'displayName' => $entry->displayName,
                'type' => $entry->type,
                'url' => $base . $entry->path,
            ];

            if ('' !== $entry->description) {
                $terms['description'] = $entry->description;
            }

            if ([] !== $entry->queries) {
                $terms['representativeQueries'] = $entry->queries;
            }

            $entries[] = $terms;
        }

        return $entries;
    }
}
