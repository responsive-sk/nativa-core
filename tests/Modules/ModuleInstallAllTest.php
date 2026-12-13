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
 * ModuleInstallAllTest: the batch entry point the wizard's checkbox list uses.
 *
 * A batch is not "addWithDependencies() once per tick": that would preflight
 * each root separately and leave the first one installed when the second is
 * refused. This file holds the union contract instead: one plan, dependency
 * order, one preflight, one rollback.
 *
 * The catalogue and the installed tree are throwaway directories, so the case
 * never touches this checkout's modules. The installers that read them are
 * constructed with those roots, which is why `ModuleCatalog` takes both paths.
 */
final class ModuleInstallAllTest extends TestCase
{
    use PreservesCache;

    private string $tmpDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->captureCache();

        $this->tmpDir = sys_get_temp_dir() . '/nativa-install-all-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir . '/modules', 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->restoreCache();

        if ('' !== $this->tmpDir && is_dir($this->tmpDir)) {
            ModuleInstaller::deleteTree($this->tmpDir);
        }

        parent::tearDown();
    }

    #[Test]
    public function aSelectionInstallsItsWholeClosureInDependencyOrder(): void
    {
        self::writeModule($this->tmpDir, 'BatchDep', 'BatchDep', '');
        self::writeModule($this->tmpDir, 'BatchNeeds', 'BatchNeeds', 'BatchDep');
        self::writeModule($this->tmpDir, 'BatchRoot', 'BatchRoot', '');

        $result = $this->installer()->installAll(['BatchRoot', 'BatchNeeds', 'BatchNeeds']);

        self::assertSame(
            ['BatchRoot', 'BatchDep', 'BatchNeeds'],
            $result['installed'],
            'Every root appears once, and a dependency lands before the module that imports it.',
        );
        self::assertGreaterThanOrEqual(3, $result['copied']);
        self::assertArrayHasKey('flushed', $result, 'the batch answers the same shape as one root.');

        foreach (['BatchDep', 'BatchNeeds', 'BatchRoot'] as $name) {
            self::assertDirectoryExists($this->installed($name), $name . ' was copied.');
        }
    }

    #[Test]
    public function aRootNamedByTwoSelectionsIsCopiedOnce(): void
    {
        self::writeModule($this->tmpDir, 'BatchShared', 'BatchShared', '');
        self::writeModule($this->tmpDir, 'BatchLeft', 'BatchLeft', 'BatchShared');
        self::writeModule($this->tmpDir, 'BatchRight', 'BatchRight', 'BatchShared');

        $result = $this->installer()->installAll(['BatchLeft', 'BatchRight']);

        self::assertSame(
            ['BatchShared', 'BatchLeft', 'BatchRight'],
            $result['installed'],
            'A dependency two roots share is planned once, not once per root.',
        );
    }

    #[Test]
    public function anEmptySelectionInstallsNothing(): void
    {
        $result = $this->installer()->installAll([]);

        self::assertSame(['copied' => 0, 'flushed' => 0, 'installed' => []], $result);
        self::assertDirectoryDoesNotExist($this->tmpDir . '/src/Modules');
    }

    #[Test]
    public function aNameTheCatalogueDoesNotCarryRefusesTheWholeSelection(): void
    {
        self::writeModule($this->tmpDir, 'BatchKept', 'BatchKept', '');

        try {
            $this->installer()->installAll(['BatchKept', 'Nope']);
            self::fail('An uncatalogued name must refuse the selection.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString("Module 'Nope' is not in the catalog", $e->getMessage());
        }

        self::assertDirectoryDoesNotExist(
            $this->installed('BatchKept'),
            'The valid name in the same selection must not be copied before the refusal.',
        );
    }

    #[Test]
    public function anInstalledTickIsANoOpRatherThanARefusal(): void
    {
        self::writeModule($this->tmpDir, 'BatchAlready', 'BatchAlready', '');

        $installer = $this->installer();
        $installer->addWithDependencies('BatchAlready');

        $result = $installer->installAll(['BatchAlready', 'BatchAlready']);

        self::assertSame(['copied' => 0, 'flushed' => 0, 'installed' => []], $result);
        self::assertDirectoryExists($this->installed('BatchAlready'), 'The installed slice is untouched.');
    }

    #[Test]
    public function aCycleAcrossTheBatchRefusesEverythingBeforeCopying(): void
    {
        self::writeModule($this->tmpDir, 'BatchCycleA', 'BatchCycleA', 'BatchCycleB');
        self::writeModule($this->tmpDir, 'BatchCycleB', 'BatchCycleB', 'BatchCycleA');

        try {
            $this->installer()->installAll(['BatchCycleA', 'BatchCycleB']);
            self::fail('A cycle must refuse the whole batch.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('dependency cycle', $e->getMessage());
        }

        self::assertDirectoryDoesNotExist($this->installed('BatchCycleA'));
        self::assertDirectoryDoesNotExist($this->installed('BatchCycleB'));
    }

    /**
     * The plan copies dependencies first, so a later failure has already
     * changed the tree. The rollback covers every slice this call created,
     * not only the ones the failing root owned.
     */
    #[Test]
    public function aLaterFailureRollsBackEverySliceTheBatchCreated(): void
    {
        self::writeModule($this->tmpDir, 'BatchSafe', 'BatchSafe', '');
        self::writeModule($this->tmpDir, 'BatchBroken', 'BatchBroken', 'BatchSafe', broken: true);

        try {
            $this->installer()->installAll(['BatchSafe', 'BatchBroken']);
            self::fail('A failing copy must roll the batch back.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('nothing was installed', $e->getMessage());
            self::assertStringContainsString('broken.php', $e->getMessage());
        }

        self::assertDirectoryDoesNotExist($this->installed('BatchSafe'));
        self::assertDirectoryDoesNotExist($this->installed('BatchBroken'));
        self::assertSame([], glob($this->tmpDir . '/src/Modules/.install-Batch*') ?: []);
        self::assertSame([], glob($this->tmpDir . '/src/Modules/.trash-Batch*') ?: []);
    }

    private function installer(): ModuleInstaller
    {
        return new ModuleInstaller(new ModuleCatalog(
            $this->tmpDir . '/modules',
            $this->tmpDir . '/src/Modules',
        ));
    }

    private function installed(string $name): string
    {
        return $this->tmpDir . '/src/Modules/' . $name;
    }

    /**
     * One catalogue fixture: a module directory with one PHP file, which is all
     * the closure scanner needs to read the `use Modules\<Name>\…` edge.
     */
    private static function writeModule(
        string $root,
        string $name,
        string $directory,
        string $imports,
        bool $broken = false,
    ): void {
        $dir = $root . '/modules/' . $directory . '/src';

        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create the fixture directory: ' . $dir);
        }

        $use = '' === $imports ? '' : "use Modules\\{$imports}\\{$imports};\n\n";
        $body = '' === $imports ? '' : "    public function dependency(): string\n    {\n        return {$imports}::class;\n    }\n";

        $source = "<?php\n\ndeclare(strict_types = 1);\n\nnamespace Modules\\{$name};\n\n{$use}final class {$name}\n{\n{$body}}\n";

        if (false === file_put_contents($dir . '/' . $name . '.php', $source)) {
            throw new RuntimeException('Cannot write the fixture file.');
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
}
