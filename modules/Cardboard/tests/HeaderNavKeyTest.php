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
use Modules\Settings\Interfaces\HTTP\SettingsServices;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\AppEnvironment;
use Tests\Support\SqliteDatabase;

/**
 * HeaderNavKeyTest — changing the key of a header row that already exists.
 *
 * The add form could set a translation key and nothing could change one, so a
 * mistyped key meant delete and re-add: the row lost its order and its audit
 * trail. The three cases here are the three answers the field can give — a new
 * key on an existing row, a blank field that returns the row to its typed
 * label, and an id that no longer exists, which writes nothing rather than a
 * row the table never rendered.
 */
final class HeaderNavKeyTest extends TestCase
{
    use SqliteDatabase;

    private string $tmpDir = '';

    /** @var \PDO|null */
    private ?\PDO $pdo = null;

    protected function setUp(): void
    {
        $this->pinSqliteDatabase();

        // The classes this test drives, not their module names spelled again:
        // a module name is an owned value, and the autoloader already answers
        // whether the slice is installed.
        foreach ([
            SettingsAction::class,
            CardboardServices::class,
            SettingsServices::class,
            SettingsDatabaseMigrator::class,
            \Modules\Audit\Interfaces\HTTP\AuditServices::class,
        ] as $class) {
            if (!class_exists($class)) {
                $this->markTestSkipped($class . ' is not installed.');
            }
        }

        AppEnvironment::pin();

        $this->tmpDir = sys_get_temp_dir() . '/nativa-nav-key-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o775, true);

        putenv('DB_CONFIG=' . $this->tmpDir . '/config.db');
        putenv('DB_AUDIT=' . $this->tmpDir . '/audit.db');
        DatabaseConnectionManager::resetInstance();
        CardboardServices::reset();
        SettingsServices::reset();
        \Modules\Audit\Interfaces\HTTP\AuditServices::reset();

        $this->pdo = new \PDO('sqlite:' . $this->tmpDir . '/config.db');
        (new SettingsDatabaseMigrator($this->pdo))->run(self::quietOutput());
        (new \Modules\Audit\Infrastructure\Persistence\Migrations\AuditDatabaseMigrator(
            new \PDO('sqlite:' . $this->tmpDir . '/audit.db'),
        ))->run(self::quietOutput());
    }

    protected function tearDown(): void
    {
        $this->restoreDatabaseEnvironment();
        AppEnvironment::restore();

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
        parent::tearDown();
    }

    #[Test]
    public function anExistingRowTakesANewKey(): void
    {
        $id = $this->storedRow('nav.contact');

        $response = $this->saveKey($id, 'nav.contact-us');

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/mark/settings', $response->getHeader('Location'));
        self::assertSame('nav.contact-us', $this->storedKey($id));
        self::assertSame(1, $this->auditRows('settings.nav.key'));
    }

    #[Test]
    public function aBlankKeyReturnsTheRowToItsTypedLabel(): void
    {
        $id = $this->storedRow('nav.contact');

        $response = $this->saveKey($id, '');

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('', $this->storedKey($id));
    }

    #[Test]
    public function aPanelRowCarriesTheSameEditableKey(): void
    {
        $id = $this->storedRow('', 'mark', 'Users', '/mark/users');

        $this->saveKey($id, 'nav.users');

        $response = (new SettingsAction(self::router()))->handle(
            Request::create('GET', '/mark/settings', ['tab' => 'panel-nav']),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('value="nav.users"', (string) $response->getContent());
    }

    #[Test]
    public function theSettingsPageRendersTheSavedKey(): void
    {
        $id = $this->storedRow('nav.contact');

        $this->saveKey($id, 'nav.contact-us');

        $response = (new SettingsAction(self::router()))->handle(
            Request::create('GET', '/mark/settings', ['tab' => 'nav']),
        );

        self::assertSame(200, $response->getStatusCode());

        $html = (string) $response->getContent();

        self::assertStringContainsString('name="label_key"', $html);
        self::assertStringContainsString('value="nav.contact-us"', $html);
        self::assertStringNotContainsString('value="nav.contact"', $html);
    }

    #[Test]
    public function anUnknownIdChangesNothing(): void
    {
        $id = $this->storedRow('nav.contact');

        $response = $this->saveKey('missing-item', 'nav.elsewhere');

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('nav.contact', $this->storedKey($id));
    }

    private function storedRow(
        string $labelKey,
        string $location = 'header',
        string $label = 'Kontakt',
        string $href = '/kontakt',
    ): string {
        $id = CardboardServices::menu()->create($label, $href, $location, 0, labelKey: $labelKey);
        CardboardServices::reset();

        return $id;
    }

    private function storedKey(string $id): string
    {
        $stmt = $this->pdo()->prepare('SELECT label_key FROM menu_items WHERE id = :id');
        $stmt->execute([':id' => $id]);

        return (string) $stmt->fetchColumn();
    }

    private function saveKey(string $id, string $labelKey): \Modules\Core\Infrastructure\Http\Response
    {
        $request = Request::create('POST', '/mark/settings/nav/' . $id . '/key', [], ['label_key' => $labelKey]);
        $request->setRouteParams(['id' => $id]);

        return (new SettingsAction(self::router()))->updateNavKey($request);
    }

    private function pdo(): \PDO
    {
        return $this->pdo ?? new \PDO('sqlite:' . $this->tmpDir . '/config.db');
    }

    private function auditRows(string $action): int
    {
        $stmt = new \PDO('sqlite:' . $this->tmpDir . '/audit.db')
            ->prepare('SELECT COUNT(*) FROM audit_log WHERE action = :action');
        $stmt->execute([':action' => $action]);

        return (int) $stmt->fetchColumn();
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
