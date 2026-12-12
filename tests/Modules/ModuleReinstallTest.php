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
 * Reinstall is one operation: the drifted slice is replaced by its catalogue
 * copy, and a failed swap puts the previous slice back.
 *
 * The failure fixture is the dangling symlink from ModuleAtomicInstallTest,
 * added to the catalogue after the good slice was installed, so the copy fails
 * deterministically for any user.
 */
final class ModuleReinstallTest extends TestCase
{
    use PreservesCache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->captureCache();

        self::cleanup('TempDrift', 'TempImportBase', 'TempImportHolder', 'TempCrash', 'TempCrashSweep', 'TempTheme');
    }

    protected function tearDown(): void
    {
        self::cleanup('TempDrift', 'TempImportBase', 'TempImportHolder', 'TempCrash', 'TempCrashSweep', 'TempTheme');

        $this->restoreCache();

        parent::tearDown();
    }

    #[Test]
    public function reinstallRestoresADriftedSlice(): void
    {
        $module = 'TempDrift';

        self::writeModule($module);
        ModuleInstaller::fromAppPaths()->add($module);

        $installed = APP_BASE_PATH . '/src/Modules/' . $module . '/src/' . $module . '.php';
        file_put_contents($installed, "<?php\n\n// operator edit that must not survive a reinstall\n");

        $catalog = ModuleCatalog::fromAppPaths();
        $this->assertSame('drifted', $catalog->drift($module)['status']);

        $result = ModuleInstaller::fromAppPaths()->reinstall($module);

        $this->assertGreaterThan(0, $result['copied']);
        $this->assertSame('identical', $catalog->drift($module)['status']);
        $this->assertSame([], $result['leftovers']);
    }

    #[Test]
    public function reinstallRestoresThePreviousSlice(): void
    {
        $module = 'TempDrift';

        self::writeModule($module);
        ModuleInstaller::fromAppPaths()->add($module);

        $installed = APP_BASE_PATH . '/src/Modules/' . $module . '/src/' . $module . '.php';
        $good = (string) file_get_contents($installed);

        self::writeModule($module, broken: true);

        try {
            ModuleInstaller::fromAppPaths()->reinstall($module);
            $this->fail('A catalogue copy with a dangling symlink must not replace the slice.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("Cannot reinstall '" . $module . "': the previous slice was restored:", $e->getMessage());
            $this->assertStringContainsString('broken.php', $e->getMessage());
        }

        $this->assertDirectoryExists(APP_BASE_PATH . '/src/Modules/' . $module);
        $this->assertSame($good, (string) file_get_contents($installed), 'The previous slice must be untouched.');
        $this->assertSame([], glob(APP_BASE_PATH . '/src/Modules/.install-' . $module . '-*') ?: []);
        $this->assertSame([], glob(APP_BASE_PATH . '/src/Modules/.trash-' . $module . '-*') ?: []);
    }

    #[Test]
    public function reinstallRefusesAModuleThatIsNotInstalled(): void
    {
        $module = 'TempDrift';

        self::writeModule($module);

        try {
            ModuleInstaller::fromAppPaths()->reinstall($module);
            $this->fail('A module that is not installed cannot be reinstalled.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('is not installed', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist(APP_BASE_PATH . '/src/Modules/' . $module);
    }

    #[Test]
    public function reinstallIgnoresImporters(): void
    {
        $base = 'TempImportBase';
        $holder = 'TempImportHolder';

        self::writeModule($base);
        self::writeModule($holder, imports: $base);

        $installer = ModuleInstaller::fromAppPaths();
        $installer->addWithDependencies($holder);

        $this->assertDirectoryExists(APP_BASE_PATH . '/src/Modules/' . $holder);

        $result = $installer->reinstall($base);

        $this->assertGreaterThan(0, $result['copied']);
        $this->assertDirectoryExists(APP_BASE_PATH . '/src/Modules/' . $holder);
        $this->assertFileExists(APP_BASE_PATH . '/src/Modules/' . $holder . '/src/' . $holder . '.php');
    }

    /**
     * A crash between the two renames leaves the module absent and its only
     * copy under the `.reinstall-` backup name. The next locked operation must
     * put it back, not sweep it away like an ordinary trash leftover.
     */
    #[Test]
    public function aStrandedReinstallBackupIsRestoredByTheNextOperation(): void
    {
        $module = 'TempCrash';
        $sweeper = 'TempCrashSweep';

        self::writeModule($module);
        self::writeModule($sweeper);

        $installer = ModuleInstaller::fromAppPaths();
        $installer->add($module);

        $root = APP_BASE_PATH . '/src/Modules';
        $backup = $root . '/.reinstall-' . $module . '-' . bin2hex(random_bytes(6));

        if (!rename($root . '/' . $module, $backup)) {
            throw new RuntimeException('Cannot stage the crash fixture: ' . $backup);
        }

        $this->assertDirectoryDoesNotExist($root . '/' . $module);

        $installer->add($sweeper);

        $this->assertDirectoryExists($root . '/' . $module, 'The backup is the only copy and must be restored.');
        $this->assertFileExists($root . '/' . $module . '/src/' . $module . '.php');
        $this->assertDirectoryDoesNotExist($backup, 'A restored backup must not stay behind.');
    }

    /**
     * The same sibling after a completed swap is an ordinary leftover: the
     * target is present, so the backup is deleted rather than restored over it.
     */
    #[Test]
    public function aReinstallBackupBesideAnInstalledSliceIsSwept(): void
    {
        $module = 'TempCrash';
        $sweeper = 'TempCrashSweep';

        self::writeModule($module);
        self::writeModule($sweeper);

        $installer = ModuleInstaller::fromAppPaths();
        $installer->add($module);

        $root = APP_BASE_PATH . '/src/Modules';
        $backup = $root . '/.reinstall-' . $module . '-' . bin2hex(random_bytes(6));

        ModuleInstaller::copyTree($root . '/' . $module, $backup);

        $installer->add($sweeper);

        $this->assertDirectoryExists($root . '/' . $module);
        $this->assertDirectoryDoesNotExist($backup);
    }

    /**
     * A completed reinstall must not leave a `.reinstall-` sibling behind,
     * even when the backup cannot be deleted: `sweep()` restores that name
     * when the target is missing, which would resurrect the module after an
     * operator later removes it. The failed delete is made with a `locked/`
     * directory the same way the removal test makes one.
     */
    #[Test]
    public function aCompletedReinstallSettlesItsBackupEvenWhenDeletionFails(): void
    {
        if (function_exists('posix_geteuid') && 0 === posix_geteuid()) {
            self::markTestSkipped('Running as root: mode 0500 does not block unlink.');
        }

        $module = 'TempDrift';

        self::writeModule($module);
        ModuleInstaller::fromAppPaths()->add($module);

        $locked = APP_BASE_PATH . '/src/Modules/' . $module . '/locked';

        if (!mkdir($locked, 0o700) && !is_dir($locked)) {
            throw new RuntimeException('Cannot create the locked fixture: ' . $locked);
        }

        file_put_contents($locked . '/kept.txt', "kept\n");
        chmod($locked, 0o500);

        try {
            $result = ModuleInstaller::fromAppPaths()->reinstall($module);
            $leftovers = implode("\n", $result['leftovers']);

            $this->assertStringContainsString('.trash-', $leftovers, 'The backup must settle under the trash name.');
            $this->assertStringContainsString('could not be deleted', $leftovers);
            $this->assertSame(
                [],
                glob(APP_BASE_PATH . '/src/Modules/.reinstall-' . $module . '-*') ?: [],
                'A completed reinstall must never leave a restorable backup behind.',
            );
        } finally {
            foreach (glob(APP_BASE_PATH . '/src/Modules/.trash-' . $module . '-*') ?: [] as $path) {
                if (is_dir($path . '/locked')) {
                    chmod($path . '/locked', 0o755);
                }

                ModuleInstaller::deleteTree($path);
            }
        }
    }

    #[Test]
    public function reinstallKeepsAGroupedSliceInItsGroup(): void
    {
        $module = 'TempTheme';

        self::writeThemeModule($module);

        $installer = ModuleInstaller::fromAppPaths();
        $installer->add($module);

        $grouped = APP_BASE_PATH . '/src/Modules/Themes/' . $module;
        $flat = APP_BASE_PATH . '/src/Modules/' . $module;

        $this->assertDirectoryExists($grouped);
        $this->assertDirectoryDoesNotExist($flat);

        file_put_contents($grouped . '/src/' . $module . '.php', "<?php\n\n// operator edit\n");

        $result = $installer->reinstall($module);

        $this->assertGreaterThan(0, $result['copied']);
        $this->assertDirectoryExists($grouped);
        $this->assertDirectoryDoesNotExist($flat);
        $this->assertSame('identical', ModuleCatalog::fromAppPaths()->drift($module)['status']);
    }

    /**
     * A slice installed before its module was filed into a group still sits
     * flat. The catalogue's shape now says otherwise, so the flat copy answers
     * `Modules\<Name>` while the source declares `Modules\Themes\<Name>`.
     * Every lifecycle command must see that slice, and reinstall must move it
     * instead of refreshing the wrong shape in place.
     */
    #[Test]
    public function reinstallRelocatesASliceInstalledFlatBeforeTheGroupExisted(): void
    {
        $module = 'TempTheme';

        self::writeModule($module);
        ModuleInstaller::fromAppPaths()->add($module);

        $flat = APP_BASE_PATH . '/src/Modules/' . $module;
        $grouped = APP_BASE_PATH . '/src/Modules/Themes/' . $module;

        $this->assertDirectoryExists($flat);

        // The catalogue moves the module into the group; the installed tree
        // keeps the shape it was installed with.
        ModuleInstaller::deleteTree(APP_BASE_PATH . '/modules/' . $module);
        self::writeThemeModule($module);

        $catalog = ModuleCatalog::fromAppPaths();

        $this->assertTrue($catalog->isInstalled($module), 'The flat slice is still the installed one.');
        $this->assertSame(
            'drifted',
            $catalog->drift($module)['status'],
            'A slice in the shape the catalogue abandoned must not read as identical.',
        );

        try {
            ModuleInstaller::fromAppPaths()->add($module);
            $this->fail('An installed slice must not be copied a second time.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('already installed', $e->getMessage());
        }

        $result = ModuleInstaller::fromAppPaths()->reinstall($module);

        $this->assertGreaterThan(0, $result['copied']);
        $this->assertDirectoryDoesNotExist($flat);
        $this->assertDirectoryExists($grouped);
        $this->assertSame('identical', $catalog->drift($module)['status']);
    }

    /**
     * Both shapes can be present when something copied the module again after
     * the catalogue refiled it into a group. The flat copy still answers
     * `Modules\<Name>`, so a refresh must not leave it behind as a stale
     * second copy.
     */
    #[Test]
    public function reinstallRemovesAStrayCopyInTheOtherShape(): void
    {
        $module = 'TempTheme';

        self::writeThemeModule($module);

        $installer = ModuleInstaller::fromAppPaths();
        $installer->add($module);

        $grouped = APP_BASE_PATH . '/src/Modules/Themes/' . $module;
        $flat = APP_BASE_PATH . '/src/Modules/' . $module;

        self::writeFlatCopy($flat, $module);

        $catalog = ModuleCatalog::fromAppPaths();

        $this->assertSame([$grouped, $flat], $catalog->installedCopies($module));

        $result = $installer->reinstall($module);

        $this->assertGreaterThan(0, $result['copied']);
        $this->assertDirectoryExists($grouped);
        $this->assertDirectoryDoesNotExist($flat);
        $this->assertSame([$grouped], $catalog->installedCopies($module));
    }

    /**
     * A removal that stopped at the canonical path would leave the flat copy
     * loadable and report a removal the tree does not have.
     */
    #[Test]
    public function removeDeletesCopiesInBothShapes(): void
    {
        $module = 'TempTheme';

        self::writeThemeModule($module);

        $installer = ModuleInstaller::fromAppPaths();
        $installer->add($module);

        $grouped = APP_BASE_PATH . '/src/Modules/Themes/' . $module;
        $flat = APP_BASE_PATH . '/src/Modules/' . $module;

        self::writeFlatCopy($flat, $module);

        $installer->remove($module, true);

        $this->assertDirectoryDoesNotExist($grouped);
        $this->assertDirectoryDoesNotExist($flat);
    }

    /**
     * A registry swap stages and trashes in the catalogue root. A crash there
     * leaves `.install-`/`.trash-` siblings the installed-tree sweep never
     * saw; the next lifecycle operation must clear them before it stages its
     * own.
     */
    #[Test]
    public function aLifecycleOperationSweepsCatalogueLeftovers(): void
    {
        $root = sys_get_temp_dir() . '/nativa-catalogue-sweep-' . bin2hex(random_bytes(6));
        $catalogue = $root . '/modules';
        $installed = $root . '/src/Modules';

        foreach ([$catalogue . '/Themes', $installed] as $dir) {
            if (!mkdir($dir, 0o775, true) && !is_dir($dir)) {
                throw new RuntimeException('Cannot create the sweep fixture: ' . $dir);
            }
        }

        try {
            $module = 'TempSweep';

            mkdir($catalogue . '/' . $module . '/src', 0o775, true);
            file_put_contents(
                $catalogue . '/' . $module . '/module.json',
                json_encode([
                    'name'        => $module,
                    'version'     => '0.0.1',
                    'description' => 'Catalogue sweep fixture (removed by the test).',
                    'routes'      => [],
                    'scripts'     => [],
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
            );
            file_put_contents(
                $catalogue . '/' . $module . '/src/' . $module . '.php',
                "<?php\n\ndeclare(strict_types = 1);\n\nnamespace Modules\\" . $module . ";\n\nfinal class " . $module . "\n{\n}\n",
            );

            $leftovers = [];

            foreach (['', '/Themes'] as $side) {
                foreach (['install', 'trash'] as $kind) {
                    $path = $catalogue . $side . '/.' . $kind . '-Stale-' . bin2hex(random_bytes(6));
                    mkdir($path, 0o775, true);
                    file_put_contents($path . '/stale.txt', "stale\n");
                    $leftovers[] = $path;
                }
            }

            (new ModuleInstaller(new ModuleCatalog($catalogue, $installed)))->add($module);

            foreach ($leftovers as $path) {
                $this->assertDirectoryDoesNotExist($path, 'A crashed registry swap must not survive the next lifecycle operation.');
            }
        } finally {
            if (is_dir($root)) {
                ModuleInstaller::deleteTree($root);
            }
        }
    }

    private static function writeModule(string $name, ?string $imports = null, bool $broken = false): void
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
                'description' => 'Reinstall test fixture (removed by the test).',
                'routes'      => [],
                'scripts'     => [],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
        );

        $use = null === $imports ? '' : 'use Modules\\' . $imports . '\\' . $imports . ";\n\n";
        $body = null === $imports
            ? 'final class ' . $name . "\n{\n}\n"
            : 'final class ' . $name . "\n{\n    public function dependency(): string\n    {\n        return " . $imports . "::class;\n    }\n}\n";

        file_put_contents(
            $dir . '/' . $name . '.php',
            "<?php\n\ndeclare(strict_types = 1);\n\nnamespace Modules\\" . $name . ";\n\n" . $use . $body,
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
        $installer = ModuleInstaller::fromAppPaths();

        foreach (array_reverse($names) as $name) {
            try {
                $installer->remove($name, true);
            } catch (RuntimeException $e) {
                if (!str_contains($e->getMessage(), 'is not installed')) {
                    throw $e;
                }
            }

            foreach (['install', 'trash', 'reinstall'] as $kind) {
                $patterns = [
                    APP_BASE_PATH . '/src/Modules/.' . $kind . '-' . $name . '-*',
                    APP_BASE_PATH . '/src/Modules/Themes/.' . $kind . '-' . $name . '-*',
                ];

                foreach ($patterns as $pattern) {
                    foreach (glob($pattern) ?: [] as $path) {
                        if (is_dir($path)) {
                            ModuleInstaller::deleteTree($path);
                        }
                    }
                }
            }

            foreach ([
                APP_BASE_PATH . '/modules/' . $name,
                APP_BASE_PATH . '/modules/Themes/' . $name,
            ] as $dir) {
                if (is_dir($dir)) {
                    ModuleInstaller::deleteTree($dir);
                }
            }
        }
    }

    /**
     * A catalogue fixture filed under the `Themes` group. The installed tree
     * must carry the same shape, and reinstall must stage inside that group.
     */
    /**
     * A leftover copy in the shape the catalogue abandoned: a directory with
     * one class, enough for `installedCopies()` to see it as a slice.
     */
    private static function writeFlatCopy(string $path, string $name): void
    {
        if (!mkdir($path . '/src', 0o775, true) && !is_dir($path . '/src')) {
            throw new RuntimeException('Cannot create the flat fixture: ' . $path);
        }

        file_put_contents(
            $path . '/src/' . $name . '.php',
            "<?php\n\ndeclare(strict_types = 1);\n\nnamespace Modules\\" . $name . ";\n\nfinal class " . $name . "\n{\n}\n",
        );
    }

    private static function writeThemeModule(string $name): void
    {
        $root = APP_BASE_PATH . '/modules/Themes/' . $name;
        $dir = $root . '/src';

        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create the fixture directory: ' . $dir);
        }

        file_put_contents(
            $root . '/module.json',
            json_encode([
                'name'        => $name,
                'version'     => '0.0.1',
                'description' => 'Grouped reinstall test fixture (removed by the test).',
                'routes'      => [],
                'scripts'     => [],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
        );

        file_put_contents(
            $dir . '/' . $name . '.php',
            "<?php\n\ndeclare(strict_types = 1);\n\nnamespace Modules\\Themes\\" . $name . ";\n\nfinal class " . $name . "\n{\n}\n",
        );
    }
}
