#!/usr/bin/env php
<?php

declare(strict_types = 1);

use Modules\Core\Interfaces\HTTP\ThemeResolver;
use Modules\Settings\Application\Mail\MailConfiguration;

require_once __DIR__ . '/../../src/Modules/Core/Interfaces/HTTP/ThemeResolver.php';
require_once __DIR__ . '/../../modules/Settings/Application/Mail/MailConfiguration.php';

/*
 * export-profile-overlay.php: merge the installer's choice over a committed
 * export profile.
 *
 * The exporter reads a profile from the commit it exports, so a profile edited
 * in the working tree is invisible to it by design. The installer still needs
 * to choose a module set and an identity, so it writes the choice as a separate
 * JSON object and names it with `--profile-overlay`. This script owns the
 * merge and the allow-list, which is the one place the overlay vocabulary is
 * defined:
 *
 *   install_modules, modules, themes, deploy, migrate_before_tests
 *
 * Everything else belongs to the committed profile: the slug, the marker, the
 * source, the required paths and the prune lists. A credential is never an
 * overlay key, and `mail_api_key` is refused by name rather than by absence.
 *
 * Usage:
 *   php bin/ops/export-profile-overlay.php \
 *       --base=<profile.json> --overlay=<overlay.json>
 *
 * Prints the merged profile as JSON on stdout; exits 1 on a refusal.
 */

/**
 * @return never
 */
function fail(string $message): void
{
    fwrite(STDERR, 'export-profile-overlay: ' . $message . PHP_EOL);
    exit(1);
}

/**
 * @param list<string> $argv
 *
 * @return array<string, string>
 */
function options(array $argv): array
{
    $options = [];

    foreach ($argv as $argument) {
        if ('--help' === $argument || '-h' === $argument) {
            fwrite(STDOUT, <<<'TEXT'
Usage: php bin/ops/export-profile-overlay.php --base=<profile.json> --overlay=<overlay.json>

Merges the overlay keys install_modules, modules, themes, deploy and
migrate_before_tests over a committed export profile. Prints the merged
profile as JSON. Exits 1 on any other key, a credential, an install
without a module list, or a theme selection without an install.

TEXT);
            exit(0);
        }

        if (!str_starts_with($argument, '--')) {
            fail(sprintf('unknown argument: %s (see --help)', $argument));
        }

        $pair = explode('=', substr($argument, 2), 2);

        if (2 !== count($pair)) {
            fail(sprintf('option --%s needs a value', $pair[0]));
        }

        $options[$pair[0]] = $pair[1];
    }

    foreach (['base', 'overlay'] as $required) {
        if (!isset($options[$required]) || '' === $options[$required]) {
            fail(sprintf('missing --%s=<path>', $required));
        }
    }

    return $options;
}

/**
 * @return array<string, mixed>
 */
function readObject(string $path, string $label): array
{
    if (!is_file($path) || !is_readable($path)) {
        fail(sprintf('cannot read the %s at %s', $label, $path));
    }

    $contents = (string) file_get_contents($path);
    $decoded = json_decode($contents, true);

    if (!is_array($decoded) || array_is_list($decoded)) {
        fail(sprintf('the %s at %s is not a JSON object', $label, $path));
    }

    return $decoded;
}

/**
 * @param mixed $modules
 *
 * @return list<string>
 */
function moduleList(mixed $modules): array
{
    if (!is_array($modules) || !array_is_list($modules)) {
        fail('modules must be a JSON list');
    }

    $names = [];

    foreach ($modules as $module) {
        if (!is_string($module) || 1 !== preg_match('/^[A-Z][A-Za-z0-9]*$/', $module)) {
            fail('every module name must be PascalCase, got: ' . json_encode($module));
        }

        if (in_array($module, $names, true)) {
            fail(sprintf('the module list names %s twice', $module));
        }

        $names[] = $module;
    }

    return $names;
}

$options = options(array_slice($argv, 1));
$base = readObject($options['base'], 'base profile');
$overlay = readObject($options['overlay'], 'overlay');

$overlayKeys = ['install_modules', 'modules', 'themes', 'deploy', 'migrate_before_tests'];
$unknown = array_values(array_diff(array_keys($overlay), $overlayKeys));

if ([] !== $unknown) {
    fail('the overlay may not change: ' . implode(', ', $unknown));
}

$merged = $base;
$modules = $base['modules'] ?? [];

if (array_key_exists('install_modules', $overlay)) {
    if (!is_bool($overlay['install_modules'])) {
        fail('install_modules must be a boolean');
    }

    $merged['install_modules'] = $overlay['install_modules'];
}

if (array_key_exists('modules', $overlay)) {
    $modules = moduleList($overlay['modules']);
    $merged['modules'] = $modules;
}

if (array_key_exists('themes', $overlay)) {
    if (!is_array($overlay['themes']) || !array_is_list($overlay['themes'])) {
        fail('themes must be a JSON list');
    }

    $themes = [];

    foreach ($overlay['themes'] as $theme) {
        if (!is_string($theme) || 1 !== preg_match('/^[a-z][a-z0-9]*$/', $theme)) {
            fail('every theme name must be a lowercase catalogue theme name, got: ' . json_encode($theme));
        }

        if (in_array($theme, $themes, true)) {
            fail(sprintf('the theme list names %s twice', $theme));
        }

        $themes[] = $theme;
    }

    if ([] === $themes) {
        fail('themes names no theme; leave the key out to keep the base profile');
    }

    $merged['themes'] = $themes;
}

if (array_key_exists('migrate_before_tests', $overlay)) {
    if (!is_bool($overlay['migrate_before_tests'])) {
        fail('migrate_before_tests must be a boolean');
    }

    $merged['migrate_before_tests'] = $overlay['migrate_before_tests'];
}

if (array_key_exists('deploy', $overlay)) {
    if (!is_array($overlay['deploy']) || array_is_list($overlay['deploy'])) {
        fail('deploy must be a JSON object');
    }

    $baseDeploy = $base['deploy'] ?? null;

    if (!is_array($baseDeploy)) {
        fail('the base profile has no deploy object to merge onto');
    }

    // The deploy keys the exporter's config/deploy.php generator accepts.
    // `locale` is here because the Settings migrator seeds it; the exporter's
    // own list is built from the same names.
    $deployKeys = [
        ThemeResolver::THEME_SETTING,
        'site_name',
        'site_description',
        'timezone',
        'admin_email',
        MailConfiguration::KEY_TRANSPORT,
        MailConfiguration::KEY_FROM,
        MailConfiguration::KEY_SENDMAIL_PATH,
        MailConfiguration::KEY_API_URL,
        'locale',
    ];

    foreach (array_keys($overlay['deploy']) as $key) {
        if (MailConfiguration::KEY_API_KEY === $key) {
            fail('mail_api_key is a credential and is not a deploy key; set it in Mark Settings after the build');
        }

        if (!in_array($key, $deployKeys, true)) {
            fail(sprintf('deploy key %s is not one the exporter writes', $key));
        }

        if (!is_string($overlay['deploy'][$key])) {
            fail(sprintf('deploy.%s must be a string', $key));
        }
    }

    $merged['deploy'] = array_replace($baseDeploy, $overlay['deploy']);
}

if (true === ($merged['install_modules'] ?? false) && [] === ($merged['modules'] ?? [])) {
    fail('install_modules is true but the overlay names no modules');
}

if (false === ($merged['install_modules'] ?? false) && [] !== ($merged['modules'] ?? [])) {
    fail('the overlay names modules but does not install them');
}

if (true !== ($merged['install_modules'] ?? false) && [] !== ($merged['themes'] ?? [])) {
    fail('the overlay ships themes but does not install them');
}

$json = json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

if (false === $json) {
    fail('the merged profile could not be encoded as JSON');
}

fwrite(STDOUT, $json . PHP_EOL);
