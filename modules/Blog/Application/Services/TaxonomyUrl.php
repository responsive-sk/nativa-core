<?php

declare(strict_types = 1);

namespace Modules\Blog\Application\Services;

use Modules\Core\Domain\Slug;

/**
 * TaxonomyUrl — the one owner of a tag or category link.
 *
 * The route compares a path segment to `slugify(term)`, so the LINK has to be
 * the slug too. It used to be `rawurlencode(display value)` in some callers
 * and `urlencode(strtolower(...))` in others, which made every Slovak tag a
 * 404: `/blog/tags/architekt%C3%BAra` is not `/blog/tags/architektura`, and
 * `schema.org` folds to `schema-org`, not to the dotted display value.
 *
 * `modules/Themes/*` and `modules/Site` render the same cloud but may not
 * import Blog, so they build their segment through `Slug::segment()` — the
 * kernel half of this rule. The path shape (`/blog/tags/<slug>`) stays here,
 * beside the routes that answer it.
 */
final class TaxonomyUrl
{
    public static function tag(string $term): string
    {
        return '/blog/tags/' . Slug::segment($term);
    }

    public static function category(string $term): string
    {
        return '/blog/categories/' . Slug::segment($term);
    }

    /**
     * Does a requested path segment name this term? Both sides go through the
     * slug, so the URL decoded by the router (`architektúra` in a hand-typed
     * link) matches the article's `Architektúra` too.
     */
    public static function matches(string $requested, string $term): bool
    {
        return Slug::of($requested) === Slug::of($term);
    }
}
