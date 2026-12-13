<?php

declare(strict_types = 1);

namespace Modules\Setup\Tests;

use Modules\Setup\Application\Services\SetupModules;
use Modules\Tooling\ModuleCatalog;
use Modules\Tooling\ModuleInstaller;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\PreservesCache;

/**
 * SetupModulesTest: what the module step may offer and what it proposes.
 *
 * The service reads two things: the catalogue (`modules/`, or a grouped entry
 * under it) and one owner file, `config/setup.php`. Both are fixture trees here,
 * so the case never reads this checkout's module set and never depends on which
 * modules a workstation happens to have installed.
 */
final class SetupModulesTest extends TestCase
{
    // An install names the real tree's caches, even when the catalogue is a
    // fixture: `ModuleInstaller` clears `storage/cache/discovery.php` and the
    // migration marker through `AppPaths`. Capture them, restore them.
    use PreservesCache;

    private string $tmpDir = '';

    protected function setUp(): void
    {
        // A kernel-only tree has no `Modules\Setup\Application\Services\SetupModules`,
        // and this suite travels with the module's own tests, so it skips instead
        // of failing there. `tearDown()` survives the skip because an empty
        // `$tmpDir` returns before it touches anything.
        if (!is_dir(APP_BASE_PATH . '/src/Modules/Setup')) {
            $this->markTestSkipped('Setup is not installed — its classes autoload from src/Modules/ only.');
        }

        $this->captureCache();

        $this->tmpDir = sys_get_temp_dir() . '/nativa-setup-modules-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir . '/modules', 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->restoreCache();

        if ('' !== $this->tmpDir && is_dir($this->tmpDir)) {
            ModuleInstaller::deleteTree($this->tmpDir);
        }
    }

    #[Test]
    public function rowsListTheCatalogueWithItsStateAndClosure(): void
    {
        $this->writeModule('Alpha', 'Alpha', '');
        $this->writeModule('Beta', 'Beta', 'Alpha');
        $this->writeModule('Themes/Gamma', 'Themes\\Gamma', '');
        $this->install('Alpha');

        $rows = $this->service()->rows();

        self::assertSame(['Alpha', 'Beta', 'Gamma'], array_column($rows, 'name'));

        $byName = array_column($rows, null, 'name');

        self::assertTrue($byName['Alpha']['installed'], 'the installed leaf reads as installed.');
        self::assertFalse($byName['Beta']['installed']);
        self::assertSame(['Alpha'], $byName['Beta']['dependencies'], 'the scanner read the use line.');
        self::assertSame([], $byName['Beta']['missing'], 'an installed dependency is not proposed again.');
        self::assertTrue($byName['Gamma']['theme'], 'a grouped entry is a theme.');
        self::assertFalse($byName['Alpha']['theme']);

        foreach (['Core', 'Database', 'Tooling'] as $kernel) {
            self::assertNotContains($kernel, array_column($rows, 'name'), 'the kernel is not a catalogue entry.');
        }
    }

    #[Test]
    public function aDependencyTheCatalogueDoesNotCarryIsNamedBeforeTheClick(): void
    {
        $this->writeModule('NeedsNope', 'NeedsNope', 'Nope');

        $row = $this->service()->rows()[0];

        self::assertSame(['Nope'], $row['dependencies']);
        self::assertSame(
            ['Nope'],
            $row['missing'],
            'A dependency that is neither installed nor catalogued has to be visible on the row, '
            . 'because the installer will refuse it after the click.',
        );
    }

    #[Test]
    public function thePreselectionKeepsOnlyCataloguedModulesThatAreNotInstalled(): void
    {
        $this->writeModule('Alpha', 'Alpha', '');
        $this->writeModule('Beta', 'Beta', '');
        $this->writeModule('Themes/Gamma', 'Themes\\Gamma', '');
        $this->install('Alpha');
        mkdir($this->tmpDir . '/config', 0o775, true);

        file_put_contents(
            $this->tmpDir . '/config/setup.php',
            "<?php\n\nreturn ['modules' => ['Beta', 'Alpha', 'Nope', 'lowercase', 'Gamma']];\n",
        );

        self::assertSame(
            ['Beta', 'Gamma'],
            $this->service()->preselected(),
            'Installed names, uncatalogued names and names that are not module names drop out; '
            . 'the file order survives.',
        );
    }

    #[Test]
    public function aTreeWithoutTheFileProposesNothing(): void
    {
        $this->writeModule('Alpha', 'Alpha', '');

        self::assertSame([], $this->service()->preselected());
    }

    #[Test]
    public function aFileThatReturnsSomethingElseProposesNothing(): void
    {
        $this->writeModule('Alpha', 'Alpha', '');
        mkdir($this->tmpDir . '/config', 0o775, true);
        file_put_contents($this->tmpDir . '/config/setup.php', "<?php\n\nreturn 'Cardboard';\n");

        self::assertSame([], $this->service()->preselected());
    }

    private function service(): SetupModules
    {
        $catalog = new ModuleCatalog($this->tmpDir . '/modules', $this->tmpDir . '/src/Modules');

        return new SetupModules($catalog, new ModuleInstaller($catalog), $this->tmpDir);
    }

    private function writeModule(string $directory, string $namespace, string $imports): void
    {
        $name = basename($directory);
        $dir = $this->tmpDir . '/modules/' . $directory . '/src';

        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            self::fail('Cannot create the catalogue fixture: ' . $dir);
        }

        $use = '' === $imports ? '' : 'use Modules\\' . $imports . '\\' . $imports . ";\n\n";

        file_put_contents(
            $dir . '/' . $name . '.php',
            "<?php\n\ndeclare(strict_types = 1);\n\nnamespace Modules\\" . $namespace . ";\n\n"
            . $use . 'final class ' . $name . "\n{\n}\n",
        );
    }

    private function install(string $name): void
    {
        ModuleInstaller::copyTree($this->tmpDir . '/modules/' . $name, $this->tmpDir . '/src/Modules/' . $name);
    }
}
