<?php

declare(strict_types = 1);

namespace Modules\Core\Infrastructure\Attributes;

use Attribute;

/**
 * Marks a class as a named homepage section the landing may render.
 *
 * `name` is the band the section answers. The landing owns `hero`, and the
 * registry's `hero()` is the one place that name is spelled; a module claims
 * it here. One section answers one name.
 *
 * `priority` sorts the claim: lower first, ties by class name, so two modules
 * that pick the same number still answer the same on every filesystem.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AsHomepageSection
{
    public function __construct(
        public string $name,
        public int $priority = 0,
    ) {
    }
}
