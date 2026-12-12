<?php

declare(strict_types = 1);

namespace Modules\Blog\Application\Services;

use Modules\Core\Domain\Contracts\DiscoveryContributor;
use Modules\Core\Domain\DiscoveryEntry;
use Modules\Core\Infrastructure\Attributes\AsDiscoveryContributor;

/**
 * BlogDiscoveryContributor — the blog's entry for `/.well-known/ard.json`.
 *
 * The Atom feed is the blog's machine-readable surface: one request returns
 * every published article, newest first, with the same publication rule the
 * index renders. The path is the feed route `BlogFeedAction` publishes, and a
 * draft is absent from the feed by that action's own rule, so the entry
 * advertises nothing the module would not serve.
 */
#[AsDiscoveryContributor(priority: 0)]
final readonly class BlogDiscoveryContributor implements DiscoveryContributor
{
    /**
     * @return list<DiscoveryEntry>
     */
    public function entries(): array
    {
        return [
            new DiscoveryEntry(
                name: 'blog-feed',
                displayName: 'Article feed (Atom 1.0)',
                type: 'application/atom+xml',
                path: '/blog/feed.atom',
                description: 'The published articles as an Atom feed, newest first.',
                queries: [
                    'latest articles',
                    'recent posts',
                    'what has been published recently',
                ],
            ),
        ];
    }
}
