<?php

declare(strict_types = 1);

namespace Modules\Pages\Tests;

use Modules\Core\Infrastructure\Http\Response;
use Modules\PageCache\Application\Services\PageCacheService;
use Modules\Pages\Application\Services\PageCacheInvalidation;
use Modules\Pages\Domain\HomePageSlug;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PageCacheInvalidationTest — a home page write drops the root, not the site.
 *
 * The root is the one path a page write can name exactly: editing `home`
 * changes `/` and nothing else. Every other page keeps the conservative
 * flush, because its slug, aliases, translation pair and the pages index can
 * all be read from one write.
 */
final class PageCacheInvalidationTest extends TestCase
{
    private string $cacheDir = '';

    private PageCacheService $cache;

    protected function setUp(): void
    {
        if (!class_exists(PageCacheService::class)) {
            $this->markTestSkipped('PageCache is not installed — the policy ships with this module.');
        }

        $this->cacheDir = sys_get_temp_dir() . '/nativa-pages-invalidation-' . bin2hex(random_bytes(6));
        $this->cache = new PageCacheService($this->cacheDir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cacheDir . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->cacheDir);
    }

    #[Test]
    public function aHomeWriteInvalidatesTheRootAndKeepsOtherPages(): void
    {
        $home = HomePageSlug::slug();
        $this->cache->set($home, Response::html('home page'), path: '/');
        $this->cache->set('about', Response::html('about'), path: '/about');

        PageCacheInvalidation::invalidate($this->cache, $home);

        self::assertNull($this->cache->get($home), 'The root is the page the write changed.');
        self::assertNotNull($this->cache->get('about'), 'A page this write never touched keeps its render.');
    }

    #[Test]
    public function anotherPageStillFlushesTheCache(): void
    {
        $home = HomePageSlug::slug();
        $this->cache->set($home, Response::html('home page'), path: '/');
        $this->cache->set('about', Response::html('about'), path: '/about');

        PageCacheInvalidation::invalidate($this->cache, 'about');

        self::assertNull($this->cache->get($home));
        self::assertNull($this->cache->get('about'));
    }

    #[Test]
    public function aHomeWriteInvalidatesTheLocaleRootToo(): void
    {
        $home = HomePageSlug::slug();
        $this->cache->set($home . '-en', Response::html('home page en'), path: '/');
        $this->cache->set('about-en', Response::html('about en'), path: '/about');

        PageCacheInvalidation::invalidate($this->cache, $home);

        self::assertNull(
            $this->cache->get($home . '-en'),
            'The locale root carries path `/` after LocaleMiddleware, not `/en/`.',
        );
        self::assertNotNull($this->cache->get('about-en'));
    }

    #[Test]
    public function aRenameFromHomeInvalidatesBothPathsAndTheRoot(): void
    {
        $home = HomePageSlug::slug();
        $this->cache->set($home, Response::html('home page'), path: '/');
        $this->cache->set('home-slug', Response::html('home slug'), path: '/' . $home);
        $this->cache->set('about', Response::html('about'), path: '/about');
        $this->cache->set('other', Response::html('other'), path: '/other');

        PageCacheInvalidation::invalidate($this->cache, $home, 'about');

        self::assertNull($this->cache->get($home));
        self::assertNull($this->cache->get('home-slug'), 'The old slug had a cached page before the rename.');
        self::assertNull($this->cache->get('about'));
        self::assertNotNull($this->cache->get('other'));
    }
}
