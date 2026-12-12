<?php

declare(strict_types = 1);

namespace Modules\Presentations\Application\Nav;

use Modules\Cardboard\Infrastructure\Attributes\AsCardboardNavItem;
use Modules\Core\Domain\Permissions;

/**
 * Presentations' entry in the panel nav, beside Blog's.
 *
 * The permission is the one `MarkRoutePolicy` already assigns to
 * `/mark/presentations`, so the entry can never offer a link the panel
 * refuses.
 */
#[AsCardboardNavItem(
    label: 'Presentations',
    href: '/mark/presentations',
    permission: Permissions::CONTENT,
    order: 74,
    icon: 'file-text',
)]
final class PresentationsNavItems
{
}
