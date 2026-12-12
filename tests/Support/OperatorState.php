<?php

declare(strict_types = 1);

namespace Tests\Support;

/**
 * OperatorState — the install's own storage, measured around a test run.
 *
 * `storage/data`, `storage/cache`, `storage/uploads`, `storage/pages` and
 * `storage/backups` are the operator's state: the databases an editor wrote,
 * the uploads a reader depends on, the pages outside git. A test that writes
 * them is a test whose result depends on, and outlives, the machine it ran on.
 *
 * `logs` and `sessions` are deliberately absent: a request and a PHP error
 * write both by design, so their movement says nothing about a leaked
 * database row. SQLite's `-wal`, `-shm` and `-journal` sidecars are absent for
 * the same reason: opening a database creates them, and a read leaves a
 * different one behind without writing a row. Every other file is hashed,
 * including files the run creates, because a new database is a write like any
 * other.
 *
 * The snapshot is taken once in `tests/bootstrap.php`, before any test has
 * run, and compared in a shutdown function. A difference fails the process,
 * so `composer test` and the CI job that runs it report it.
 */
final class OperatorState
{
    /** @var array<string, string>|null */
    private static ?array $before = null;

    private static ?string $running = null;

    /**
     * The trees the guard watches. A method rather than a constant because the
     * name-ownership ledger counts declarations, and a guard is not a reason to
     * raise that ceiling.
     *
     * @return list<string>
     */
    public static function directories(): array
    {
        return ['data', 'cache', 'uploads', 'pages', 'backups'];
    }

    /**
     * Hashes every file under the watched trees, keyed by path from the
     * project root: `storage/data/blog.db` → `hash`.
     *
     * @param list<string>|null $directories
     *
     * @return array<string, string>
     */
    public static function snapshot(?array $directories = null, string $base = APP_BASE_PATH): array
    {
        $directories ??= self::directories();
        $files = [];

        foreach ($directories as $directory) {
            $root = $base . '/storage/' . $directory;

            if (!is_dir($root)) {
                continue;
            }

            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            );

            foreach ($entries as $entry) {
                if (!$entry instanceof \SplFileInfo || !$entry->isFile()) {
                    continue;
                }

                if (1 === preg_match('#\.db-(?:wal|shm|journal)$#', $entry->getFilename())) {
                    continue;
                }

                $path = substr($entry->getPathname(), \strlen($base) + 1);
                $hash = md5_file($entry->getPathname());

                // An unreadable file is still a file the run may have touched;
                // hashing it as unreadable keeps a permission flip visible.
                $files[$path] = false === $hash ? 'unreadable' : $hash;
            }
        }

        ksort($files);

        return $files;
    }

    /**
     * The files that differ between two snapshots, in the vocabulary the
     * failure prints. Order is stable because each snapshot is sorted.
     *
     * @param array<string, string> $before
     * @param array<string, string> $after
     *
     * @return list<string>
     */
    public static function changes(array $before, array $after): array
    {
        $changes = [];

        foreach ($before as $path => $hash) {
            if (!array_key_exists($path, $after)) {
                $changes[] = 'deleted: ' . $path;
            } elseif ($after[$path] !== $hash) {
                $changes[] = 'changed: ' . $path;
            }
        }

        foreach (array_keys($after) as $path) {
            if (!array_key_exists($path, $before)) {
                $changes[] = 'created: ' . $path;
            }
        }

        return $changes;
    }

    public static function watch(): void
    {
        self::$before = self::snapshot();
    }

    /**
     * The test PHPUnit started last. The extension in `phpunit.xml` writes it
     * before every test body, so a leaked write can name the test whose
     * `setUp()`, body or `tearDown()` produced it instead of sending the
     * reader through the suite by hand.
     */
    public static function running(string $test): void
    {
        self::$running = $test;
    }

    public static function current(): ?string
    {
        return self::$running;
    }

    /**
     * @return list<string>
     */
    public static function leaked(): array
    {
        if (null === self::$before) {
            return [];
        }

        return self::changes(self::$before, self::snapshot());
    }
}
