<?php

declare(strict_types = 1);

namespace Modules\Setup\Tests;

use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Core\Interfaces\HTTP\Middleware\CsrfMiddleware;
use Modules\Database\Infrastructure\Persistence\Driver;
use Modules\Database\Infrastructure\Persistence\PdoConnection;
use Modules\Settings\Infrastructure\Persistence\Migrations\SettingsDatabaseMigrator;
use Modules\Setup\Application\Services\SetupEngine;
use Modules\Setup\Application\Services\SetupIdentity;
use Modules\Setup\Application\Services\SetupState;
use Modules\Setup\Interfaces\HTTP\Actions\SetupAction;
use Modules\Users\Application\Services\OperatorAccountProvisioner;
use Modules\Users\Infrastructure\Persistence\Migrations\UsersDatabaseMigrator;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SetupMigrateTest — the account step migrates before it writes.
 *
 * The other Setup cases pre-create the schema, which is what a tree that
 * answered a request already has. This one starts from two empty database
 * files: no `users`, no `settings`, nothing. The action's migrate hook is the
 * action's own hook, wired to the module migrators, and it asserts from inside
 * that the settings table does not exist yet. If the identity write ever ran
 * first, the INSERT would throw and the 303 below could not happen.
 */
final class SetupMigrateTest extends TestCase
{
    private string $tmpDir = '';

    private PDO $users;

    private PDO $config;

    private string $token = '';

    protected function setUp(): void
    {
        foreach (['Setup', 'Users', 'Settings', 'Database'] as $module) {
            if (!is_dir(APP_BASE_PATH . '/src/Modules/' . $module)) {
                $this->markTestSkipped($module . ' is not installed — its classes autoload from src/Modules/ only.');
            }
        }

        $this->tmpDir = sys_get_temp_dir() . '/nativa-setup-migrate-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir . '/storage/data', 0o775, true);
        mkdir($this->tmpDir . '/storage/config', 0o775, true);

        $this->users = $this->emptyDatabase('users.db');
        $this->config = $this->emptyDatabase('config.db');

        $_SESSION = [];
        $this->token = CsrfMiddleware::token();
    }

    protected function tearDown(): void
    {
        if ('' === $this->tmpDir || !is_dir($this->tmpDir)) {
            return;
        }

        foreach (['/storage/data', '/storage/config', '/storage'] as $dir) {
            foreach (glob($this->tmpDir . $dir . '/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($this->tmpDir . $dir);
        }

        @rmdir($this->tmpDir);
    }

    #[Test]
    public function aFreshTreeIsMigratedBeforeTheSettingIsWritten(): void
    {
        $_SESSION['setup_engine'] = Driver::Sqlite->value;

        $fresh = true;

        $action = new SetupAction(
            state: new SetupState(new PdoConnection($this->users, 'users'), $this->tmpDir),
            engine: new SetupEngine($this->tmpDir, static fn (): int => 0),
            identity: new SetupIdentity(new PdoConnection($this->config, 'config')),
            provisioner: new OperatorAccountProvisioner(new PdoConnection($this->users, 'users')),
            migrate: function () use (&$fresh): void {
                $fresh = 0 === $this->tableCount($this->config, 'settings')
                    && 0 === $this->tableCount($this->users, 'users');

                (new UsersDatabaseMigrator($this->users))->run($this->quiet());
                (new SettingsDatabaseMigrator($this->config))->run($this->quiet());
            },
            basePath: $this->tmpDir,
        );

        $response = $action->account(\Modules\Core\Infrastructure\Http\Request::create('POST', '/setup/account', body: [
            '_token'           => $this->token,
            'site_name'        => 'Example site',
            'site_description' => 'A site built by the wizard.',
            'timezone'         => 'Europe/Bratislava',
            'locale'           => 'sk_SK',
            'admin_email'      => 'admin@example.test',
            'mail_from'        => 'no-reply@example.test',
            'name'             => 'Admin',
            'email'            => 'admin@example.test',
            'password'         => str_repeat('a', 12),
        ]));

        self::assertSame(303, $response->getStatusCode());
        self::assertTrue($fresh, 'the migrate hook must run on a tree with no schema at all.');
        self::assertSame(1, $this->tableCount($this->config, 'settings'), 'the settings table exists after the run.');
        self::assertSame('Example site', (string) $this->config->query("SELECT setting_value FROM settings WHERE setting_key = 'site_name'")->fetchColumn());
        self::assertSame(1, (int) $this->users->query('SELECT COUNT(*) FROM users')->fetchColumn());
        self::assertFileExists($this->tmpDir . '/storage/data/setup.lock');
    }

    private function emptyDatabase(string $name): PDO
    {
        $pdo = new PDO('sqlite:' . $this->tmpDir . '/storage/data/' . $name);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    private function tableCount(PDO $pdo, string $table): int
    {
        $statement = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :name");
        $statement->execute([':name' => $table]);

        return (int) $statement->fetchColumn();
    }

    private function quiet(): CliOutput
    {
        return new class () implements CliOutput {
            public function writeln(string $message): void
            {
            }
        };
    }
}
