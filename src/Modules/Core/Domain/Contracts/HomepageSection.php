<?php

declare(strict_types = 1);

namespace Modules\Core\Domain\Contracts;

use Modules\Core\Interfaces\HTTP\PageContext;

/**
 * HomepageSection — one named band of the landing, owned by a module.
 *
 * `HomepageSurface` answers `/` whole, so a module that wanted to fill the
 * opening band of the site's own landing had to take the page over or lose.
 * This port is the smaller answer: a section claims one name (`hero` is the
 * landing's), renders only that band, and returns null when it has nothing to
 * say. The surface that owns the page keeps its own band as the floor.
 *
 * The markup is the section's, escaping included; a section that returns a
 * string is trusted to have escaped it. Null and the empty string are the same
 * answer: the surface renders its own band.
 */
interface HomepageSection
{
    public function render(PageContext $context): ?string;
}
