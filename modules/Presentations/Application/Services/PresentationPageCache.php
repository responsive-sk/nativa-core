<?php

declare(strict_types = 1);

namespace Modules\Presentations\Application\Services;

use Modules\PageCache\Application\Services\CacheInvalidator;

/**
 * PresentationPageCache — the public pages a deck write makes stale.
 *
 * One list for every write that changes the deck set (create, edit, delete,
 * publish, slide add, move, delete, hero flag):
 *
 *  - `/` — the landing shows the hero band when a deck is flagged.
 *  - `/prezentacie` — the index lists the published decks and each deck
 *    lives under this prefix.
 *
 * The list is a constant rather than an argument for the reason Blog's cache
 * lists its pages: an action adding its own path would silently forget the
 * landing. `CacheInvalidator::flush()` is the wrong call, because a deck write
 * never makes an article page stale.
 */
final class PresentationPageCache
{
    /**
     * @return list<string>
     */
    public static function paths(): array
    {
        return ['/', '/prezentacie'];
    }

    public static function invalidate(): int
    {
        return CacheInvalidator::invalidate(...self::paths());
    }
}
