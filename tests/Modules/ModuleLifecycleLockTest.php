<?php

declare(strict_types = 1);

namespace Tests\Modules;

use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Tooling\ModuleInstaller;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\PreservesCache;

/**
 * The lifecycle lock: one writer at a time, and no deadlock when the writer is
 * the process itself.
 *
 * A pre-held `flock` on the lock file is the other process. `flock` locks belong
 * to the open file description, so the test's handle and the installer's second
 * handle conflict exactly as two processes would; the re-entrant path is proved
 * separately, from inside `withLock()`.
 */
final class ModuleLifecycleLockTest extends TestCase
{
    use PreservesCache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->captureCache();

        self::cleanup();
        self::writeModule('TempLocked');
    }

    protected function tearDown(): void
    {
        self::cleanup();

        $this->restoreCache();

        parent::tearDown();
    }

    #[Test]
    public function aSecondLifecycleOperationIsRefused(): void
    {
        $module = 'TempLocked';
        $handle = self::holdLock();

        try {
            ModuleInstaller::fromAppPaths()->add($module);
            $this->fail('A held lifecycle lock must refuse the install.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Another module operation is running (lock:', $e->getMessage());
            $this->assertStringContainsString('module-lifecycle.lock', $e->getMessage());
        } finally {
            self::releaseLock($handle);
        }

        $this->assertDirectoryDoesNotExist(APP_BASE_PATH . '/src/Modules/' . $module);
        $this->assertSame([], glob(APP_BASE_PATH . '/src/Modules/.install-' . $module . '-*') ?: []);
    }

    #[Test]
    public function aNestedOperationRunsInsideTheHeldLock(): void
    {
        $module = 'TempLocked';

        $result = ModuleInstaller::withLock(
            static fn (): array => ModuleInstaller::fromAppPaths()->add($module),
        );

        $this->assertGreaterThan(0, $result['copied']);
        $this->assertDirectoryExists(APP_BASE_PATH . '/src/Modules/' . $module);
    }

    #[Test]
    public function theLockIsReleasedAfterAFailedOperation(): void
    {
        $module = 'TempLocked';
        self::writeModule($module, broken: true);

        try {
            ModuleInstaller::fromAppPaths()->add($module);
            $this->fail('The broken fixture must fail the install.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('nothing was installed', $e->getMessage());
        }

        self::deleteCatalogue($module);
        self::writeModule($module);

        $result = ModuleInstaller::fromAppPaths()->add($module);

        $this->assertGreaterThan(0, $result['copied'], 'A failed operation must release the lock for the next writer.');
    }

    /**
     * @return resource
     */
    private static function holdLock()
    {
        $path = AppPaths::instance()->storage('cache/module-lifecycle.lock');

        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0o775, true) && !is_dir(dirname($path))) {
            throw new RuntimeException('Cannot create the lock directory: ' . dirname($path));
        }

        $handle = fopen($path, 'c');

        if (false === $handle) {
            throw new RuntimeException('Cannot open the lock file: ' . $path);
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new RuntimeException('Could not hold the lock in the test: ' . $path);
        }

        return $handle;
    }

    /**
     * @param resource $handle
     */
    private static function releaseLock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    private static function writeModule(string $module, bool $broken = false): void
    {
        $root = APP_BASE_PATH . '/modules/' . $module;
        $dir = $root . '/src';

        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create the fixture directory: ' . $dir);
        }

        file_put_contents(
            $root . '/module.json',
            json_encode([
                'name'        => $module,
                'version'     => '0.0.1',
                'description' => 'Lifecycle-lock test fixture (removed by the test).',
                'routes'      => [],
                'scripts'     => [],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
        );

        file_put_contents(
            $dir . '/' . $module . '.php',
            "<?php\n\ndeclare(strict_types = 1);\n\nnamespace Modules\\" . $module . ";\n\nfinal class " . $module . "\n{\n}\n",
        );

        if (!$broken) {
            return;
        }

        $link = $dir . '/broken.php';

        if (is_link($link) || is_file($link)) {
            @unlink($link);
        }

        if (false === @symlink('../missing/Target.php', $link)) {
            self::markTestSkipped('This platform cannot create symlinks; the copy-failure fixture needs one.');
        }
    }

    private static function deleteCatalogue(string $module): void
    {
        $dir = APP_BASE_PATH . '/modules/' . $module;

        if (is_dir($dir)) {
            ModuleInstaller::deleteTree($dir);
        }
    }

    private static function cleanup(): void
    {
        $module = 'TempLocked';

        try {
            ModuleInstaller::fromAppPaths()->remove($module, true);
        } catch (RuntimeException $e) {
            if (!str_contains($e->getMessage(), 'is not installed')) {
                throw $e;
            }
        }

        foreach (['install', 'trash'] as $kind) {
            foreach (glob(APP_BASE_PATH . '/src/Modules/.' . $kind . '-' . $module . '-*') ?: [] as $path) {
                if (is_dir($path)) {
                    ModuleInstaller::deleteTree($path);
                }
            }
        }

        self::deleteCatalogue($module);
    }
}
