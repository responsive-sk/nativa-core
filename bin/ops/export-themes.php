#!/usr/bin/env php
<?php

declare(strict_types = 1);

/*
 * export-themes.php: prune the theme slices a profile does not ship.
 *
 * A profile names the themes it ships in `themes`. Everything else the tree
 * carries for a theme goes with it: the catalogue slice, the bundle the layout
 * would link and the Frontend package that builds it. Before this script the
 * three lists were written by hand in `prune.txt`, one line per theme, and the
 * copy drifted: a profile listed five of the seven slices the catalogue prune
 * had already removed, and pruned one package whose theme it kept.
 *
 * The catalogue index is NOT rebuilt here: the exporter does that right after
 * this step, so the index and the tree describe the same set, in that order.
 *
 * The active theme is checked against the selection because a tree that boots
 * with a theme it does not carry would fall back to the kernel silently.
 *
 * Usage:
 *   php bin/ops/export-themes.php --root=<dir> --themes=boson,griffe --active=boson
 *
 * Prints the number of paths it removed, or exits 1 with the refusal.
 */

/**
 * @return never
 */
function fail(string $message): void
{
    fwrite(STDERR, 'export-themes: ' . $message . PHP_EOL);
    exit(1);
}

/**
 * @param list<string> $argv
 *
 * @return array{root: string, themes: string, active: string}
 */
function options(array $argv): array
{
    $options = [
        'root'   => '',
        'themes' => '',
        'active' => '',
    ];

    foreach (array_slice($argv, 1) as $argument) {
        if ('--help' === $argument || '-h' === $argument) {
            fwrite(STDOUT, <<<'TEXT'
Usage: php bin/ops/export-themes.php --root=<dir> --themes=<a,b> --active=<theme>

Removes every theme the list does not name: modules/Themes/<Name>,
public/dist/<name> and Frontend/packages/<name>, plus the installed copies
under src/Modules/Themes/ when the tree carries them. The exporter rebuilds
the catalogue index afterwards.

TEXT);
            exit(0);
        }

        if (!str_starts_with($argument, '--')) {
            fail(sprintf('unknown argument: %s (see --help)', $argument));
        }

        $pair = explode('=', substr($argument, 2), 2);

        if (1 === count($pair)) {
            fail(sprintf('option --%s needs a value', $pair[0]));
        }

        if (!array_key_exists($pair[0], $options)) {
            fail(sprintf('unknown option: --%s (see --help)', $pair[0]));
        }

        $options[$pair[0]] = $pair[1];
    }

    return $options;
}

/**
 * Remove a directory with its contents.
 */
function removeTree(string $directory): void
{
    $items = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        if ($item->isDir() && !$item->isLink()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }

    rmdir($directory);
}

$options = options($argv);
$root = rtrim($options['root'], '/');

if ('' === $root || !is_dir($root)) {
    fail('--root must name the tree the exporter assembled');
}

$cataloguePath = $root . '/modules/catalogue.json';

if (!is_file($cataloguePath)) {
    fail(sprintf('%s carries no module catalogue; the selection cannot be read', $root));
}

$catalogue = json_decode((string) file_get_contents($cataloguePath), true, 512, JSON_THROW_ON_ERROR);

if (!is_array($catalogue) || !is_array($catalogue['modules'] ?? null)) {
    fail(sprintf('%s is malformed', $cataloguePath));
}

/** @var array<string, string> $available lowercase theme name => module name */
$available = [];

foreach ($catalogue['modules'] as $name => $entry) {
    $source = (string) ($entry['source'] ?? '');

    if (str_starts_with($source, 'modules/Themes/')) {
        $available[strtolower((string) $name)] = (string) $name;
    }
}

$selected = [];

foreach (explode(',', $options['themes']) as $theme) {
    $theme = trim($theme);

    if ('' === $theme) {
        continue;
    }

    if (!isset($available[$theme])) {
        fail(sprintf(
            'the catalogue ships no theme %s; it carries: %s',
            $theme,
            [] === $available ? 'none' : implode(', ', array_keys($available)),
        ));
    }

    if (in_array($theme, $selected, true)) {
        fail(sprintf('%s is named twice', $theme));
    }

    $selected[] = $theme;
}

if ([] === $selected) {
    fail('--themes names no theme; a profile without a selection ships the whole catalogue');
}

$active = $options['active'];

if ('' === $active) {
    fail('--active names the theme the tree boots with');
}

if (!in_array($active, $selected, true)) {
    fail(sprintf(
        'the active theme %s is not in --themes (%s); the tree cannot boot a theme it does not carry',
        $active,
        implode(', ', $selected),
    ));
}

$removed = 0;

foreach ($available as $theme => $module) {
    if (in_array($theme, $selected, true)) {
        continue;
    }

    foreach (['modules/Themes/' . $module, 'src/Modules/Themes/' . $module, 'public/dist/' . $theme, 'Frontend/packages/' . $theme] as $path) {
        $absolute = $root . '/' . $path;

        if (!is_dir($absolute)) {
            continue;
        }

        removeTree($absolute);
        $removed++;
    }
}

printf("    %d path(s) pruned for the %d theme(s) the profile does not ship\n", $removed, count($available) - count($selected));
