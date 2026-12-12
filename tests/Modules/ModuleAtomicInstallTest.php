<?php

declare(strict_types = 1);

namespace Tests\Modules;

use Modules\Tooling\ModuleCatalog;
use Modules\Tooling\ModuleInstaller;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\PreservesCache;

/**
 * One visible slice state: a module either exists as a complete copy or it does
 * not exist.
 *
 * The copy failure is produced by a dangling symlink inside the catalogue
 * fixture. `copyTree()` yields the link as an ordinary file entry (the iterator
 * does not follow symlinks), `copy()` opens the missing target and fails with
 * ENOENT for any user — including root — so the fixture does not depend on
 * permissions. A test that can be defeated by running as root is not a test of
 * the failure path.
 */
final class ModuleAtomicInstallTest extends TestCase
{
    use PreservesCache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->captureCache();

        self::cleanup('TempBroken', 'TempWhole');
    }

    protected function tearDown(): void
    {
        self::cleanup('TempBroken', 'TempWhole');

        $this->restoreCache();

        parent::tearDown();
    }

    #[Test]
    public function aFailedCopyLeavesNoInstalledSlice(): void
    {
        $module = 'TempBroken';

        self::writeModule($module, broken: true);

        try {
            ModuleInstaller::fromAppPaths()->add($module);
            $this->fail('A catalogue slice with a dangling symlink must not install.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString(
                "Cannot install '" . $module . "': the copy failed and nothing was installed:",
                $e->getMessage(),
            );
            $this->assertStringContainsString('broken.php', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist(APP_BASE_PATH . '/src/Modules/' . $module);
        $this->assertSame([], self::stagingAndTrash($module));
        $this->assertNotContains($module, ModuleCatalog::fromAppPaths()->installed());
    }

    #[Test]
    public function aSuccessfulInstallLeavesNoStagingDirectory(): void
    {
        $module = 'TempWhole';

        self::writeModule($module);

        $result = ModuleInstaller::fromAppPaths()->add($module);

        $this->assertGreaterThan(0, $result['copied']);
        $this->assertDirectoryExists(APP_BASE_PATH . '/src/Modules/' . $module);
        $this->assertSame([], self::stagingAndTrash($module));
    }

    #[Test]
    public function stagingAndTrashAreNotModules(): void
    {
        $catalog = ModuleCatalog::fromAppPaths();
        $installedRoot = APP_BASE_PATH . '/src/Modules';
        $catalogueRoot = APP_BASE_PATH . '/modules';

        $siblings = ['.install-TempGhost-ab12cd34', '.trash-TempGhost-ab12cd34'];

        foreach ($siblings as $sibling) {
            foreach ([$installedRoot, $catalogueRoot] as $root) {
                $path = $root . '/' . $sibling;

                if (!is_dir($path) && !mkdir($path, 0o775, true) && !is_dir($path)) {
                    throw new RuntimeException('Cannot create the sibling fixture: ' . $path);
                }

                file_put_contents($path . '/module.json', "{}\n");
            }
        }

        try {
            $installed = $catalog->installed();
            $catalogued = $catalog->catalogued();

            $this->assertNotContains('.install-TempGhost-ab12cd34', $installed);
            $this->assertNotContains('.trash-TempGhost-ab12cd34', $installed);
            $this->assertNotContains('.install-TempGhost-ab12cd34', $catalogued);
            $this->assertNotContains('.trash-TempGhost-ab12cd34', $catalogued);

            $this->assertSame([], array_values(array_filter(
                [...$installed, ...$catalogued],
                static fn (string $name): bool => !ModuleCatalog::isValidName($name),
            )));
        } finally {
            foreach ($siblings as $sibling) {
                foreach ([$installedRoot, $catalogueRoot] as $root) {
                    $path = $root . '/' . $sibling;

                    if (is_dir($path)) {
                        ModuleInstaller::deleteTree($path);
                    }
                }
            }
        }
    }

    /**
     * @return list<string> absolute paths of staging/trash siblings for a name
     */
    private static function stagingAndTrash(string $name): array
    {
        $paths = [];

        foreach ([
            APP_BASE_PATH . '/src/Modules/.install-' . $name . '-*',
            APP_BASE_PATH . '/src/Modules/.trash-' . $name . '-*',
        ] as $pattern) {
            foreach (glob($pattern) ?: [] as $path) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * A catalogue fixture with the shape the scanner and the copier read: a
     * root `module.json` and one PHP file. The broken variant adds a symlink to
     * a target that does not exist.
     */
    private static function writeModule(string $name, bool $broken = false): void
    {
        $root = APP_BASE_PATH . '/modules/' . $name;
        $dir = $root . '/src';

        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create the fixture directory: ' . $dir);
        }

        file_put_contents(
            $root . '/module.json',
            json_encode([
                'name'        => $name,
                'version'     => '0.0.1',
                'description' => 'Atomic-install test fixture (removed by the test).',
                'routes'      => [],
                'scripts'     => [],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
        );

        file_put_contents(
            $dir . '/' . $name . '.php',
            "<?php\n\ndeclare(strict_types = 1);\n\nnamespace Modules\\" . $name . ";\n\nfinal class " . $name . "\n{\n}\n",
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

    private static function cleanup(string ...$names): void
    {
        foreach ($names as $name) {
            try {
                ModuleInstaller::fromAppPaths()->remove($name, true);
            } catch (RuntimeException $e) {
                if (!str_contains($e->getMessage(), 'is not installed')) {
                    throw $e;
                }
            }

            foreach (self::stagingAndTrash($name) as $path) {
                if (is_dir($path)) {
                    ModuleInstaller::deleteTree($path);
                }
            }

            $dir = APP_BASE_PATH . '/modules/' . $name;

            if (is_dir($dir)) {
                ModuleInstaller::deleteTree($dir);
            }
        }
    }
}
