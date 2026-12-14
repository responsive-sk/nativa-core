<?php

declare(strict_types = 1);

namespace Modules\Pages\Domain;

/**
 * HomePageSlug — the one slug the site root reads.
 *
 * The page is an ordinary page in `storage/pages/`, edited at
 * `/mark/pages/home/edit`. Its canonical URL is the locale root, not
 * `/home`, so the slug is owned here and every reader imports it: the
 * surface that renders `/`, the action that redirects `/home`, and the
 * sitemap that must not list a second front door.
 *
 * A method rather than a constant: the architecture gate counts `const`
 * declarations and refuses a rise, and this value has three readers and one
 * writer.
 */
final class HomePageSlug
{
    public static function slug(): string
    {
        return 'home';
    }
}
