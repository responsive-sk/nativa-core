<?php

declare(strict_types = 1);

namespace Modules\Setup\Tests;

use Modules\Database\Infrastructure\Persistence\PdoConnection;
use Modules\Setup\Application\Services\SetupState;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SetupStateTest — the guard, on a real SQLite file.
 *
 * The state is two facts and either one closes the wizard, so each case builds
 * only the fact it is about. A hand-built `users` table is enough here because
 * the question is "is there a row", and the migrator's full schema would test
 * the migrator rather than this service.
 */
final class SetupStateTest extends TestCase
{
    private string $tmpDir = '';

    private PDO $pdo;

    protected function setUp(): void
    {
        if (!is_dir(APP_BASE_PATH . '/src/Modules/Setup')) {
            $this->markTestSkipped('Setup is not installed — its classes autoload from src/Modules/ only.');
        }

        $this->tmpDir = sys_get_temp_dir() . '/nativa-setup-state-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir . '/storage/data', 0o775, true);

        $this->pdo = new PDO('sqlite:' . $this->tmpDir . '/storage/data/users.db');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    protected function tearDown(): void
    {
        if ('' !== $this->tmpDir && is_dir($this->tmpDir)) {
            foreach (glob($this->tmpDir . '/storage/data/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($this->tmpDir . '/storage/data');
            @rmdir($this->tmpDir);
        }
    }

    #[Test]
    public function anEmptyTreeIsOpen(): void
    {
        $state = $this->state();

        self::assertTrue($state->isOpen(), 'a tree with no schema is the case the wizard exists for.');
        self::assertFalse($state->hasAccount());
    }

    #[Test]
    public function anAccountClosesTheWizard(): void
    {
        $this->createUsers(1);

        $state = $this->state();

        self::assertTrue($state->hasAccount());
        self::assertFalse($state->isOpen());
    }

    #[Test]
    public function aLockClosesTheWizard(): void
    {
        file_put_contents($this->state()->lockPath(), '{"created_at":"2026-12-12T00:00:00+00:00","engine":"sqlite"}');

        self::assertFalse($this->state()->isOpen());
    }

    #[Test]
    public function aDeletedLockDoesNotReopenATreeWithAnAccount(): void
    {
        $this->createUsers(1);
        file_put_contents($this->state()->lockPath(), '{"created_at":"2026-12-12T00:00:00+00:00","engine":"sqlite"}');

        unlink($this->state()->lockPath());

        self::assertFalse(
            $this->state()->isOpen(),
            'the account is the real guard; the lock is only the second lock.',
        );
    }

    #[Test]
    public function anEmptyUsersTableIsNoAccount(): void
    {
        // The table exists and holds nothing: a migrated tree before the first
        // account. The wizard stays open, which is the whole point of the step.
        $this->createUsers(0);

        self::assertFalse($this->state()->hasAccount());
        self::assertTrue($this->state()->isOpen());
    }

    private function state(): SetupState
    {
        return new SetupState(new PdoConnection($this->pdo, 'users'), $this->tmpDir);
    }

    private function createUsers(int $rows): void
    {
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT)');

        for ($i = 1; $i <= $rows; ++$i) {
            $this->pdo->exec(sprintf("INSERT INTO users (email) VALUES ('user%d@example.test')", $i));
        }
    }
}
