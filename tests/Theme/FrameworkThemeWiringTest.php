<?php

declare(strict_types = 1);

namespace Tests\Theme;

use Modules\Core\Infrastructure\Paths\AppPaths;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FrameworkThemeWiringTest: a theme that claims a framework is wired, all the
 * way to the bundle.
 *
 * Nothing in PHP knows a theme's framework, and that is deliberate: the
 * `ThemeModule` contract is about markup, not about what compiled the script.
 * The claim therefore lives in three places at once, and any one of them can
 * rot alone:
 *
 *   1. the package declares the framework AND its Vite plugin,
 *   2. the Vite config imports that plugin and passes it to the factory's
 *      `plugins` list (the factory is where the target, the manifest and the
 *      `@layer` strip live, so a package cannot swap the bundler),
 *   3. the source has at least one component file in the framework's own
 *      extension, and the built bundle carries the runtime.
 *
 * A theme whose component was deleted keeps building: Vite compiles the entry,
 * the manifest keeps its CSS and JS, and every other gate stays green while the
 * page silently loses the behaviour the framework was for. That is the defect
 * this file exists to catch, and it is caught from the artifact, not from a
 * docblock.
 *
 * Two tests, split by what they need: the source half runs on any checkout, and
 * the artifact half needs `make assets`. The Chrome 70 baseline sits in the
 * artifact half because the framework's compiler is the one input the factory
 * does not control, so `?.` and `??` are read back off the emitted bytes rather
 * than assumed from `target: 'es2015'`.
 */
final class FrameworkThemeWiringTest extends TestCase
{
    /**
     * Framework → the plugin that compiles it, the marker its runtime leaves in
     * a minified bundle, and the extension its components use.
     *
     * The marker is a string only the runtime emits. `svelte.dev` is the domain
     * Svelte's own error messages link to, which survives minification because
     * it is data rather than a symbol name.
     *
     * A method rather than a constant: `NameOwnershipContractTest` counts const
     * declarations, and this is a gate's fixture table, not a name the tree has
     * to own.
     *
     * @return array<string, array{plugin: string, marker: string, extension: string}>
     */
    private static function frameworks(): array
    {
        return [
            'svelte' => [
                'plugin' => '@sveltejs/vite-plugin-svelte',
                'marker' => 'svelte.dev',
                'extension' => '.svelte',
            ],
        ];
    }

    #[Test]
    public function everyFrameworkThemeIsWiredFromSource(): void
    {
        $checked = [];

        foreach (self::frameworks() as $framework => $wiring) {
            foreach (self::packages() as $name => $manifest) {
                $declared = self::declaredDependencies($manifest);

                if (!in_array($framework, $declared, true)) {
                    continue;
                }

                $checked[] = $name;

                self::assertContains(
                    $wiring['plugin'],
                    $declared,
                    sprintf(
                        '%s declares %s without %s: the framework is a dependency nothing compiles.',
                        $name,
                        $framework,
                        $wiring['plugin'],
                    ),
                );

                $this->assertThePluginReachesTheFactory($name, $wiring['plugin']);
                $this->assertTheSourceHasAComponent($name, $wiring['extension']);
            }
        }

        self::assertNotSame(
            [],
            $checked,
            'No theme package declares a framework, so this file measured nothing — and the Svelte theme claim has no gate at all.',
        );
    }

    #[Test]
    public function aBuiltFrameworkThemeCarriesItsRuntime(): void
    {
        $checked = 0;

        foreach (self::frameworks() as $framework => $wiring) {
            foreach (self::packages() as $name => $manifest) {
                if (!in_array($framework, self::declaredDependencies($manifest), true)) {
                    continue;
                }

                $manifestPath = AppPaths::instance()->public('dist/' . $name . '/manifest.json');

                if (!is_file($manifestPath)) {
                    continue; // the source half already ran; the build is a separate step
                }

                $checked++;
                $this->assertTheBundleCarriesTheRuntime($name, $wiring['marker']);
            }
        }

        if (0 === $checked) {
            $this->markTestSkipped('No framework theme has a build under public/dist — run `make assets`.');
        }
    }

    /**
     * The plugin is imported by its own package name and called inside the
     * `plugins` array, so it cannot arrive as a dead import.
     */
    private function assertThePluginReachesTheFactory(string $package, string $plugin): void
    {
        $config = self::read('Frontend/packages/' . $package . '/vite.config.ts');

        $matched = preg_match(
            '/import\s*\{\s*([A-Za-z0-9_]+)\s*\}\s*from\s*[\'"]' . preg_quote($plugin, '/') . '[\'"]/',
            $config,
            $import,
        );

        if (1 !== $matched) {
            self::fail(sprintf(
                '%s does not import %s by name, so the plugin the package declares never runs.',
                $package,
                $plugin,
            ));
        }

        $binding = $import[1];

        self::assertMatchesRegularExpression(
            '/plugins:\s*\[[^\]]*\b' . preg_quote($binding, '/') . '\s*\(/',
            $config,
            sprintf(
                '%s imports %s but does not pass it to the factory\'s plugins list, so the components are not compiled.',
                $package,
                $binding,
            ),
        );
    }

    private function assertTheSourceHasAComponent(string $package, string $extension): void
    {
        $directory = AppPaths::instance()->join('Frontend', 'packages', $package, 'src');

        self::assertDirectoryExists($directory);

        $components = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), $extension)) {
                $components[] = $file->getFilename();
            }
        }

        self::assertNotSame(
            [],
            $components,
            sprintf(
                '%s declares a framework dependency and ships no %s component, so nothing is compiled by it.',
                $package,
                $extension,
            ),
        );
    }

    /**
     * The built half: the entry the manifest names carries the runtime, and the
     * bytes it carries are legal on the baseline the factory targets.
     */
    private function assertTheBundleCarriesTheRuntime(string $package, string $marker): void
    {
        $manifest = json_decode(self::read('public/dist/' . $package . '/manifest.json'), true);

        self::assertIsArray($manifest);

        $entry = null;

        foreach ($manifest as $row) {
            if (\is_array($row) && true === ($row['isEntry'] ?? false)) {
                $entry = $row;
            }
        }

        self::assertIsArray($entry, sprintf('public/dist/%s/manifest.json names no entry, so nothing would load.', $package));

        $file = $entry['file'] ?? null;

        self::assertIsString($file, sprintf('The entry of %s names no file.', $package));

        $bundle = self::read('public/dist/' . $package . '/' . $file);

        self::assertStringContainsString(
            $marker,
            $bundle,
            sprintf(
                'public/dist/%s/%s carries no framework runtime (`%s`): the component was dropped or the plugin stopped compiling it.',
                $package,
                $file,
                $marker,
            ),
        );

        self::assertStringNotContainsString('?.', $bundle, 'The bundle uses optional chaining, which the Chrome 70 baseline cannot parse.');
        self::assertStringNotContainsString('??', $bundle, 'The bundle uses nullish coalescing, which the Chrome 70 baseline cannot parse.');
    }

    /**
     * Every theme package's manifest, by directory name.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function packages(): array
    {
        $manifests = glob(AppPaths::instance()->join('Frontend', 'packages', '*', 'package.json'));
        $packages = [];

        // The walk itself is what fails first when the path is wrong. A fixed
        // floor cannot do this job: the core export ships four theme package
        // manifests, this tree ships thirteen, and both walks are complete.
        self::assertIsArray($manifests, 'The package walk failed: no directory listing came back.');
        self::assertNotEmpty(
            $manifests,
            'The package walk found no package manifest at all, so this gate reads nothing.',
        );

        foreach ($manifests as $manifest) {
            $name = basename(\dirname($manifest));
            $decoded = json_decode(self::read('Frontend/packages/' . $name . '/package.json'), true);

            self::assertIsArray($decoded, 'Frontend/packages/' . $name . '/package.json is not a JSON object.');

            /** @var array<string, mixed> $decoded */
            $packages[$name] = $decoded;
        }

        self::assertNotEmpty($packages, 'The package walk found no readable manifest, so this gate reads nothing.');

        return $packages;
    }

    /**
     * @param array<string, mixed> $manifest
     *
     * @return list<string>
     */
    private static function declaredDependencies(array $manifest): array
    {
        $declared = [];

        foreach (['dependencies', 'devDependencies'] as $section) {
            $rows = $manifest[$section] ?? [];

            if (!\is_array($rows)) {
                continue;
            }

            foreach (array_keys($rows) as $dependency) {
                $declared[] = (string) $dependency;
            }
        }

        return $declared;
    }

    private static function read(string $relative): string
    {
        $absolute = APP_BASE_PATH . '/' . $relative;
        $contents = is_file($absolute) ? file_get_contents($absolute) : false;

        self::assertIsString($contents, $relative . ' is missing.');

        return $contents;
    }
}
