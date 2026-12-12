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
 * The two command shapes the lifecycle gained: `module:add <Name>
 * --with-dependencies` installs the resolved closure from the catalogue, and
 * `module:reinstall <Name>` closes drift without the remove/add round trip.
 *
 * The commands are run in a fresh interpreter because `bin/nativa` is the
 * front end being tested; calling its functions in-process would skip the
 * argument table and the dispatch this file exists to pin.
 */
final class ModuleCliLifecycleTest extends TestCase
{
    use PreservesCache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->captureCache();

        self::cleanup();

        self::writeModule('TempCliDep');
        self::writeModule('TempCliRoot', imports: 'TempCliDep');
    }

    protected function tearDown(): void
    {
        self::cleanup();

        $this->restoreCache();

        parent::tearDown();
    }

    #[Test]
    public function addWithDependenciesInstallsTheClosure(): void
    {
        [$exit, $output] = self::runCli('module:add', 'TempCliRoot', '--with-dependencies');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Installed closure: TempCliDep, TempCliRoot', $output);
        $this->assertStringContainsString("Installed 'TempCliRoot'", $output);

        $catalog = ModuleCatalog::fromAppPaths();
        $this->assertContains('TempCliDep', $catalog->installed());
        $this->assertContains('TempCliRoot', $catalog->installed());
    }

    #[Test]
    public function theCommandWithoutTheFlagStillRefusesAMissingDependency(): void
    {
        [$exit, $output] = self::runCli('module:add', 'TempCliRoot');

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('missing dependencies: TempCliDep', $output);
    }

    #[Test]
    public function reinstallClosesDriftInOneCommand(): void
    {
        [$installExit, $installOutput] = self::runCli('module:add', 'TempCliRoot', '--with-dependencies');
        $this->assertSame(0, $installExit, $installOutput);

        $installed = APP_BASE_PATH . '/src/Modules/TempCliRoot/src/TempCliRoot.php';
        file_put_contents($installed, "<?php\n\n// operator edit\n");

        [$exit, $output] = self::runCli('module:reinstall', 'TempCliRoot');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString("Reinstalled 'TempCliRoot':", $output);
        $this->assertSame('identical', ModuleCatalog::fromAppPaths()->drift('TempCliRoot')['status']);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private static function runCli(string ...$arguments): array
    {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/nativa');

        foreach ($arguments as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }

        $lines = [];
        exec($command . ' 2>&1', $lines, $exit);

        return [$exit, implode("\n", $lines)];
    }

    private static function writeModule(string $name, ?string $imports = null): void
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
                'description' => 'CLI lifecycle test fixture (removed by the test).',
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
    }

    private static function cleanup(): void
    {
        $installer = ModuleInstaller::fromAppPaths();

        foreach (['TempCliRoot', 'TempCliDep'] as $name) {
            try {
                $installer->remove($name, true);
            } catch (RuntimeException $e) {
                if (!str_contains($e->getMessage(), 'is not installed')) {
                    throw $e;
                }
            }

            foreach (['install', 'trash'] as $kind) {
                foreach (glob(APP_BASE_PATH . '/src/Modules/.' . $kind . '-' . $name . '-*') ?: [] as $path) {
                    if (is_dir($path)) {
                        ModuleInstaller::deleteTree($path);
                    }
                }
            }

            $dir = APP_BASE_PATH . '/modules/' . $name;

            if (is_dir($dir)) {
                ModuleInstaller::deleteTree($dir);
            }
        }
    }
}
