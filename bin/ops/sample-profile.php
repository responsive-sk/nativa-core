#!/usr/bin/env php
<?php

declare(strict_types = 1);

use Modules\Core\Interfaces\HTTP\ThemeResolver;
use Modules\Settings\Application\Mail\MailConfiguration;

require_once __DIR__ . '/../../src/Modules/Core/Interfaces/HTTP/ThemeResolver.php';
require_once __DIR__ . '/../../modules/Settings/Application/Mail/MailConfiguration.php';

/*
 * sample-profile.php: turn the installer's answers into an export overlay.
 *
 * The catalogue is the owner of the closure: this script reads the generated
 * `modules/catalogue.json`, expands the requested names over `requires`, and
 * writes the overlay the exporter merges. It never copies a module and never
 * scans PHP files; `module-catalogue.php --check` is what keeps the index
 * fresh before this runs.
 *
 * Three rules the installer relies on:
 *
 *   - a theme is a module, so `--theme=boson` adds `Boson` and its closure,
 *     and `--themes=boson,griffe` ships both with one of them active;
 *   - an identity needs a place to live, so `Settings` (and its closure) is
 *     added when a deploy key or a non-kernel theme is chosen;
 *   - `Scratch` is the lifecycle fixture, not a choice.
 *
 * Usage:
 *   php bin/ops/sample-profile.php --list
 *   php bin/ops/sample-profile.php \
 *       [--modules=Blog,Pages|--all|--none] [--theme=boson] \
 *       [--themes=boson,griffe] \
 *       [--site-name=...] [--site-description=...] [--timezone=...] \
 *       [--admin-email=...] [--mail-from=...] [--locale=sk_SK] \
 *       [--root=<dir>] [--explain]
 *
 * Prints the overlay JSON on stdout. `--list` prints one tab-separated line
 * per catalogue entry: name, kind (`module` or `theme`), requires.
 */

/**
 * @return never
 */
function fail(string $message): void
{
    fwrite(STDERR, 'sample-profile: ' . $message . PHP_EOL);
    exit(1);
}

/**
 * @param list<string> $argv
 *
 * @return array<string, mixed>
 */
function options(array $argv): array
{
    $options = [
        'root' => dirname(__DIR__, 2),
        'modules' => null,
        'all' => false,
        'none' => false,
        ThemeResolver::THEME_SETTING => ThemeResolver::KERNEL_THEME,
        'themes' => '',
        'site_name' => '',
        'site_description' => '',
        'timezone' => '',
        'admin_email' => '',
        MailConfiguration::KEY_FROM => '',
        'locale' => '',
        'list' => false,
        'explain' => false,
    ];

    $valueOptions = [
        'root',
        'modules',
        ThemeResolver::THEME_SETTING,
        'themes',
        'site_name',
        'site_description',
        'timezone',
        'admin_email',
        MailConfiguration::KEY_FROM,
        'locale',
    ];
    $count = count($argv);

    for ($index = 0; $index < $count; $index++) {
        $argument = $argv[$index];

        if ('--help' === $argument || '-h' === $argument) {
            fwrite(STDOUT, <<<'TEXT'
Usage:
  php bin/ops/sample-profile.php --list
  php bin/ops/sample-profile.php [options]

Modules:
  --modules=Blog,Pages   the set to request (comma separated)
  --all                  every catalogue entry except Scratch
  --none                 no requested module (identity may still add Settings)
  --theme=boson          kernel or a theme module; a theme adds itself
  --themes=boson,griffe  the theme modules to ship; one of them is active
  --site-name=, --site-description=, --timezone=, --admin-email=,
  --mail-from=, --locale=  the identity, locale as ll_CC
  --root=<dir>           tree to read (default: this repository)
  --explain              print the added names to stderr
  --list                 print name, kind and requires, tab separated

TEXT);
            exit(0);
        }

        if ('--all' === $argument) {
            $options['all'] = true;

            continue;
        }

        if ('--none' === $argument) {
            $options['none'] = true;

            continue;
        }

        if ('--list' === $argument) {
            $options['list'] = true;

            continue;
        }

        if ('--explain' === $argument) {
            $options['explain'] = true;

            continue;
        }

        if (!str_starts_with($argument, '--')) {
            fail(sprintf('unknown argument: %s (see --help)', $argument));
        }

        $pair = explode('=', substr($argument, 2), 2);
        $key = str_replace('-', '_', $pair[0]);

        if (!array_key_exists($key, $options)) {
            fail(sprintf('unknown option: --%s (see --help)', $pair[0]));
        }

        if (in_array($key, $valueOptions, true)) {
            if (2 === count($pair)) {
                $options[$key] = $pair[1];
            } elseif ($index + 1 < $count) {
                $options[$key] = $argv[++$index];
            } else {
                fail(sprintf('option --%s needs a value', $pair[0]));
            }

            continue;
        }

        if (2 === count($pair)) {
            fail(sprintf('option --%s takes no value', $pair[0]));
        }

        $options[$key] = true;
    }

    return $options;
}

/**
 * @return array{schema_version: int, modules: array<string, array{source: string, requires: list<string>}>}
 */
function catalogue(string $root): array
{
    $path = $root . '/modules/catalogue.json';

    if (!is_file($path)) {
        fail(sprintf('no catalogue index at %s; run php bin/build/module-catalogue.php --write', $path));
    }

    $decoded = json_decode((string) file_get_contents($path), true);

    if (!is_array($decoded) || !isset($decoded['modules']) || !is_array($decoded['modules'])) {
        fail(sprintf('the catalogue index at %s is malformed', $path));
    }

    /** @var array<string, array{source: string, requires: list<string>}> $modules */
    $modules = [];

    foreach ($decoded['modules'] as $name => $entry) {
        if (!is_string($name) || !is_array($entry) || !isset($entry['source'], $entry['requires'])) {
            fail(sprintf('the catalogue index at %s carries an invalid entry', $path));
        }

        $requires = $entry['requires'];

        if (!is_array($requires) || !array_is_list($requires)) {
            fail(sprintf('the catalogue entry %s has no requires list', $name));
        }

        foreach ($requires as $dependency) {
            if (!is_string($dependency)) {
                fail(sprintf('the catalogue entry %s names a non-string dependency', $name));
            }
        }

        /** @var list<string> $requires */
        $modules[$name] = [
            'source' => (string) $entry['source'],
            'requires' => $requires,
        ];
    }

    return ['schema_version' => (int) ($decoded['schema_version'] ?? 0), 'modules' => $modules];
}

/**
 * @param array<string, array{source: string, requires: list<string>}> $catalogue
 */
function isTheme(array $catalogue, string $name): bool
{
    return str_starts_with($catalogue[$name]['source'] ?? '', 'modules/Themes/');
}

/**
 * @param array<string, array{source: string, requires: list<string>}> $catalogue
 *
 * @return list<string>
 */
function themeNames(array $catalogue): array
{
    $themes = [];

    foreach (array_keys($catalogue) as $name) {
        if (isTheme($catalogue, $name)) {
            $themes[] = strtolower($name);
        }
    }

    sort($themes);

    return $themes;
}

/**
 * The theme modules to ship, validated against the catalogue.
 *
 * A shipped theme is a module like any other, so the set goes through the same
 * closure; the only extra rule is that the active theme has to be one of them,
 * which the caller applies once it knows which one is active.
 *
 * @param array<string, mixed>                                         $options
 * @param array<string, array{source: string, requires: list<string>}> $catalogue
 *
 * @return list<string>
 */
function chosenThemes(array $options, array $catalogue): array
{
    $value = $options['themes'] ?? '';

    if (!is_string($value) || '' === trim($value)) {
        return [];
    }

    $known = themeNames($catalogue);
    $names = [];

    foreach (explode(',', $value) as $name) {
        $name = strtolower(trim($name));

        if ('' === $name) {
            continue;
        }

        if (ThemeResolver::KERNEL_THEME === $name) {
            fail('--themes lists theme modules; kernel is the absence of one, and it is active when no theme ships');
        }

        if (!in_array($name, $known, true)) {
            fail(sprintf('theme must be a catalogue theme (%s), got: %s', implode(', ', $known), $name));
        }

        if (in_array($name, $names, true)) {
            fail(sprintf('%s is named twice', $name));
        }

        $names[] = $name;
    }

    return $names;
}

/**
 * Expand requested names over the catalogue's `requires`, dependencies first.
 *
 * The visiting set turns a cycle into a refusal rather than infinite
 * recursion; the catalogue should never carry one, but a profile that names a
 * cycle must fail here instead of in `module:add` after a prune.
 *
 * @param array<string, array{source: string, requires: list<string>}> $catalogue
 * @param list<string>                                                 $requested
 *
 * @return array<string, true> the expanded set, name to true
 */
function expand(array $catalogue, array $requested): array
{
    /** @var array<string, true> $done */
    $done = [];
    /** @var array<string, true> $visiting */
    $visiting = [];
    /** @var list<string> $order */
    $order = [];

    $visit = function (string $name) use (&$visit, $catalogue, &$done, &$visiting, &$order): void {
        if (isset($done[$name])) {
            return;
        }

        if (isset($visiting[$name])) {
            $cycle = array_keys($visiting);
            $start = array_search($name, $cycle, true);
            $cycle = false === $start ? [$name] : array_slice($cycle, $start);
            $cycle[] = $name;

            fail('dependency cycle: ' . implode(' -> ', $cycle));
        }

        if (!isset($catalogue[$name])) {
            fail(sprintf('the catalogue does not carry %s', $name));
        }

        $visiting[$name] = true;

        try {
            foreach ($catalogue[$name]['requires'] as $dependency) {
                if (!isset($catalogue[$dependency])) {
                    fail(sprintf('%s requires %s, which the catalogue does not carry', $name, $dependency));
                }

                $visit($dependency);
            }
        } finally {
            unset($visiting[$name]);
        }

        $done[$name] = true;
        $order[] = $name;
    };

    foreach ($requested as $name) {
        $visit($name);
    }

    $set = array_fill_keys($order, true);
    ksort($set);

    return $set;
}

/**
 * @param list<string> $names
 *
 * @return list<string>
 */
function requestedNames(string $value, string $fixture): array
{
    $names = [];

    foreach (explode(',', $value) as $name) {
        $name = trim($name);

        if ('' === $name) {
            continue;
        }

        if ($fixture === $name) {
            fail(sprintf('%s is the lifecycle fixture, not a choice', $fixture));
        }

        if (!preg_match('/^[A-Z][A-Za-z0-9]*$/', $name)) {
            fail(sprintf('module names are PascalCase, got: %s', $name));
        }

        if (in_array($name, $names, true)) {
            fail(sprintf('%s is named twice', $name));
        }

        $names[] = $name;
    }

    return $names;
}

/**
 * @param array<string, mixed> $options
 *
 * @return list<string>
 */
function chosenModules(array $options, array $catalogue, string $fixture): array
{
    if (true === $options['all'] && null !== $options['modules']) {
        fail('choose --all or --modules, not both');
    }

    if (true === $options['none'] && (true === $options['all'] || null !== $options['modules'])) {
        fail('choose --none or a module set, not both');
    }

    if (true === $options['all']) {
        $names = array_values(array_filter(
            array_keys($catalogue),
            static fn (string $name): bool => $fixture !== $name,
        ));
    } elseif (is_string($options['modules'])) {
        $names = requestedNames($options['modules'], $fixture);
    } else {
        $names = [];
    }

    foreach ($names as $name) {
        if (!isset($catalogue[$name])) {
            fail(sprintf('the catalogue does not carry %s', $name));
        }
    }

    return $names;
}

/**
 * @param array<string, mixed> $options
 *
 * @return array<string, string>
 */
function identity(array $options): array
{
    $identity = [];

    foreach (['site_name', 'site_description', 'timezone', 'admin_email', MailConfiguration::KEY_FROM, 'locale'] as $key) {
        $value = $options[$key];

        if (!is_string($value) || '' === trim($value)) {
            continue;
        }

        $identity[$key] = trim($value);
    }

    foreach (['admin_email', MailConfiguration::KEY_FROM] as $key) {
        if (isset($identity[$key]) && false === filter_var($identity[$key], FILTER_VALIDATE_EMAIL)) {
            fail(sprintf('%s is not an e-mail address: %s', $key, $identity[$key]));
        }
    }

    if (isset($identity['locale']) && 1 !== preg_match('/^[a-z]{2}_[A-Z]{2}$/', $identity['locale'])) {
        fail(sprintf('locale must be ll_CC, got: %s', $identity['locale']));
    }

    if (isset($identity['timezone'])) {
        try {
            new \DateTimeZone($identity['timezone']);
        } catch (\Exception) {
            fail(sprintf('timezone is not a PHP timezone: %s', $identity['timezone']));
        }
    }

    return $identity;
}

$options = options(array_slice($argv, 1));
$root = rtrim((string) $options['root'], '/');
$root = realpath($root) ?: $root;

if (!is_dir($root)) {
    fail(sprintf('root does not exist: %s', $root));
}

$catalogue = catalogue($root);
$modules = $catalogue['modules'];

$fixture = '';

foreach ($modules as $name => $entry) {
    if ('modules/Scratch' === rtrim($entry['source'], '/')) {
        $fixture = $name;
    }
}

if (true === $options['list']) {
    foreach ($modules as $name => $entry) {
        if ($fixture === $name) {
            continue;
        }

        fwrite(
            STDOUT,
            $name . "\t" . (isTheme($modules, $name) ? ThemeResolver::THEME_SETTING : 'module') . "\t" . implode(',', $entry['requires']) . PHP_EOL,
        );
    }

    exit(0);
}

$requested = chosenModules($options, $modules, $fixture);
$theme = strtolower((string) $options[ThemeResolver::THEME_SETTING]);
$themes = chosenThemes($options, $modules);

if ([] !== $themes) {
    // The active theme is the one the site boots with; shipping a theme the
    // deploy does not name would be a slice nobody selects, so the two have to
    // agree instead of one silently winning.
    if (ThemeResolver::KERNEL_THEME === $theme || '' === $theme) {
        $theme = $themes[0];
    } elseif (!in_array($theme, $themes, true)) {
        fail(sprintf(
            '--theme=%s is not in --themes (%s); the active theme has to be one of the shipped ones',
            $theme,
            implode(', ', $themes),
        ));
    }
} elseif (ThemeResolver::KERNEL_THEME !== $theme) {
    if (!in_array($theme, themeNames($modules), true)) {
        fail(sprintf(
            'theme must be kernel or a catalogue theme (%s), got: %s',
            implode(', ', themeNames($modules)),
            $theme,
        ));
    }

    $themes = [$theme];
}

foreach ($themes as $shipped) {
    $themeModule = null;

    foreach (array_keys($modules) as $name) {
        if (isTheme($modules, $name) && strtolower($name) === $shipped) {
            $themeModule = $name;

            break;
        }
    }

    if (null === $themeModule) {
        fail(sprintf('the catalogue carries no theme module for %s', $shipped));
    }

    if (!in_array($themeModule, $requested, true)) {
        $requested[] = $themeModule;
    }
}

$identity = identity($options);

$settings = '';

foreach ($modules as $name => $entry) {
    if ('modules/Settings' === rtrim($entry['source'], '/')) {
        $settings = $name;
    }
}

if ([] !== $identity || ThemeResolver::KERNEL_THEME !== $theme) {
    if ('' === $settings) {
        fail('the catalogue carries no Settings module; the identity has nowhere to live');
    }

    if (!in_array($settings, $requested, true)) {
        $requested[] = $settings;
    }
}

// The wizard is the way into a panel that has no account yet, and it is
// useless without the module that owns the account. A set that carries Users
// therefore ships Setup: `--no-operator` and a shared host have no shell, and
// a panel nobody can enter is not an installation. The check runs on the
// EXPANDED set, because Users usually arrives through a dependency rather
// than through the request.
$users = '';
$setup = '';

foreach ($modules as $name => $entry) {
    $source = rtrim($entry['source'], '/');

    if ('modules/Users' === $source) {
        $users = $name;
    }

    if ('modules/Setup' === $source) {
        $setup = $name;
    }
}

$expanded = expand($modules, $requested);

if ('' !== $users && '' !== $setup && isset($expanded[$users]) && !isset($expanded[$setup])) {
    $requested[] = $setup;
    $expanded = expand($modules, $requested);
}

$names = array_keys($expanded);
sort($names);

$deploy = [ThemeResolver::THEME_SETTING => $theme];

foreach ($identity as $key => $value) {
    $deploy[$key] = $value;
}

$overlay = [
    'install_modules' => [] !== $names,
    'deploy' => $deploy,
    'migrate_before_tests' => in_array($settings, $names, true),
];

if ([] !== $names) {
    $overlay['modules'] = $names;
}

// The export prunes every theme this list does not name, and the module set
// alone cannot say which theme bundles and Frontend packages to keep: the
// slices are modules, their assets are not. The choice therefore travels as
// its own key, in the order the installer was given it.
if ([] !== $themes) {
    $overlay['themes'] = $themes;
}

if (true === $options['explain']) {
    $requestedSet = array_fill_keys($requested, true);
    $added = array_values(array_filter($names, static fn (string $name): bool => !isset($requestedSet[$name])));

    if ([] !== $themes) {
        fwrite(STDERR, sprintf(
            'sample-profile: shipping %s, active %s',
            implode(', ', array_map(ucfirst(...), $themes)),
            ucfirst($theme),
        ) . PHP_EOL);
    }

    if ([] !== $identity) {
        fwrite(STDERR, 'sample-profile: added Settings because an identity key is set' . PHP_EOL);
    } elseif (ThemeResolver::KERNEL_THEME !== $theme) {
        fwrite(STDERR, 'sample-profile: added Settings because the theme is stored there' . PHP_EOL);
    }

    if ('' !== $setup && isset($expanded[$setup])) {
        fwrite(STDERR, 'sample-profile: added Setup because the set carries Users, and the first account needs a surface' . PHP_EOL);
    }

    if ([] !== $added) {
        fwrite(STDERR, 'sample-profile: closure added ' . implode(', ', $added) . PHP_EOL);
    }
}

$json = json_encode($overlay, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

if (false === $json) {
    fail('the overlay could not be encoded as JSON');
}

fwrite(STDOUT, $json . PHP_EOL);
