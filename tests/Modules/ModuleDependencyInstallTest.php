<?php

declare(strict_types = 1);

namespace Tests\Modules;

use Modules\Core\Application\Services\DiscoveryCache;
use Modules\Tooling\ModuleInstaller;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\PreservesCache;

/**
 * The contract behind “Install with dependencies”: the plan is complete before
 * the first copy, dependencies land before the module that imports them, and a
 * cycle or an unknown dependency leaves the tree untouched.
 */
final class ModuleDependencyInstallTest extends TestCase
{
    use PreservesCache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->captureCache();
    }

    protected function tearDown(): void
    {
        $this->restoreCache();

        parent::tearDown();
    }

    #[Test]
    public function installsDependenciesBeforeTheRequestedModule(): void
    {
        $root = 'TempRoot';
        $dependency = 'TempDep';

        self::cleanup($root, $dependency);

        try {
            self::writeModule(
                $dependency,
                "namespace Modules\\TempDep;\n\nfinal class TempDep\n{\n}",
            );
            self::writeModule(
                $root,
                "namespace Modules\\TempRoot;\n\nuse Modules\\TempDep\\TempDep;\n\nfinal class TempRoot\n{\n    public function dependency(): string\n    {\n        return TempDep::class;\n    }\n}",
            );

            $result = ModuleInstaller::fromAppPaths()->addWithDependencies($root);

            $this->assertSame(
                [$dependency, $root],
                $result['installed'],
                'The dependency must be copied before the module that imports it.',
            );
            $this->assertGreaterThanOrEqual(2, $result['copied']);
            $this->assertDirectoryExists(APP_BASE_PATH . '/src/Modules/' . $dependency);
            $this->assertDirectoryExists(APP_BASE_PATH . '/src/Modules/' . $root);
        } finally {
            self::cleanup($root, $dependency);
        }
    }

    /**
     * The plan copies dependencies first, so a later failure has already
     * changed the tree. Everything this call installed is removed in reverse
     * order and the original error is the one the operator sees.
     *
     * The failing copy is the dangling symlink from the atomic-install
     * fixture: `copy()` opens a missing target and fails for any user, root
     * included, so the rollback is not proved by a permission a CI run may not
     * have.
     */
    #[Test]
    public function rollsBackInstalledDependenciesWhenALaterCopyFails(): void
    {
        $dependency = 'TempRollDep';
        $root = 'TempRollRoot';

        self::cleanup($root, $dependency);

        try {
            self::writeModule(
                $dependency,
                "namespace Modules\\TempRollDep;\n\nfinal class TempRollDep\n{\n}",
            );
            self::writeModule(
                $root,
                "namespace Modules\\TempRollRoot;\n\nuse Modules\\TempRollDep\\TempRollDep;\n\nfinal class TempRollRoot\n{\n    public function dependency(): string\n    {\n        return TempRollDep::class;\n    }\n}",
                broken: true,
            );

            try {
                ModuleInstaller::fromAppPaths()->addWithDependencies($root);
                $this->fail('A failing copy must roll the plan back.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('nothing was installed', $e->getMessage());
                $this->assertStringContainsString('broken.php', $e->getMessage());
            }

            $this->assertDirectoryDoesNotExist(APP_BASE_PATH . '/src/Modules/' . $dependency);
            $this->assertDirectoryDoesNotExist(APP_BASE_PATH . '/src/Modules/' . $root);
            $this->assertSame([], glob(APP_BASE_PATH . '/src/Modules/.install-TempRoll*-*') ?: []);
            $this->assertSame([], glob(APP_BASE_PATH . '/src/Modules/.trash-TempRoll*-*') ?: []);
            $this->assertFileDoesNotExist(
                APP_BASE_PATH . '/storage/cache/' . DiscoveryCache::FILE,
                'The plan invalidates the discovery cache once instead of leaving the pre-install cache in place.',
            );
        } finally {
            self::cleanup($root, $dependency);
        }
    }

    /**
     * A page rendered while the plan was mid-copy belongs to a module set
     * that the rollback removed, so the failed plan must flush the page cache
     * along with the discovery cache and the migration marker.
     */
    #[Test]
    public function aRolledBackPlanFlushesThePageCache(): void
    {
        $dependency = 'TempPageDep';
        $root = 'TempPageRoot';

        self::cleanup($root, $dependency);

        $pages = APP_BASE_PATH . '/storage/cache/pages';

        if (!is_dir($pages) && !mkdir($pages, 0o775, true) && !is_dir($pages)) {
            throw new RuntimeException('Cannot create the page-cache fixture: ' . $pages);
        }

        $page = $pages . '/TempRolledBackPlan.json';
        file_put_contents($page, "{}\n");

        try {
            self::writeModule(
                $dependency,
                "namespace Modules\\TempPageDep;\n\nfinal class TempPageDep\n{\n}",
            );
            self::writeModule(
                $root,
                "namespace Modules\\TempPageRoot;\n\nuse Modules\\TempPageDep\\TempPageDep;\n\nfinal class TempPageRoot\n{\n    public function dependency(): string\n    {\n        return TempPageDep::class;\n    }\n}",
                broken: true,
            );

            try {
                ModuleInstaller::fromAppPaths()->addWithDependencies($root);
                $this->fail('A failing copy must roll the plan back.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('nothing was installed', $e->getMessage());
            }

            $this->assertFileDoesNotExist($page, 'A rolled-back plan must flush the page cache it could have poisoned.');
        } finally {
            @unlink($page);
            self::cleanup($root, $dependency);
        }
    }

    #[Test]
    public function refusesACycleBeforeCopyingAnything(): void
    {
        $cycleA = 'TempCycleA';
        $cycleB = 'TempCycleB';

        self::cleanup($cycleA, $cycleB);

        try {
            self::writeModule(
                $cycleA,
                "namespace Modules\\TempCycleA;\n\nuse Modules\\TempCycleB\\TempCycleB;\n\nfinal class TempCycleA\n{\n    public function dependency(): string\n    {\n        return TempCycleB::class;\n    }\n}",
            );
            self::writeModule(
                $cycleB,
                "namespace Modules\\TempCycleB;\n\nuse Modules\\TempCycleA\\TempCycleA;\n\nfinal class TempCycleB\n{\n    public function dependency(): string\n    {\n        return TempCycleA::class;\n    }\n}",
            );

            try {
                ModuleInstaller::fromAppPaths()->addWithDependencies($cycleA);
                $this->fail('A dependency cycle should refuse the install.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('dependency cycle', $e->getMessage());
                $this->assertStringContainsString($cycleA, $e->getMessage());
                $this->assertStringContainsString($cycleB, $e->getMessage());
            }

            $this->assertDirectoryDoesNotExist(APP_BASE_PATH . '/src/Modules/' . $cycleA);
            $this->assertDirectoryDoesNotExist(APP_BASE_PATH . '/src/Modules/' . $cycleB);
        } finally {
            self::cleanup($cycleA, $cycleB);
        }
    }

    #[Test]
    public function refusesADependencyThatIsNotInTheCatalogue(): void
    {
        $needsNope = 'TempNeedsNope';

        self::cleanup($needsNope);

        try {
            self::writeModule(
                $needsNope,
                "namespace Modules\\TempNeedsNope;\n\nuse Modules\\Nope\\Nope;\n\nfinal class TempNeedsNope\n{\n    public function dependency(): string\n    {\n        return Nope::class;\n    }\n}",
            );

            try {
                ModuleInstaller::fromAppPaths()->addWithDependencies($needsNope);
                $this->fail('A non-catalogued dependency should refuse the install.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('missing dependencies: Nope', $e->getMessage());
            }

            $this->assertDirectoryDoesNotExist(APP_BASE_PATH . '/src/Modules/' . $needsNope);
        } finally {
            self::cleanup($needsNope);
        }
    }

    /**
     * A catalogue fixture with one PHP file, which is all the closure scanner
     * needs to read the `use Modules\<Name>\…` edge.
     */
    private static function writeModule(string $name, string $body, bool $broken = false): void
    {
        $dir = APP_BASE_PATH . '/modules/' . $name . '/src';

        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create fixture directory: ' . $dir);
        }

        $file = $dir . '/' . $name . '.php';
        $source = "<?php\n\ndeclare(strict_types = 1);\n\n" . $body . "\n";

        if (false === file_put_contents($file, $source)) {
            throw new RuntimeException('Cannot write fixture file: ' . $file);
        }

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

    /**
     * Remove installed slices and catalogue fixtures, always attempting both
     * sides even when one removal is already gone.
     */
    private static function cleanup(string ...$names): void
    {
        /** @var list<RuntimeException> $failures */
        $failures = [];

        foreach ($names as $name) {
            try {
                self::removeInstalled($name);
            } catch (RuntimeException $e) {
                $failures[] = $e;
            }

            try {
                self::deleteCatalogue($name);
            } catch (RuntimeException $e) {
                $failures[] = $e;
            }
        }

        if ([] !== $failures) {
            throw $failures[0];
        }
    }

    /**
     * @throws RuntimeException
     */
    private static function removeInstalled(string $name): void
    {
        try {
            ModuleInstaller::fromAppPaths()->remove($name, true);
        } catch (RuntimeException $e) {
            if (!str_contains($e->getMessage(), 'is not installed')) {
                throw $e;
            }
        }
    }

    /**
     * @throws RuntimeException
     */
    private static function deleteCatalogue(string $name): void
    {
        $dir = APP_BASE_PATH . '/modules/' . $name;

        if (is_dir($dir)) {
            ModuleInstaller::deleteTree($dir);
        }
    }
}
