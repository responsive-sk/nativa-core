<?php

declare(strict_types = 1);

namespace Modules\Core\Infrastructure\Attributes;

use Attribute;
use Modules\Core\Domain\Contracts\ContributorAttribute;

/**
 * AsSitemapContributor — mark a class the sitemap registry should discover.
 *
 * Higher priority sorts first. The kernel's own home and locale entries are
 * always first and are not part of the vote.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AsSitemapContributor implements ContributorAttribute
{
    public function __construct(public int $priority = 0)
    {
    }
}
