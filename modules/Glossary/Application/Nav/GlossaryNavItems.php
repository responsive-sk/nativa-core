<?php

declare(strict_types = 1);

namespace Modules\Glossary\Application\Nav;

use Modules\Core\Domain\Permissions;

/**
 * The glossary's entry in the admin nav.
 *
 * A term is content, so the item sits behind `content.manage` beside the
 * blog's categories: whoever may write an article may define the words it
 * uses.
 */
#[\Modules\Cardboard\Infrastructure\Attributes\AsCardboardNavItem(label: 'Glossary', href: '/mark/glossary', permission: Permissions::CONTENT, order: 74, icon: 'file-text')]
final class GlossaryNavItems
{
}
