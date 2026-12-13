<?php

declare(strict_types = 1);

namespace Modules\Setup\Application\Services;

use Closure;
use InvalidArgumentException;
use Modules\Database\Infrastructure\Persistence\DatabaseConfigFile;
use Modules\Database\Infrastructure\Persistence\DatabaseTargetProbe;
use Modules\Database\Infrastructure\Persistence\Driver;
use Modules\Setup\Application\DTOs\SetupEngineChoice;

/**
 * SetupEngine — the engine step of the first-run wizard.
 *
 * The rules are the ones `bin/build/install-sample.sh` already keeps in bash:
 * three engines, the `mysql` alias PDO reports for MariaDB, a DSN required for
 * a server engine and refused for SQLite, and a prefix a MariaDB database name
 * can be built from. This class is the runtime owner; the shell script keeps
 * its build-time copy, and `SetupEngineParityTest` refuses a copy that drifts.
 *
 * ## Why the probe runs before the write
 *
 * A written config is read at boot (`src/init.php` calls
 * `DatabaseConfigFile::load()`), so a DSN that does not connect would turn
 * every later request into a failure before routing, including the page that
 * would fix it. Probing first means the file only ever describes a target this
 * process reached.
 *
 * A target that already holds tables is refused rather than written. The
 * wizard creates a site, and adopting an existing database is a migration with
 * its own review, not a side effect of a setup form.
 */
final class SetupEngine
{
    /** @var Closure(Driver, string, string): int */
    private Closure $probe;

    /**
     * @param (callable(Driver, string, string): int)|null $probe how many tables
     *        the target already holds; injected so the test needs no server
     */
    public function __construct(
        private readonly string $basePath,
        ?callable $probe = null,
    ) {
        $this->probe = null === $probe
            ? static fn (Driver $driver, string $dsn, string $prefix): int => DatabaseTargetProbe::tables($driver, $dsn, $prefix)
            : $probe(...);
    }

    /**
     * Validate the submitted engine without touching the tree.
     *
     * @throws InvalidArgumentException when a value is not usable
     */
    public function choose(string $engine, string $dsn, string $prefix): SetupEngineChoice
    {
        $engine = strtolower(trim($engine));

        // PDO reports MariaDB as `mysql`, so the form's alias has to name the
        // same engine the writer would store.
        if ('mysql' === $engine) {
            $engine = Driver::MariaDb->value;
        }

        try {
            $driver = Driver::fromName($engine);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException(sprintf(
                '"%s" is not an engine this tree boots; pass sqlite, pgsql or mariadb.',
                '' === $engine ? 'the empty engine' : $engine,
            ));
        }

        $dsn = trim($dsn);
        $prefix = trim($prefix);

        if (Driver::Sqlite === $driver && '' !== $dsn) {
            throw new InvalidArgumentException(
                'sqlite reads one file per module from storage/data/ and takes no DSN.',
            );
        }

        if (Driver::Sqlite !== $driver && '' === $dsn) {
            throw new InvalidArgumentException(sprintf(
                '%s reads a server DSN; the engine step needs one before the tree can boot it.',
                $driver->value,
            ));
        }

        // The prefix names a MariaDB database and nothing else. SQLite reads
        // one file per module from storage/data/, and the SQLite answer writes
        // no config file at all, so a prefix there is a value no reader would
        // ever see; refusing an empty one would ask the operator a question
        // whose answer is discarded. The form labels the field "server engines
        // only" for the same reason, and `DatabaseConfigFile::prefix()` is the
        // owner of the rule a server engine has to satisfy.
        if (Driver::Sqlite !== $driver && 1 !== preg_match('/^[a-z][a-z0-9_]*$/', $prefix)) {
            throw new InvalidArgumentException(sprintf(
                'the prefix must start with a lowercase letter and contain only a-z, 0-9 and _ (got "%s").',
                $prefix,
            ));
        }

        return new SetupEngineChoice($driver, $dsn, $prefix);
    }

    /**
     * Probe, then write. SQLite writes nothing, because absence is the kernel
     * default and a stored file would be a decision nobody made.
     *
     * "Writes nothing" is not enough on its own: an operator who tried a server
     * engine first and then came back to SQLite would leave that server's file
     * behind, and the next request would boot the engine they just abandoned.
     * So the SQLite answer clears the file instead of ignoring it, and the
     * absence the kernel already reads becomes the answer the operator gave.
     *
     * @throws InvalidArgumentException when the target already holds tables
     * @throws \RuntimeException        when the file cannot be written
     */
    public function apply(SetupEngineChoice $choice): void
    {
        if (!$choice->isServer()) {
            DatabaseConfigFile::remove($this->basePath);

            return;
        }

        $tables = ($this->probe)($choice->driver, $choice->dsn, $choice->prefix);

        if (0 !== $tables) {
            throw new InvalidArgumentException(sprintf(
                'the %s target already holds %d table(s) under "%s". '
                . 'The wizard creates a site; it does not adopt a database. '
                . 'Name an empty database or another prefix.',
                $choice->driver->value,
                $tables,
                $choice->prefix,
            ));
        }

        DatabaseConfigFile::write(
            $this->basePath,
            $choice->driver->value,
            $choice->dsn,
            $choice->prefix,
        );
    }
}
