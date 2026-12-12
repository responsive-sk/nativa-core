<?php

declare(strict_types = 1);

namespace Modules\Navigation\Domain;

/**
 * NavItem — the shared core of one navigation entry.
 *
 * It carries no render shape: the panel maps it to its array
 * form and the public side maps it to `ShellNavItem`. The
 * `parentId` is the flat input link; after the build the
 * nesting lives in `children` and `parentId` is kept so a
 * consumer can walk back up.
 */
final readonly class NavItem
{
    /**
     * @param list<NavItem> $children
     */
    public function __construct(
        public string $id,
        public string $label,
        public string $href,
        public ?string $parentId = null,
        public array $children = [],
        public bool $isCurrent = false,
        public bool $isExpanded = false,
    ) {
    }
}
