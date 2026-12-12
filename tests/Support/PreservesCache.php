<?php

declare(strict_types = 1);

namespace Tests\Support;

use Modules\Core\Application\Services\DiscoveryCache;
use Modules\Core\Infrastructure\Bootstrap\Bootstrapper;

/**
 * PreservesCache — a test that installs or removes a module keeps the cache.
 *
 * `ModuleInstaller::add()` and `remove()` invalidate the discovery cache and
 * the first-request migration marker on the REAL tree, and the module
 * lifecycle also flushes the page cache. The operator-state guard snapshots
 * `storage/cache` before the run, so a workstation that served a request
 * before `composer test` would end the run with those files deleted. Capture
 * in `setUp()`, restore in `tearDown()`: the class under test deletes them
 * inside the test, which is what it asserts, and the run leaves the install
 * as it found it.
 *
 * The paths live here once, not in each test: the entries an install touches
 * are one fact.
 */
trait PreservesCache
{
    private ?CacheState $cacheState = null;

    protected function captureCache(): void
    {
        $this->cacheState = new CacheState(
            APP_BASE_PATH . '/storage/cache',
            // The lifecycle lock is a runtime file like the caches beside it:
            // the first operation creates it and the OS releases the claim on
            // exit, so a run must not leave it behind as new operator state.
            [DiscoveryCache::FILE, Bootstrapper::MARKER, 'pages', 'module-lifecycle.lock'],
        );
        $this->cacheState->capture();
    }

    protected function restoreCache(): void
    {
        $this->cacheState?->restore();
    }
}
