<?php

declare(strict_types = 1);

namespace Tests\Export;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ExportOverlayContractTest: the overlay changes five keys and nothing else.
 *
 * `bin/ops/export-profile-overlay.php` is the one place the overlay vocabulary
 * is defined. The exporter merges the committed profile with the installer's
 * file through it, so a key outside the list, a credential, or an install
 * without a module list is refused before any byte is pruned.
 *
 * The helper is source-only (the kernel export prunes it), so the test skips
 * where the tree does not carry it.
 *
 * @internal
 *
 * @coversNothing
 */
final class ExportOverlayContractTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $this->temporaryFiles = [];

        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (!is_file(self::root() . '/bin/ops/export-profile-overlay.php')) {
            self::markTestSkipped('The overlay helper is source-only: this tree does not carry it.');
        }
    }

    #[Test]
    public function theOverlayMergesOntoTheBaseProfile(): void
    {
        $merged = $this->merge([
            'install_modules' => true,
            'modules' => ['Health'],
            'deploy' => ['site_name' => 'Kernel Sample', 'locale' => 'sk_SK'],
            'migrate_before_tests' => false,
        ]);

        self::assertSame('kernel', $merged['slug'] ?? null, 'The base facts stay.');
        self::assertSame('.nativa-kernel-export.json', $merged['marker'] ?? null);
        self::assertTrue($merged['install_modules'] ?? null);
        self::assertSame(['Health'], $merged['modules'] ?? null);
        self::assertFalse($merged['migrate_before_tests'] ?? null);
        self::assertIsArray($merged['deploy']);
        self::assertSame('kernel', $merged['deploy']['theme'] ?? null, 'The deploy merge keeps the base theme.');
        self::assertSame('Kernel Sample', $merged['deploy']['site_name'] ?? null);
        self::assertSame('sk_SK', $merged['deploy']['locale'] ?? null);
    }

    #[Test]
    public function theThemeListMergesOntoTheBaseProfile(): void
    {
        $merged = $this->merge([
            'install_modules' => true,
            'modules' => ['Boson', 'Griffe'],
            'themes' => ['boson', 'griffe'],
        ]);

        self::assertSame(['boson', 'griffe'], $merged['themes'] ?? null, 'The shipped list is what the export prunes against.');
    }

    #[Test]
    public function aThemeListWithoutAnInstallIsRefused(): void
    {
        $result = $this->refused(['themes' => ['boson']]);

        self::assertStringContainsString('does not install', $result['stderr']);
    }

    #[Test]
    public function aThemeThatIsNotALowercaseNameIsRefused(): void
    {
        $result = $this->refused([
            'install_modules' => true,
            'modules' => ['Boson'],
            'themes' => ['Boson'],
        ]);

        self::assertStringContainsString('lowercase', $result['stderr']);
    }

    #[Test]
    public function anUnknownKeyIsRefused(): void
    {
        $result = $this->refused(['slug' => 'other']);

        self::assertStringContainsString('slug', $result['stderr']);
    }

    #[Test]
    public function aCredentialIsRefused(): void
    {
        // The fixture is a credential-shaped value testing the refusal.
        // @mago-expect lint:no-literal-password
        $result = $this->refused(['deploy' => ['mail_api_key' => 'secret']]);

        self::assertStringContainsString('mail_api_key', $result['stderr']);
    }

    #[Test]
    public function anUnknownDeployKeyIsRefused(): void
    {
        $result = $this->refused(['deploy' => ['sitename' => 'typo']]);

        self::assertStringContainsString('sitename', $result['stderr']);
    }

    #[Test]
    public function installModulesRequiresAModuleList(): void
    {
        $result = $this->refused(['install_modules' => true]);

        self::assertStringContainsString('no modules', $result['stderr']);
    }

    #[Test]
    public function modulesWithoutTheInstallFlagAreRefused(): void
    {
        $result = $this->refused(['modules' => ['Health']]);

        self::assertStringContainsString('does not install', $result['stderr']);
    }

    /**
     * @param array<string, mixed> $overlay
     *
     * @return array<string, mixed>
     */
    private function merge(array $overlay): array
    {
        $result = $this->execute($overlay);

        self::assertSame(0, $result['status'], $result['stderr']);

        $decoded = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded, 'The merge must print one JSON object.');

        return $decoded;
    }

    /**
     * @param array<string, mixed> $overlay
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    private function refused(array $overlay): array
    {
        $result = $this->execute($overlay);

        self::assertSame(1, $result['status'], 'The merge must refuse this overlay.');
        self::assertSame('', $result['stdout']);

        return $result;
    }

    /**
     * @param array<string, mixed> $overlay
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    private function execute(array $overlay): array
    {
        $base = $this->tempFile([
            'schema_version' => 1,
            'slug' => 'kernel',
            'marker' => '.nativa-kernel-export.json',
            'source' => 'https://github.com/responsive-sk/nativa-php-core',
            'install_modules' => false,
            'deploy' => ['theme' => 'kernel'],
        ]);

        $file = $this->tempFile($overlay);

        $command = [
            PHP_BINARY,
            self::root() . '/bin/ops/export-profile-overlay.php',
            '--base=' . $base,
            '--overlay=' . $file,
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        /** @var array<int, resource> $pipes */
        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes, self::root());

        self::assertIsResource($process, 'The overlay helper did not start.');

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'status' => proc_close($process),
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }

    /**
     * @param array<string, mixed> $contents
     */
    private function tempFile(array $contents): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'nativa-overlay-');
        $this->temporaryFiles[] = $path;

        file_put_contents(
            $path,
            json_encode($contents, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );

        self::assertFileExists($path);

        return $path;
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
