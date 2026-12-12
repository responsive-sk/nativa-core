<?php

declare(strict_types = 1);

namespace Tests\Export;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ExportThemeSelectionTest: a profile's theme list is the only owner.
 *
 * `bin/ops/export-themes.php` reads the tree's catalogue, keeps the themes the
 * profile names and removes every other theme with its slice, its bundle and
 * its Frontend package. The profile used to spell those three lists by hand
 * and they drifted, so this test drives the script directly on a small tree:
 * no git, no export, no build.
 *
 * The script is source-only (the profiles prune it), so the test skips where
 * the tree does not carry it.
 *
 * @internal
 *
 * @coversNothing
 */
final class ExportThemeSelectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!is_file(self::root() . '/bin/ops/export-themes.php')) {
            self::markTestSkipped('The theme selection is source-only: this tree does not carry it.');
        }
    }

    #[Test]
    public function everyThemeTheProfileDoesNotNameIsPruned(): void
    {
        $tree = self::tree();

        try {
            $result = self::execute($tree, ['--themes=boson', '--active=boson']);

            self::assertSame(0, $result['status'], $result['stderr']);

            foreach (['modules/Themes/Boson', 'public/dist/boson', 'Frontend/packages/boson'] as $kept) {
                self::assertDirectoryExists($tree . '/' . $kept, sprintf('The shipped theme keeps %s.', $kept));
            }

            foreach (['modules/Themes/Mono', 'public/dist/mono', 'Frontend/packages/mono'] as $pruned) {
                self::assertDirectoryDoesNotExist(
                    $tree . '/' . $pruned,
                    sprintf('A theme the profile does not ship takes %s with it.', $pruned),
                );
            }

            self::assertDirectoryDoesNotExist($tree . '/modules/Themes/Iskra', 'Every unselected theme goes, not only the first.');
        } finally {
            self::removeTree($tree);
        }
    }

    #[Test]
    public function aSelectionOfSeveralThemesKeepsThemAll(): void
    {
        $tree = self::tree();

        try {
            $result = self::execute($tree, ['--themes=boson,mono', '--active=mono']);

            self::assertSame(0, $result['status'], $result['stderr']);
            self::assertDirectoryExists($tree . '/modules/Themes/Boson');
            self::assertDirectoryExists($tree . '/modules/Themes/Mono');
            self::assertDirectoryDoesNotExist($tree . '/modules/Themes/Iskra');
        } finally {
            self::removeTree($tree);
        }
    }

    #[Test]
    public function anUnknownThemeIsRefused(): void
    {
        $tree = self::tree();

        try {
            $result = self::execute($tree, ['--themes=boson,nope', '--active=boson']);

            self::assertSame(1, $result['status']);
            self::assertStringContainsString('nope', $result['stderr']);
            self::assertStringContainsString('boson', $result['stderr'], 'The refusal names what the catalogue carries.');
            self::assertDirectoryExists($tree . '/modules/Themes/Iskra', 'A refused selection prunes nothing.');
        } finally {
            self::removeTree($tree);
        }
    }

    #[Test]
    public function anActiveThemeOutsideTheSelectionIsRefused(): void
    {
        $tree = self::tree();

        try {
            $result = self::execute($tree, ['--themes=boson', '--active=mono']);

            self::assertSame(1, $result['status'], 'A tree cannot boot a theme it does not carry.');
            self::assertStringContainsString('--themes', $result['stderr']);
            self::assertDirectoryExists($tree . '/modules/Themes/Mono', 'A refused selection prunes nothing.');
        } finally {
            self::removeTree($tree);
        }
    }

    #[Test]
    public function anEmptySelectionIsRefused(): void
    {
        $tree = self::tree();

        try {
            $result = self::execute($tree, ['--themes=', '--active=boson']);

            self::assertSame(1, $result['status'], 'An empty list is not the same choice as no key.');
        } finally {
            self::removeTree($tree);
        }
    }

    /**
     * A tree carrying three themes, their bundles and their packages.
     */
    private static function tree(): string
    {
        $tree = sys_get_temp_dir() . '/nativa-themes-' . bin2hex(random_bytes(4));

        foreach (['Boson', 'Mono', 'Iskra'] as $theme) {
            $lower = strtolower($theme);

            foreach (['modules/Themes/' . $theme, 'public/dist/' . $lower, 'Frontend/packages/' . $lower] as $dir) {
                mkdir($tree . '/' . $dir, 0o750, true);
                file_put_contents($tree . '/' . $dir . '/marker', 'x');
            }
        }

        $modules = [];

        foreach (['Boson', 'Mono', 'Iskra'] as $theme) {
            $modules[$theme] = ['source' => 'modules/Themes/' . $theme, 'requires' => []];
        }

        file_put_contents(
            $tree . '/modules/catalogue.json',
            json_encode(['schema_version' => 1, 'modules' => $modules], JSON_PRETTY_PRINT) . "\n",
        );

        return $tree;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    private static function execute(string $root, array $arguments): array
    {
        $command = array_merge(
            [PHP_BINARY, self::root() . '/bin/ops/export-themes.php', '--root=' . $root],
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

        self::assertIsResource($process, 'The theme selection did not start.');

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
