<?php

declare(strict_types = 1);

namespace Modules\Core\Infrastructure\Attributes;

use Attribute;
use Modules\Core\Domain\Contracts\ContributorAttribute;

/**
 * AsDiscoveryContributor — mark a class the agent manifest should discover.
 *
 * Higher priority sorts first. The scan finds the marker by file name and by
 * this attribute, so a module adds entries to `/.well-known/ard.json` without
 * the kernel naming its class or its paths.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AsDiscoveryContributor implements ContributorAttribute
{
    public function __construct(public int $priority = 0)
    {
    }
}
