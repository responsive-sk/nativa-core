<?php

declare(strict_types = 1);

namespace Modules\Settings\Tests;

use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Markdown\Interfaces\HTTP\Markdown\MarkdownBlockContext;
use Modules\Settings\Application\Markdown\SettingBlock;
use Modules\Settings\Infrastructure\Persistence\Migrations\SettingsDatabaseMigrator;
use Modules\Settings\Infrastructure\Persistence\Repositories\SettingsRepository;
use Modules\Settings\Interfaces\HTTP\SettingsServices;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SqliteDatabase;

/**
 * SettingBlockTest — `{{setting:<key>}}` through the kernel seam.
 */
final class SettingBlockTest extends TestCase
{
    use SqliteDatabase;

    private string $dir;

    protected function setUp(): void
    {
        $this->pinSqliteDatabase();

        if (!is_dir(APP_BASE_PATH . '/src/Modules/Settings')) {
            $this->markTestSkipped('Settings is not installed.');
        }

        $this->dir = sys_get_temp_dir() . '/settings-block-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o777, true);

        putenv('DB_CONFIG=' . $this->dir . '/config.db');
        DatabaseConnectionManager::resetInstance();
        SettingsServices::reset();

        $pdo = new \PDO('sqlite:' . $this->dir . '/config.db');

        $output = new class implements CliOutput {
            public function writeln(string $message): void
            {
            }
        };

        (new SettingsDatabaseMigrator($pdo))->run($output);
    }

    protected function tearDown(): void
    {
        $this->restoreDatabaseEnvironment();

        if (!isset($this->dir)) {
            return;
        }

        SettingsServices::reset();
        DatabaseConnectionManager::resetInstance();
        putenv('DB_CONFIG');

        foreach (glob($this->dir . '/*') ?: [] as $file) {
            is_file($file) && unlink($file);
        }

        is_dir($this->dir) && rmdir($this->dir);

        $this->restoreDatabaseEnvironment();
    }

    private static function expand(string $markdown): string
    {
        return (new SettingBlock())->expand($markdown, new MarkdownBlockContext('sk_SK', 'st', '/o-nas'));
    }

    #[Test]
    public function aStoredValueRenders(): void
    {
        $repository = new SettingsRepository(DatabaseConnectionManager::instance()->connect('config'));
        $repository->set('site_name', 'Test Site', 'general', true);
        SettingsServices::reset();

        self::assertSame('Test Site', self::expand('{{setting:site_name}}'));
    }

    #[Test]
    public function anEmptyOrMissingValueRendersNothing(): void
    {
        $repository = new SettingsRepository(DatabaseConnectionManager::instance()->connect('config'));
        $repository->set('site_name', '', 'general', true);
        SettingsServices::reset();

        self::assertSame('', self::expand('{{setting:site_name}}'));

        // A key that was never seeded (delete it) renders nothing too.
        $repository->delete('admin_email');
        SettingsServices::reset();

        self::assertSame('', self::expand('{{setting:admin_email}}'));
    }

    #[Test]
    public function anUnknownKeyIsLeftUntouched(): void
    {
        self::assertSame(
            '{{setting:mail_password}}',
            self::expand('{{setting:mail_password}}'),
        );
    }

    #[Test]
    public function anotherPlaceholderIsLeftAlone(): void
    {
        $repository = new SettingsRepository(DatabaseConnectionManager::instance()->connect('config'));
        $repository->set('site_name', 'Test Site', 'general', true);
        SettingsServices::reset();

        self::assertSame(
            '{{form:contact}} Test Site',
            self::expand('{{form:contact}} {{setting:site_name}}'),
        );
    }

    #[Test]
    public function aValueContainingMarkupIsEscaped(): void
    {
        $repository = new SettingsRepository(DatabaseConnectionManager::instance()->connect('config'));
        $repository->set('site_name', '<b>x</b>', 'general', true);
        SettingsServices::reset();

        self::assertSame('&lt;b&gt;x&lt;/b&gt;', self::expand('{{setting:site_name}}'));
    }

    #[Test]
    public function aBodyWithoutThePlaceholderIsUnchanged(): void
    {
        self::assertSame('no placeholder here', self::expand('no placeholder here'));
    }
}