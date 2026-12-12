<?php

declare(strict_types = 1);

namespace Modules\Media\Application\Nav;

use Modules\Core\Domain\Permissions;

/**
 * Media's entries in the admin nav: the upload library editors work from,
 * and the named selections they embed in pages. The Library child shares the
 * group's href, the same pairing Blog's Articles child uses, so the group
 * button does not take the only link to /mark/media with it.
 */
#[\Modules\Cardboard\Infrastructure\Attributes\AsCardboardNavItem(label: 'Media', href: '/mark/media', permission: Permissions::CONTENT, order: 60, icon: 'image')]
#[\Modules\Cardboard\Infrastructure\Attributes\AsCardboardNavItem(label: 'Library', href: '/mark/media', permission: Permissions::CONTENT, order: 61, icon: 'image', parent: 'Media')]
#[\Modules\Cardboard\Infrastructure\Attributes\AsCardboardNavItem(label: 'Galleries', href: '/mark/media/galleries', permission: Permissions::CONTENT, order: 62, icon: 'image', parent: 'Media')]
final class MediaNavItems
{
}
