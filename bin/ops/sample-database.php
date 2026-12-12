#!/usr/bin/env php
<?php

declare(strict_types = 1);

use Modules\Database\Infrastructure\Persistence\DatabaseConfigFile;
use Modules\Database\Infrastructure\Persistence\Driver;

require_once __DIR__ . '/../../src/Modules/Database/Infrastructure/Persistence/Driver.php';
require_once __DIR__ . '/../../src/Modules/Database/Infrastructure/Persistence/DatabaseConfigFile.php';

/*
 * sample-database.php: record the engine the installer chose for a new tree.
 *
 * The installer assembles a fresh export from a commit, so the engine is not
 * copied from this checkout: it is written into the new tree's
 * `storage/config/database.json`, which `DatabaseConfigFile` reads at boot and
 * fills `Env` with as a fallback. The write, the validation and the file mode
 * live in that class; this script only turns four flags into its arguments, the
 * same split `sample-profile.php` keeps for the overlay.
 *
 * SQLite is the kernel's default, so an empty DSN is not written at all: a
 * stored empty string would read as a half-configured server engine.
 *
 * Usage:
 *   php bin/ops/sample-database.php --root=<dir> --driver=<sqlite|pgsql|mariadb> \
 *       [--dsn=<dsn>] [--prefix=<prefix>]
 *
 * Prints the relative path it wrote, or exits 1 with the refusal.
 */

/**
 * @return never
 */
function fail(string $message): void
{
    fwrite(STDERR, 'sample-database: ' . $message . PHP_EOL);
    exit(1);
}

/**
 * @param list<string> $argv
 *
 * @return array{root: string, driver: string, dsn: string, prefix: string}
 */
function options(array $argv): array
{
    $options = [
        'root'   => '',
        'driver' => '',
        'dsn'    => '',
        'prefix' => 'nativa',
    ];

    foreach (array_slice($argv, 1) as $argument) {
        if ('--help' === $argument || '-h' === $argument) {
            fwrite(STDOUT, <<<'TEXT'
Usage: php bin/ops/sample-database.php --root=<dir> --driver=<sqlite|pgsql|mariadb> [--dsn=<dsn>] [--prefix=<prefix>]

Writes storage/config/database.json into <dir> through DatabaseConfigFile.
The prefix is required for MariaDB and ignored by the other drivers; SQLite
takes no DSN.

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

        $key = str_replace('-', '_', $pair[0]);

        if (!array_key_exists($key, $options)) {
            fail(sprintf('unknown option: --%s (see --help)', $pair[0]));
        }

        $options[$key] = $pair[1];
    }

    return $options;
}

$options = options($argv);
$root = rtrim($options['root'], '/');

if ('' === $root || !is_dir($root)) {
    fail('--root must name the tree the installer assembled');
}

if ('' === $options['driver']) {
    fail('--driver names the engine: ' . implode(', ', array_map(
        static fn (Driver $driver): string => $driver->value,
        Driver::cases(),
    )));
}

try {
    DatabaseConfigFile::write($root, $options['driver'], $options['dsn'], $options['prefix']);
} catch (\Throwable $exception) {
    fail($exception->getMessage());
}

fwrite(STDOUT, DatabaseConfigFile::relativePath() . PHP_EOL);
