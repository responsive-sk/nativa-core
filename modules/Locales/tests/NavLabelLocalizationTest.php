<?php

declare(strict_types = 1);

namespace Modules\Locales\Tests;

use Modules\Core\Application\Services\ShellContextProviderRegistry;
use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Locales\Infrastructure\Persistence\Migrations\LocalesDatabaseMigrator;
use Modules\Locales\Interfaces\HTTP\LocalesServices;
use Modules\Settings\Infrastructure\Persistence\Migrations\SettingsDatabaseMigrator;
use Modules\Settings\Infrastructure\Persistence\Statement;
use Modules\Settings\Interfaces\HTTP\SettingsServices;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SqliteDatabase;

/**
 * NavLabelLocalizationTest — a header row the operator typed, with a
 * translation key, renders in the language the request was served in.
 *
 * The chain under test is the whole one, not a single hop:
 * `menu_items.label_key` -> `MenuItemDTO::labelKey()` ->
 * `ShellNavItem::$translationKey` -> `ShellContextProviderRegistry::
 * localizeLabels()` against `copy('nav', <request locale>)`. Any link dropping
 * the key leaves the stored Slovak word on the English page, and nothing
 * fails: the row still renders, just in the wrong language.
 *
 * ## Why the test lives in Locales and not in Settings
 *
 * Locales already depends on Settings (its service factories build a
 * `SettingsRepository`), so naming Settings classes from here adds no edge.
 * The reverse is a cycle, and `ModuleCatalogueShapeTest` refuses it, which is
 * exactly what moved this test the first time it was written on the other
 * side.
 *
 * ## The databases
 *
 * Both files are throwaway and built by the modules' own migrators: the
 * Settings one for the menu row, the Locales one for the `nav.contact` seed
 * the assertion resolves. The working tree's databases are operator state,
 * not fixtures.
 */
final class NavLabelLocalizationTest extends TestCase
{
    use SqliteDatabase;

    private string $tmpDir = '';

    protected function setUp(): void
    {
        $this->pinSqliteDatabase();

        if (!is_dir(APP_BASE_PATH . '/src/Modules/Settings') || !is_dir(APP_BASE_PATH . '/src/Modules/Locales')) {
            $this->markTestSkipped('Settings and Locales ship together here — the row is Settings, its copy is Locales.');
        }

        $this->tmpDir = sys_get_temp_dir() . '/nativa-nav-label-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o775, true);

        putenv('DB_CONFIG=' . $this->tmpDir . '/config.db');
        putenv('DB_LOCALES=' . $this->tmpDir . '/locales.db');
        DatabaseConnectionManager::resetInstance();
        SettingsServices::reset();
        LocalesServices::reset();
        ShellContextProviderRegistry::reset();

        (new SettingsDatabaseMigrator(new \PDO('sqlite:' . $this->tmpDir . '/config.db')))->run($this->quietOutput());
        (new LocalesDatabaseMigrator(new \PDO('sqlite:' . $this->tmpDir . '/locales.db')))->run($this->quietOutput());
    }

    protected function tearDown(): void
    {
        $this->restoreDatabaseEnvironment();

        // PHPUnit runs tearDown() even after a skipped setUp(), so nothing
        // below may touch the module (or the tmp dir) when it is absent.
        if (is_dir(APP_BASE_PATH . '/src/Modules/Settings') && is_dir(APP_BASE_PATH . '/src/Modules/Locales')) {
            putenv('DB_CONFIG');
            putenv('DB_LOCALES');
            DatabaseConnectionManager::resetInstance();
            SettingsServices::reset();
            LocalesServices::reset();
            ShellContextProviderRegistry::reset();

            if ('' !== $this->tmpDir && is_dir($this->tmpDir)) {
                foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
                    @unlink($file);
                }

                @rmdir($this->tmpDir);
            }
        }

        parent::tearDown();

        $this->restoreDatabaseEnvironment();
    }

    /**
     * The default locale stays Slovak, so English is a PREFIXED request: the
     * stored row and its label are not in the request's language, and the key
     * is the only thing that can make the menu English.
     */
    #[Test]
    public function aHeaderRowWithALabelKeyRendersInTheRequestsLocale(): void
    {
        $this->insertHeaderItem('Kontakt', '/kontakt', 'nav.contact');

        // What the locale middleware does once it has resolved `/en/...`:
        // the default vote in settings is untouched.
        LocalesServices::locale()->set('en_US');
        ShellContextProviderRegistry::reset();

        $labels = [];

        foreach (ShellContextProviderRegistry::navigation('header', '/en') as $item) {
            $labels[$item->href] = $item->label;
        }

        $this->assertSame(
            'Contact',
            $labels['/en/kontakt'] ?? null,
            'The row stores "Kontakt" with nav.contact: an English request must render the English word under the English prefix.',
        );
        $this->assertNotContains('Kontakt', $labels, 'The stored label leaked onto the English menu.');
    }

    /**
     * A row with no key is content, not a template: an operator who typed
     * `Cenník` must see `Cenník` on every language, and the kernel must not
     * rewrite a word it was never given a key for.
     */
    #[Test]
    public function aRowWithoutAKeyKeepsTheStoredWording(): void
    {
        $this->insertHeaderItem('Cenník', '/cennik', '');

        LocalesServices::locale()->set('en_US');
        ShellContextProviderRegistry::reset();

        $labels = [];

        foreach (ShellContextProviderRegistry::navigation('header', '/en') as $item) {
            $labels[$item->href] = $item->label;
        }

        $this->assertSame('Cenník', $labels['/en/cennik'] ?? null, 'A label with no key is content and must survive localization.');
    }

    /**
     * The menu row the admin's header form writes now carries the key, so the
     * round trip starts at the same place the operator's input does.
     */
    private function insertHeaderItem(string $label, string $href, string $labelKey): void
    {
        $connection = DatabaseConnectionManager::instance()->connect('config');

        Statement::prepare(
            $connection,
            'INSERT INTO menu_items (id, label, label_key, href, sort_order, location, icon, is_active, created_at, updated_at)
             VALUES (:id, :label, :label_key, :href, :sort, :loc, :icon, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
        )->execute([
            ':id'        => bin2hex(random_bytes(16)),
            ':label'     => $label,
            ':label_key' => $labelKey,
            ':href'      => $href,
            ':sort'      => 50,
            ':loc'       => 'header',
            ':icon'      => '',
        ]);
    }

    /**
     * A `CliOutput` that swallows every line: the kernel's runtime has no
     * Composer dependencies, so a test asserting a kernel contract must not
     * need one either.
     */
    private function quietOutput(): CliOutput
    {
        return new class implements CliOutput {
            public function writeln(string $message): void
            {
            }
        };
    }
}
