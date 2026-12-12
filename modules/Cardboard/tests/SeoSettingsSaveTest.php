<?php

declare(strict_types = 1);

namespace Modules\Cardboard\Tests;

use Modules\Cardboard\Interfaces\HTTP\Actions\SettingsAction;
use Modules\Cardboard\Interfaces\HTTP\CardboardServices;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Core\Kernel\Contracts\RouterInterface;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Settings\Infrastructure\Persistence\Migrations\SettingsDatabaseMigrator;
use Modules\Settings\Infrastructure\Persistence\Repositories\SettingsRepository;
use Modules\Settings\Interfaces\HTTP\SettingsServices;
use Modules\Settings\Application\Seo\SeoSettings;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\AppEnvironment;
use Tests\Support\SqliteDatabase;

final class SeoSettingsSaveTest extends TestCase
{
    use SqliteDatabase;

    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->pinSqliteDatabase();

        foreach (['Cardboard', 'Settings', 'Audit'] as $module) {
            if (!is_dir(APP_BASE_PATH . '/src/Modules/' . $module)) {
                $this->markTestSkipped($module . ' is not installed.');
            }
        }

        AppEnvironment::pin();

        $this->tmpDir = sys_get_temp_dir() . '/nativa-seo-settings-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o775, true);

        putenv('DB_CONFIG=' . $this->tmpDir . '/config.db');
        putenv('DB_AUDIT=' . $this->tmpDir . '/audit.db');
        DatabaseConnectionManager::resetInstance();
        CardboardServices::reset();
        SettingsServices::reset();
        \Modules\Audit\Interfaces\HTTP\AuditServices::reset();

        $pdo = new \PDO('sqlite:' . $this->tmpDir . '/config.db');
        (new SettingsDatabaseMigrator($pdo))->run(self::quietOutput());
        (new \Modules\Audit\Infrastructure\Persistence\Migrations\AuditDatabaseMigrator(
            new \PDO('sqlite:' . $this->tmpDir . '/audit.db'),
        ))->run(self::quietOutput());
    }

    protected function tearDown(): void
    {
        if ('' === $this->tmpDir) {
            parent::tearDown();
            return;
        }

        putenv('DB_CONFIG');
        putenv('DB_AUDIT');
        DatabaseConnectionManager::resetInstance();
        CardboardServices::reset();
        SettingsServices::reset();
        \Modules\Audit\Interfaces\HTTP\AuditServices::reset();

        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
        $this->restoreDatabaseEnvironment();
        AppEnvironment::restore();
        parent::tearDown();
    }

    #[Test]
    public function savePersistsTheSeoValues(): void
    {
        $response = $this->save([
            SeoSettings::KEY_TITLE_DEFAULT => 'Default title',
            SeoSettings::KEY_DESCRIPTION => 'Default description',
            SeoSettings::KEY_OG_IMAGE => 'https://example.com/og.png',
            SeoSettings::KEY_TWITTER_HANDLE => '@example',
            SeoSettings::KEY_CANONICAL_BASE => 'https://example.com',
            SeoSettings::KEY_ROBOTS_DEFAULT => 'index, follow',
            SeoSettings::KEY_SITEMAP_ENABLED => 'on',
            SeoSettings::KEY_ORG_NAME => 'Example Org',
            SeoSettings::KEY_ORG_LOGO => 'https://example.com/logo.png',
            SeoSettings::KEY_ORG_URL => 'https://example.com',
        ]);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/mark/settings?tab=seo', $response->getHeader('Location'));

        $repository = new SettingsRepository(DatabaseConnectionManager::instance()->connect('config'));
        self::assertSame('Default title', $repository->get(SeoSettings::KEY_TITLE_DEFAULT));
        self::assertSame('https://example.com/og.png', $repository->get(SeoSettings::KEY_OG_IMAGE));
    }

    #[Test]
    public function invalidUrlIsRefused(): void
    {
        $response = $this->save([
            SeoSettings::KEY_OG_IMAGE => 'not-a-url',
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('seo_og_image', (string) $response->getContent());
    }

    private function save(array $body): \Modules\Core\Infrastructure\Http\Response
    {
        return (new SettingsAction(self::router()))->saveSeo(
            Request::create('POST', '/mark/settings/seo', [], $body),
        );
    }

    private static function router(): RouterInterface
    {
        return new class implements RouterInterface {
            public function match(Request $request): ?array
            {
                return null;
            }

            public function url(string $name, array $params = []): string
            {
                return 'mark.settings' === $name ? '/mark/settings' : '/route/' . $name;
            }
        };
    }

    private static function quietOutput(): CliOutput
    {
        return new class implements CliOutput {
            public function writeln(string $message): void
            {
            }
        };
    }
}