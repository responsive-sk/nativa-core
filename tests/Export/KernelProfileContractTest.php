<?php

declare(strict_types = 1);

namespace Tests\Export;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * KernelProfileContractTest — the sample app profile is the claim it makes.
 *
 * `ExportProfileContractTest` already holds every profile to the keys the
 * exporter reads, to a closed module closure and to prune entries that still
 * name a path in HEAD. This file adds the half that is specific to the kernel
 * sample: it installs nothing, it may not prune a kernel slice, and the surface
 * it ships must name only targets and tests the export actually carries.
 *
 * The test reads files as text and JSON, so it holds on a kernel-only checkout
 * where no module class exists. It skips where `bin/export` is absent, because
 * an exported tree has no profile to check, the same reason the exporter's own
 * tests skip there.
 *
 * @internal
 *
 * @coversNothing
 */
final class KernelProfileContractTest extends TestCase
{
    /**
     * The profile directory. A method, not a class constant: the tree's
     * declaration count is a ratchet, and a fact only this test reads is not a
     * name anyone else owns.
     */
    private static function profileDir(): string
    {
        return 'bin/export/kernel';
    }

    /**
     * The four slices that travel whole. A prune line inside one of them would
     * make every surface the articles claim unverifiable.
     *
     * @return list<string>
     */
    private static function kernelSlices(): array
    {
        return [
            'src/Modules/Core',
            'src/Modules/Database',
            'src/Modules/Tooling',
            'src/Modules/KernelTheme',
        ];
    }

    /**
     * The files the exporter stages before it reads a profile: profile.json,
     * prune.txt, phpunit.exclude, composer.identity.json, Makefile, .gitignore,
     * README.md, AGENTS.md and the CI workflow.
     *
     * @return list<string>
     */
    private static function exporterFiles(): array
    {
        return [
            'profile.json',
            'prune.txt',
            'phpunit.exclude',
            'composer.identity.json',
            'Makefile',
            '.gitignore',
            'README.md',
            'AGENTS.md',
            '.github/workflows/ci.yml',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (!is_dir(self::root() . '/' . self::profileDir())) {
            self::markTestSkipped('The export profiles are source-only: this tree carries no bin/export.');
        }
    }

    #[Test]
    public function theProfileInstallsNoModule(): void
    {
        $profile = self::profile();

        self::assertFalse(
            $profile['install_modules'],
            'The sample app is the kernel with nothing installed: install_modules must stay false.',
        );

        self::assertSame(
            [],
            $profile['modules'] ?? [],
            'A profile that installs nothing names no module; a modules list would make the exporter install it.',
        );
    }

    #[Test]
    public function theProfilePrunesNoKernelSlice(): void
    {
        foreach (self::pruneEntries() as $entry) {
            foreach (self::kernelSlices() as $slice) {
                self::assertFalse(
                    $entry === $slice || str_starts_with($entry, $slice . '/'),
                    sprintf(
                        'The profile prunes %s, which is inside the kernel slice %s. The four slices travel whole.',
                        $entry,
                        $slice,
                    ),
                );
            }
        }
    }

    #[Test]
    public function theExclusionListNamesRealTests(): void
    {
        $entries = self::exclusions();

        self::assertGreaterThanOrEqual(
            10,
            count($entries),
            'The exporter refuses fewer than ten exclusions, and a short list means it swallowed the suite.',
        );

        foreach ($entries as $entry) {
            self::assertStringEndsWith('.php', $entry, sprintf('%s is not a PHP test file.', $entry));
            self::assertStringEndsWith('Test.php', $entry, sprintf('%s is not a *Test.php file.', $entry));
            self::assertFileExists(
                self::root() . '/' . $entry,
                sprintf('%s is excluded but does not exist; a stale exclusion hides a test that moved.', $entry),
            );
        }
    }

    #[Test]
    public function everyExportedTargetExistsInTheSourceMakefile(): void
    {
        $exported = self::targets(self::root() . '/' . self::profileDir() . '/Makefile');
        $source = self::targets(self::root() . '/Makefile');

        self::assertNotEmpty($exported, 'The exported Makefile carries no target lines.');

        foreach ($exported as $target) {
            self::assertContains(
                $target,
                $source,
                sprintf(
                    'The profile lists `%s`, which the source Makefile does not have; the exporter refuses it.',
                    $target,
                ),
            );
        }
    }

    #[Test]
    public function theProfileCarriesTheFilesTheExporterRequires(): void
    {
        foreach (self::exporterFiles() as $file) {
            self::assertFileExists(
                self::root() . '/' . self::profileDir() . '/' . $file,
                sprintf('The exporter stages %s and stops without it.', $file),
            );
        }
    }

    #[Test]
    public function theInstalledStateKeepsWhatItsSuiteReads(): void
    {
        $installed = self::lines(self::profileDir() . '/prune.installed.txt');
        $kernelOnly = self::pruneEntries();

        foreach (['docs', 'Frontend', 'themes', 'storage/blog', 'storage/blog-images', 'storage/pages'] as $path) {
            self::assertContains(
                $path,
                $kernelOnly,
                sprintf('The kernel-only profile prunes %s.', $path),
            );
            self::assertNotContains(
                $path,
                $installed,
                sprintf('An installed export keeps %s, because a module test reads it.', $path),
            );
        }

        self::assertFileExists(
            self::root() . '/' . self::profileDir() . '/prune.installed.txt',
            'The installed state owns a prune list; without it the exporter would drop material the suite reads.',
        );
    }

    #[Test]
    public function theInstalledStateTracksItsSlices(): void
    {
        $installed = file_get_contents(self::root() . '/' . self::profileDir() . '/.gitignore.installed');
        $kernelOnly = file_get_contents(self::root() . '/' . self::profileDir() . '/.gitignore');

        self::assertIsString($installed);
        self::assertIsString($kernelOnly);
        self::assertStringNotContainsString(
            'src/Modules/*',
            $installed,
            'An installed export tracks its slices; ignoring them would make the verifier refuse the tree.',
        );
        self::assertStringContainsString(
            'src/Modules/*',
            $kernelOnly,
            'The kernel-only export keeps installed slices as operator state.',
        );
    }

    #[Test]
    public function theComposerIdentityCarriesNoRequire(): void
    {
        $identity = self::json(self::profileDir() . '/composer.identity.json');

        self::assertArrayNotHasKey(
            'require',
            $identity,
            'A composer identity renames the export; a require block would be a second dependency owner.',
        );

        foreach (['name', 'description', 'keywords'] as $key) {
            self::assertArrayHasKey($key, $identity, sprintf('The exporter reads composer.identity.json %s.', $key));
        }
    }

    /** @return array<string, mixed> */
    private static function profile(): array
    {
        return self::json(self::profileDir() . '/profile.json');
    }

    /** @return list<string> */
    private static function pruneEntries(): array
    {
        return self::lines(self::profileDir() . '/prune.txt');
    }

    /** @return list<string> */
    private static function exclusions(): array
    {
        return self::lines(self::profileDir() . '/phpunit.exclude');
    }

    /**
     * A file's entries without comments, blank lines and inline notes.
     *
     * @return list<string>
     */
    private static function lines(string $relative): array
    {
        $path = self::root() . '/' . $relative;
        $contents = file_get_contents($path);

        self::assertIsString($contents, sprintf('%s is unreadable.', $relative));

        $entries = [];

        foreach (explode("\n", $contents) as $line) {
            $entry = trim(explode('#', $line, 2)[0]);

            if ('' !== $entry) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /** @return list<string> */
    private static function targets(string $makefile): array
    {
        $contents = file_get_contents($makefile);

        self::assertIsString($contents, sprintf('%s is unreadable.', $makefile));

        preg_match_all('/^([a-z][a-z0-9-]*):.*##/m', $contents, $matched);

        $targets = array_values(array_unique($matched[1]));
        sort($targets);

        return $targets;
    }

    /** @return array<string, mixed> */
    private static function json(string $relative): array
    {
        $path = self::root() . '/' . $relative;
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded, sprintf('%s is not a JSON object.', $relative));

        return $decoded;
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
