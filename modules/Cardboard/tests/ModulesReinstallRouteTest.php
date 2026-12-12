<?php

declare(strict_types = 1);

namespace Modules\Cardboard\Tests;

use Modules\Cardboard\Interfaces\HTTP\Actions\ModulesAction;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Kernel\Contracts\RouterInterface;
use Modules\Tooling\ModuleCatalog;
use Modules\Tooling\ModuleInstaller;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\AuditDatabase;
use Tests\Support\PreservesCache;

/**
 * ModulesReinstallRouteTest — the panel's Reinstall step is one call.
 *
 * The button used to post `remove($name, true)` and then `add($name)`, so a
 * failure between the two left a serving site without the module it boots from.
 * The route now hands the whole step to `ModuleInstaller::reinstall()`, and this
 * file pins the route's half of that contract: a drifted slice is replaced by
 * its catalogue copy, the redirect carries the installer's own message, and a
 * failed swap leaves the previous slice serving.
 *
 * The fixture module and its catalogue copy are written into the real tree
 * because `fromAppPaths()` resolves against it. Both are removed again, and the
 * audit log and the cache are temporary, so the run leaves the checkout as it
 * found it.
 */
final class ModulesReinstallRouteTest extends TestCase
{
    use AuditDatabase;
    use PreservesCache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useAuditDatabase();
        $this->captureCache();

        if (!is_dir(APP_BASE_PATH . '/src/Modules/' . basename(dirname(__DIR__)))) {
            $this->markTestSkipped('Cardboard is not installed: the Modules screen ships with this module.');
        }

        self::cleanup();
    }

    protected function tearDown(): void
    {
        self::cleanup();

        $this->restoreCache();
        $this->releaseAuditDatabase();

        parent::tearDown();
    }

    #[Test]
    public function theRouteReplacesADriftedSliceInOneCall(): void
    {
        $module = 'TempRouteDrift';

        self::writeModule($module);
        ModuleInstaller::fromAppPaths()->add($module);

        $installed = APP_BASE_PATH . '/src/Modules/' . $module . '/src/' . $module . '.php';
        file_put_contents($installed, "<?php\n\n// operator edit\n");

        $response = $this->reinstall($module);

        self::assertSame(302, $response->getStatusCode());
        self::assertStringStartsWith('/route/mark.settings.modules?', (string) $response->getHeader('Location'));

        $query = self::query($response);

        $this->assertArrayNotHasKey('error', $query);
        $this->assertStringContainsString('Reinstalled ' . $module . ':', $query['ok'] ?? '');
        self::assertSame('identical', ModuleCatalog::fromAppPaths()->drift($module)['status']);
        self::assertStringNotContainsString('operator edit', (string) file_get_contents($installed));
    }

    #[Test]
    public function aFailedSwapReportsTheInstallerMessageAndKeepsTheSlice(): void
    {
        $module = 'TempRouteDrift';

        self::writeModule($module);
        ModuleInstaller::fromAppPaths()->add($module);

        $installed = APP_BASE_PATH . '/src/Modules/' . $module . '/src/' . $module . '.php';
        $good = (string) file_get_contents($installed);

        self::writeModule($module, broken: true);

        $query = self::query($this->reinstall($module));

        $this->assertArrayNotHasKey('ok', $query);
        $this->assertStringContainsString(
            "Cannot reinstall '" . $module . "': the previous slice was restored:",
            $query['error'] ?? '',
        );
        self::assertSame($good, (string) file_get_contents($installed));
    }

    #[Test]
    public function anUnknownNameIsRefusedBeforeTheInstallerRuns(): void
    {
        $query = self::query($this->reinstall('TempNotCatalogued'));

        $this->assertSame('That is not a catalogued module name.', $query['error'] ?? '');
        $this->assertArrayNotHasKey('ok', $query);
    }

    private function reinstall(string $name): Response
    {
        $request = Request::create('POST', '/mark/settings/modules/' . $name . '/reinstall');
        $request->setRouteParams(['name' => $name]);

        return (new ModulesAction(self::router()))->reinstall($request);
    }

    /**
     * The redirect's query, decoded: the route answers a plain form post with
     * `?ok=` or `?error=` on the list, so that pair is the route's own report.
     *
     * @return array<string, string>
     */
    private static function query(Response $response): array
    {
        $query = parse_url((string) $response->getHeader('Location'), PHP_URL_QUERY);

        if (!is_string($query)) {
            return [];
        }

        parse_str($query, $parsed);

        /** @var array<string, string> $parsed */
        return $parsed;
    }

    private static function router(): RouterInterface
    {
        return new class () implements RouterInterface {
            public function match(Request $request): ?array
            {
                return null;
            }

            public function url(string $name, array $params = []): string
            {
                return 'mark.settings.modules' === $name
                    ? '/route/mark.settings.modules'
                    : '/route/' . $name;
            }
        };
    }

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
                'description' => 'Cardboard reinstall route fixture (removed by the test).',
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

    private static function cleanup(): void
    {
        $installer = ModuleInstaller::fromAppPaths();

        foreach (['TempRouteDrift', 'TempNotCatalogued'] as $name) {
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
