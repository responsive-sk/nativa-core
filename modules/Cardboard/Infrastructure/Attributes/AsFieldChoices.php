<?php

declare(strict_types = 1);

namespace Modules\Cardboard\Infrastructure\Attributes;

use Attribute;
use Modules\Core\Domain\Contracts\ContributorAttribute;

/**
 * AsFieldChoices — mark a class the field-picker registry should discover.
 *
 * Higher priority sorts first, so one field has one deterministic answer when
 * two sources claim it.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AsFieldChoices implements ContributorAttribute
{
    public function __construct(public int $priority = 0)
    {
    }
}
