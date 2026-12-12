<?php

declare(strict_types = 1);

namespace Tests\Support;

use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;

/**
 * AuditDatabase — a test that writes audit rows gets a log of its own.
 *
 * The audit log is append-only and belongs to the installation, so a test that
 * creates or edits a page leaves rows a moderator later reads as history. A
 * test that restored the count instead would still be deleting another
 * process's records; pointing `DB_AUDIT` at a temporary file is the only
 * answer that writes nothing to the operator's log.
 *
 * The trait carries `SqliteDatabase`: the engine has to be pinned or the temp
 * path is read as a PostgreSQL DSN. `releaseAuditDatabase()` removes the file
 * and returns the run's environment, so a skipped setUp leaves both alone.
 */
trait AuditDatabase
{
    use SqliteDatabase;

    private ?string $auditDatabase = null;

    protected function useAuditDatabase(): void
    {
        $this->pinSqliteDatabase();

        $file = tempnam(sys_get_temp_dir(), 'audit-');

        if (!is_string($file)) {
            throw new \RuntimeException('The audit log needs a database file of its own.');
        }

        $this->auditDatabase = $file;
        putenv('DB_AUDIT=' . $file);
        DatabaseConnectionManager::resetInstance();

        // The module's absence is the one case with no table to write, and the
        // service guards it; only the installed copy needs a schema. The FQCN
        // is inline behind the guard: Audit is optional, and an import would
        // fail the analyser on a kernel-only checkout.
        if (!class_exists(\Modules\Audit\Infrastructure\Persistence\Migrations\AuditDatabaseMigrator::class)) {
            return;
        }

        $quiet = new class () implements CliOutput {
            public function writeln(string $message): void
            {
            }
        };

        (new \Modules\Audit\Infrastructure\Persistence\Migrations\AuditDatabaseMigrator(
            new \PDO('sqlite:' . $file),
        ))->run($quiet);
    }

    protected function releaseAuditDatabase(): void
    {
        putenv('DB_AUDIT');
        DatabaseConnectionManager::resetInstance();

        if (null !== $this->auditDatabase && is_file($this->auditDatabase)) {
            unlink($this->auditDatabase);
        }

        $this->auditDatabase = null;

        $this->restoreDatabaseEnvironment();
    }
}
