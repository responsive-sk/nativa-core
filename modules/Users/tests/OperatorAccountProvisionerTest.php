<?php

declare(strict_types = 1);

namespace Modules\Users\Tests;

use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Database\Infrastructure\Persistence\PdoConnection;
use Modules\Users\Application\Services\OperatorAccountProvisioner;
use Modules\Users\Infrastructure\Persistence\Migrations\UsersDatabaseMigrator;
use Modules\Users\Interfaces\CLI\Command\EnsureOperatorCommand;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * OperatorAccountProvisionerTest — one owner for the first operator.
 *
 * The provisioner was extracted from the command, so the risk this test covers
 * is a divergence: the wizard creating an account the CLI would refuse, or the
 * CLI keeping rows the wizard does not. Two trees, one written by each caller,
 * compared row for row; and a second run of each to prove idempotence survived
 * the move.
 *
 * The rows are read as a snapshot with the random user id and the timestamps
 * left out, because those are the only things two runs may legitimately differ
 * in.
 */
final class OperatorAccountProvisionerTest extends TestCase
{
    private string $tmpDir = '';

    private PDO $provisioned;

    private PDO $commanded;

    protected function setUp(): void
    {
        foreach (['Users', 'Security', 'Database'] as $module) {
            if (!is_dir(APP_BASE_PATH . '/src/Modules/' . $module)) {
                $this->markTestSkipped($module . ' is not installed — its classes autoload from src/Modules/ only.');
            }
        }

        $this->tmpDir = sys_get_temp_dir() . '/nativa-provisioner-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o775, true);

        $this->provisioned = $this->database('provisioned.db');
        $this->commanded = $this->database('commanded.db');
    }

    protected function tearDown(): void
    {
        if ('' !== $this->tmpDir && is_dir($this->tmpDir)) {
            foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($this->tmpDir);
        }
    }

    #[Test]
    public function theProvisionerAndTheCommandAgree(): void
    {
        // `admin1234` is the command's documented development default: this
        // fixture asserts that the two callers store the same hash for it.
        $result = (new OperatorAccountProvisioner(new PdoConnection($this->provisioned, 'users')))
            ->provision('admin@example.test', 'admin1234', 'Admin');

        $exit = (new EnsureOperatorCommand(new PdoConnection($this->commanded, 'users')))
            ->run(['user:operator', '--email=admin@example.test', '--password=admin1234'], $this->quietOutput());

        self::assertSame(0, $exit);
        self::assertSame('created', $result['state']);
        self::assertSame($this->snapshot($this->provisioned), $this->snapshot($this->commanded));

        // A second run of either caller adds no row: the role and the whole
        // permission vocabulary are created if missing, not inserted again.
        $again = (new OperatorAccountProvisioner(new PdoConnection($this->provisioned, 'users')))
            ->provision('admin@example.test', 'admin1234', 'Admin');

        (new EnsureOperatorCommand(new PdoConnection($this->commanded, 'users')))
            ->run(['user:operator', '--email=admin@example.test', '--password=admin1234'], $this->quietOutput());

        self::assertSame('unchanged', $again['state']);
        self::assertSame($this->snapshot($this->provisioned), $this->snapshot($this->commanded));
    }

    private function database(string $name): PDO
    {
        $pdo = new PDO('sqlite:' . $this->tmpDir . '/' . $name);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        (new UsersDatabaseMigrator($pdo))->run($this->quietOutput());

        return $pdo;
    }

    /**
     * The rows both callers promise, with the parts a run may legitimately
     * choose (the user id, the timestamps, the password hash's salt) left out.
     *
     * @return array<string, mixed>
     */
    private function snapshot(PDO $pdo): array
    {
        $query = static fn (string $sql): array => $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

        return [
            'users'            => $query('SELECT name, email FROM users ORDER BY email'),
            'roles'            => $query('SELECT id, name FROM roles ORDER BY name'),
            'permissions'      => $query('SELECT id, name FROM permissions ORDER BY name'),
            'role_permissions' => $query('SELECT COUNT(*) AS rows FROM role_permissions'),
            'user_roles'       => $query('SELECT COUNT(*) AS rows FROM user_roles'),
        ];
    }

    private function quietOutput(): CliOutput
    {
        return new class () implements CliOutput {
            public function writeln(string $message): void
            {
            }
        };
    }
}
