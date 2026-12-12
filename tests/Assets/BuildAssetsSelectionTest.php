<?php

declare(strict_types = 1);

namespace Tests\Assets;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * BuildAssetsSelectionTest: an export builds the bundles it renders.
 *
 * `bin/build/build-assets.sh` reads the tree instead of a list: the themes
 * under `modules/Themes/` and the catalogued modules whose lowercase name is a
 * package directory. `--dry-run` prints that set without installing or
 * building, which is what this test drives on small trees; the build itself
 * belongs to `make assets` and to the installer's run on a real export.
 *
 * @internal
 *
 * @coversNothing
 */
final class BuildAssetsSelectionTest extends TestCase
{
    #[Test]
    public function onlyTheThemesAndModulesInTheTreeAreBuilt(): void
    {
        $tree = self::tree(
            themes: ['Boson', 'Griffe'],
            packages: ['boson', 'griffe', 'moonshine', 'starter', 'presentations'],
            modules: ['Boson', 'Griffe', 'Health', 'Presentations'],
        );

        try {
            $result = self::dryRun($tree);

            self::assertSame(0, $result['status'], $result['stderr']);
            self::assertSame(
                ['boson', 'griffe', 'presentations'],
                self::lines($result['stdout']),
                'A theme package and a module bundle are built; the admin bundle and the unused theme sources are not.',
            );
        } finally {
            self::removeTree($tree);
        }
    }

    #[Test]
    public function aTreeWithNoBundleToBuildRefusesRatherThanPasses(): void
    {
        $tree = self::tree(themes: [], packages: ['boson'], modules: []);

        try {
            $result = self::dryRun($tree);

            self::assertSame(1, $result['status'], 'An empty set is a moved directory, not a green build.');
            self::assertStringContainsString('modules/Themes', $result['stderr']);
        } finally {
            self::removeTree($tree);
        }
    }

    #[Test]
    public function aTreeWithoutTheWorkspaceSaysWhyItBuildsNothing(): void
    {
        $tree = sys_get_temp_dir() . '/nativa-assets-' . bin2hex(random_bytes(4));
        mkdir($tree . '/modules/Themes/Boson', 0o750, true);

        try {
            $result = self::dryRun($tree);

            self::assertSame(1, $result['status']);
            self::assertStringContainsString('Frontend/packages', $result['stderr']);
        } finally {
            self::removeTree($tree);
        }
    }

    #[Test]
    public function allBuildsTheWholeWorkspace(): void
    {
        $tree = self::tree(
            themes: ['Boson'],
            packages: ['boson', 'moonshine', 'starter'],
            modules: ['Boson'],
        );

        try {
            $result = self::dryRun($tree, ['--all']);

            self::assertSame(0, $result['status'], $result['stderr']);
            self::assertSame(['boson', 'moonshine', 'starter'], self::lines($result['stdout']));
        } finally {
            self::removeTree($tree);
        }
    }

    /**
     * @param list<string> $themes
     * @param list<string> $packages
     * @param list<string> $modules
     */
    private static function tree(array $themes, array $packages, array $modules): string
    {
        $tree = sys_get_temp_dir() . '/nativa-assets-' . bin2hex(random_bytes(4));

        mkdir($tree . '/modules', 0o750, true);

        foreach ($themes as $theme) {
            mkdir($tree . '/modules/Themes/' . $theme, 0o750, true);
        }

        if ([] !== $packages) {
            mkdir($tree . '/Frontend/packages', 0o750, true);
            file_put_contents($tree . '/Frontend/packages/package.json', "{}\n");
        }

        foreach ($packages as $package) {
            mkdir($tree . '/Frontend/packages/' . $package, 0o750, true);
            file_put_contents($tree . '/Frontend/packages/' . $package . '/package.json', "{}\n");
        }

        $catalogue = [];

        foreach ($modules as $module) {
            $catalogue[$module] = [
                'source' => in_array($module, $themes, true) ? 'modules/Themes/' . $module : 'modules/' . $module,
                'requires' => [],
            ];
        }

        if ([] !== $modules) {
            file_put_contents(
                $tree . '/modules/catalogue.json',
                json_encode(['schema_version' => 1, 'modules' => $catalogue], JSON_PRETTY_PRINT) . "\n",
            );
        }

        return $tree;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    private static function dryRun(string $root, array $arguments = []): array
    {
        $command = array_merge(
            ['bash', self::root() . '/bin/build/build-assets.sh', '--root=' . $root, '--dry-run'],
            $arguments,
        );

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        /** @var array<int, resource> $pipes */
        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes, self::root());

        self::assertIsResource($process, 'The asset selection did not start.');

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
     * @return list<string>
     */
    private static function lines(string $output): array
    {
        return array_values(array_filter(
            array_map('trim', explode("\n", $output)),
            static fn (string $line): bool => '' !== $line,
        ));
    }

    private static function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $path = $directory . '/' . $entry;

            if (is_dir($path)) {
                self::removeTree($path);

                continue;
            }

            unlink($path);
        }

        rmdir($directory);
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
