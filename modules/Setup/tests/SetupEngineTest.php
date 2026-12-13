<?php

declare(strict_types = 1);

namespace Modules\Setup\Tests;

use InvalidArgumentException;
use Modules\Database\Infrastructure\Persistence\DatabaseConfigFile;
use Modules\Database\Infrastructure\Persistence\Driver;
use Modules\Setup\Application\Services\SetupEngine;
use PDOException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SetupEngineTest — the engine step, exercised without a database server.
 *
 * The probe is the one collaborator a test cannot run for real, so it is the
 * one constructor argument this class injects. Everything else is the writer
 * the panel already uses: the assertions read the file back through
 * `DatabaseConfigFile`, so a test cannot pass on a file shape the boot would
 * refuse.
 *
 * Engine names come from `Driver`, not from spelled literals: the enum owns
 * those values, and `NameOwnershipContractTest` counts a second spelling.
 *
 * The skipped-module guard is the module contract: `Modules\Setup` autoloads
 * from `src/Modules/` only, so a checkout with the catalogue and nothing
 * installed skips rather than fails.
 */
final class SetupEngineTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        if (!is_dir(APP_BASE_PATH . '/src/Modules/Setup')) {
            $this->markTestSkipped('Setup is not installed — its classes autoload from src/Modules/ only.');
        }

        $this->tmpDir = sys_get_temp_dir() . '/nativa-setup-engine-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o775, true);
    }

    protected function tearDown(): void
    {
        if ('' !== $this->tmpDir && is_dir($this->tmpDir)) {
            $this->remove($this->tmpDir);
        }
    }

    #[Test]
    public function aServerEngineNeedsItsDsn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(Driver::Pgsql->value . ' reads a server DSN');

        $this->engine()->choose(Driver::Pgsql->value, '', 'wizard');
    }

    #[Test]
    public function sqliteRefusesADsn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('takes no DSN');

        $this->engine()->choose(Driver::Sqlite->value, 'host=127.0.0.1', 'wizard');
    }

    #[Test]
    public function theMysqlAliasIsStoredAsMariaDb(): void
    {
        $choice = $this->engine()->choose('mysql', 'host=127.0.0.1;port=3306;dbname=nativa', 'wizard');

        self::assertSame(Driver::MariaDb, $choice->driver);
        self::assertSame('wizard', $choice->prefix);
        self::assertTrue($choice->isServer());
    }

    #[Test]
    public function anUnknownEngineIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not an engine this tree boots');

        $this->engine()->choose('mysqlcheck', '', 'wizard');
    }

    #[Test]
    public function aBlankPrefixIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must start with a lowercase letter');

        $this->engine()->choose(Driver::MariaDb->value, 'host=127.0.0.1;dbname=nativa', '');
    }

    #[Test]
    public function aMalformedPrefixIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must start with a lowercase letter');

        $this->engine()->choose(Driver::MariaDb->value, 'host=127.0.0.1;dbname=nativa', 'Nativa-1');
    }

    #[Test]
    public function sqliteNeedsNoPrefix(): void
    {
        // The form labels the prefix "server engines only", and the SQLite
        // answer writes no file, so the value never reaches a reader. Asking
        // for it would be a required answer nobody uses.
        $engine = $this->engine(0);

        foreach (['', 'Nativa-1'] as $prefix) {
            $choice = $engine->choose(Driver::Sqlite->value, '', $prefix);

            self::assertSame(Driver::Sqlite, $choice->driver);
        }

        $engine->apply($engine->choose(Driver::Sqlite->value, '', ''));

        self::assertNull(DatabaseConfigFile::read($this->tmpDir));
    }

    #[Test]
    public function aServerEngineLandsBeforeTheNextRequest(): void
    {
        $dsn = 'host=127.0.0.1;port=5432;dbname=nativa';
        $engine = $this->engine(0);

        $engine->apply($engine->choose(Driver::Pgsql->value, $dsn, 'sample'));

        // Read back through the loader the next request boots with, not through
        // this test's own idea of the file: the write is only worth anything if
        // the boot agrees with it.
        $file = DatabaseConfigFile::read($this->tmpDir);

        self::assertIsArray($file, 'the chosen server engine has to be written.');
        self::assertSame(Driver::Pgsql->value, $file['driver']);
        self::assertSame($dsn, $file['dsn']);
        self::assertSame('sample', $file['prefix']);
    }

    #[Test]
    public function aRefusedEngineWritesNothing(): void
    {
        $engine = $this->engine(0);

        // An empty DSN is refused before anything is probed.
        try {
            $engine->apply($engine->choose(Driver::Pgsql->value, '', 'wizard'));
            self::fail('a server engine without a DSN must not be written.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('needs one', $exception->getMessage());
        }

        self::assertNull(DatabaseConfigFile::read($this->tmpDir));

        // An unreachable DSN fails at the probe, after validation.
        $unreachable = new SetupEngine(
            $this->tmpDir,
            static function (Driver $driver, string $dsn, string $prefix): int {
                throw new PDOException('could not find driver');
            },
        );

        $choice = $unreachable->choose(Driver::MariaDb->value, 'host=127.0.0.1;dbname=nativa', 'wizard');

        try {
            $unreachable->apply($choice);
            self::fail('a target this process cannot reach must not be written.');
        } catch (PDOException) {
            self::assertNull(DatabaseConfigFile::read($this->tmpDir));
        }
    }

    #[Test]
    public function aTargetThatHoldsTablesIsRefused(): void
    {
        $engine = $this->engine(3);
        $choice = $engine->choose(Driver::Pgsql->value, 'host=127.0.0.1;port=5432;dbname=nativa', 'wizard');

        try {
            $engine->apply($choice);
            self::fail('a target with tables must not be adopted by a setup form.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('already holds 3 table(s)', $exception->getMessage());
            self::assertStringContainsString('"wizard"', $exception->getMessage(), 'the refusal names the prefix.');
        }

        self::assertNull(DatabaseConfigFile::read($this->tmpDir));
    }

    #[Test]
    public function sqliteWritesNoFile(): void
    {
        $engine = $this->engine(0);

        $engine->apply($engine->choose(Driver::Sqlite->value, '', 'wizard'));

        self::assertNull(
            DatabaseConfigFile::read($this->tmpDir),
            'SQLite is the kernel default, so the wizard must not write a decision nobody made.',
        );
    }

    #[Test]
    public function sqliteClearsAnEngineAnEarlierAttemptWrote(): void
    {
        // An operator who tries PostgreSQL, notices the wrong server, and comes
        // back to SQLite must not keep the file the first attempt wrote: the
        // next request would boot PostgreSQL while the form says sqlite.
        $engine = $this->engine(0);
        $engine->apply($engine->choose(Driver::Pgsql->value, 'host=127.0.0.1;port=5432;dbname=nativa', 'sample'));

        self::assertNotNull(DatabaseConfigFile::read($this->tmpDir), 'the server engine landed first.');

        $engine->apply($engine->choose(Driver::Sqlite->value, '', 'sample'));

        self::assertNull(
            DatabaseConfigFile::read($this->tmpDir),
            'choosing SQLite has to remove the file the earlier attempt wrote.',
        );
    }

    /**
     * @param int $tables how many tables the injected probe reports
     */
    private function engine(int $tables = 0): SetupEngine
    {
        return new SetupEngine(
            $this->tmpDir,
            static fn (Driver $driver, string $dsn, string $prefix): int => $tables,
        );
    }

    private function remove(string $path): void
    {
        foreach (scandir($path) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $full = $path . '/' . $entry;
            is_dir($full) ? $this->remove($full) : @unlink($full);
        }

        @rmdir($path);
    }
}
