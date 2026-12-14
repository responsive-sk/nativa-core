<?php

declare(strict_types = 1);

namespace Modules\Pages\Application\Services;

use Modules\PageCache\Application\Services\PageCacheService;
use Modules\Pages\Domain\HomePageSlug;

/**
 * PageCacheInvalidation — what a page write drops from the page cache.
 *
 * A home page write changes the root, so it invalidates `/` and the page's
 * own path and leaves every other cached page in place. Any other page still
 * flushes: its slug, aliases, translation pair and the pages index can all be
 * read from one write, and a guessed subset would be a stale page. The root
 * is the one path a write can name exactly.
 */
final class PageCacheInvalidation
{
    public static function afterWrite(string ...$slugs): int
    {
        return self::invalidate(
            new PageCacheService(APP_BASE_PATH . '/' . PageCacheService::DEFAULT_DIR),
            ...$slugs,
        );
    }

    public static function invalidate(PageCacheService $cache, string ...$slugs): int
    {
        $paths = [];
        $home = false;

        foreach ($slugs as $slug) {
            if ('' === $slug) {
                continue;
            }

            $paths[] = '/' . $slug;

            if (HomePageSlug::slug() === $slug) {
                $home = true;
            }
        }

        if (!$home) {
            return $cache->flush();
        }

        $paths[] = '/';

        return $cache->invalidatePaths(...$paths);
    }
}
