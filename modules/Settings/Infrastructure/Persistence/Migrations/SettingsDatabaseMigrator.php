<?php

declare(strict_types = 1);

namespace Modules\Settings\Infrastructure\Persistence\Migrations;

use Modules\Core\Infrastructure\Attributes\AsMigrator;
use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Core\Interfaces\CLI\MigratorInterface;
use Modules\Database\Contracts\ConnectionInterface;
use Modules\Database\Contracts\StatementInterface;
use Modules\Database\Infrastructure\Persistence\PdoConnection;
use Modules\Database\Infrastructure\Persistence\SqlDialect;
use Modules\Settings\Application\Mail\MailConfiguration;
use Modules\Settings\Application\Mail\MailTransport;
use Modules\Settings\Application\Seo\SeoSettings;
use Modules\Settings\Infrastructure\Persistence\Statement;

/**
 * Settings Database Migrator — creates the complete config.db schema.
 *
 * Tables: settings (key/value), menu_items (navigation), design_tokens.
 * Every statement is idempotent (CREATE TABLE IF NOT EXISTS).
 */
#[AsMigrator(module: 'config', table: 'settings')]
final readonly class SettingsDatabaseMigrator implements MigratorInterface
{
    /**
     * Default menu items seeded idempotently.
     *
     * `label` is the floor a deployment without the Locales module renders and
     * the text the admin list shows; `key` names the `nav` translation the
     * kernel resolves for the request's language, so one row serves `/` and
     * `/en`. The fallback labels are Slovak because `settings.locale` seeds
     * `sk_SK`: a fresh install should not open in English while its own
     * default locale says otherwise.
     *
     * Every href here must be a route the kernel itself serves: measured on a
     * fresh install, the seed used to ship `Privacy -> /privacy` and
     * `Cookies -> /cookies`, and neither path exists in this tree (both 404).
     * A navbar that offers a dead end is the same defect the shell provider
     * filters admin links for. The footer seeds no route: `/docs` belongs to
     * the Docs module, and a module's link is added in `/mark` (Navigation) by
     * the deployment that installs it — the seed is a starting point, not a
     * policy.
     *
     * ## Why there are no admin rows here any more
     *
     * The admin sidebar used to be seeded from a second copy of the nav (this
     * list, plus `CardboardNavService::FALLBACK` as a third). Both named modules
     * that may not be installed — `Pages`, `Comments`, `Questions`, `Forms`
     * have no catalogue slice in this tree — and a fresh install therefore
     * carried links to 404s until the route filter dropped them at render.
     *
     * The nav is now declared where it belongs: each installed module annotates
     * one class with `#[AsCardboardNavItem]`, `CardboardNavRegistry` discovers it, and
     * `CardboardNavService` renders the discovered set. A stored `menu_items` row
     * with the same href still wins (label, order, icon, visibility), so this
     * table remains the operator's override rather than a second source. Row
     * ordering is therefore load-bearing for that pairing, which is why the
     * order numbers below are the ones the attributes use.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: int, 4?: string}>
     */
    private const array DEFAULT_MENU_ITEMS = [
        ['label' => 'Domov', 'href' => '/', 'location' => 'header', 'sort' => 10, 'key' => 'nav.home'],
        ['label' => 'Články', 'href' => '/blog', 'location' => 'header', 'sort' => 15, 'key' => 'nav.blog'],
        ['label' => 'Mark', 'href' => '/mark', 'location' => 'header', 'sort' => 20, 'key' => 'nav.admin'],
    ];

    private ConnectionInterface $connection;

    private SqlDialect $dialect;

    private string $timestamp;

    public function __construct(private \PDO $pdo)
    {
        // DDL and the schema probe stay on the raw handle, which is why the
        // migrator keeps `\PDO`. Everything that binds values goes through
        // the contract the repositories use, on this migrator's own
        // connection.
        $this->connection = new PdoConnection($pdo, 'config');
        $this->dialect = SqlDialect::forPdo($pdo);
        $this->timestamp = $this->dialect->timestampType();
    }

    public function run(CliOutput $output): void
    {
        $output->writeln('<info>Migrating config.db...</info>');

        $this->createSettingsTable();
        $this->createMenuItemsTable();
        $this->createDesignTokensTable();
        $this->createIndexes();
        $this->addColumnIfMissing('menu_items', 'icon', "VARCHAR(50) DEFAULT ''");
        $this->addColumnIfMissing('menu_items', 'label_key', "VARCHAR(100) DEFAULT ''");

        $moved = $this->renameLegacyPanelLocation();

        if ($moved > 0) {
            $output->writeln(sprintf('<info>  ✓ moved %d menu item(s) from the `admin` location to `mark`</info>', $moved));
        }

        $relabelled = $this->renameLegacyHeaderLabel();

        if ($relabelled > 0) {
            $output->writeln(sprintf('<info>  ✓ retitled %d header link(s) from `Admin` to `Mark`</info>', $relabelled));
        }

        $translated = $this->translateSeededHeaderLabels();

        if ($translated > 0) {
            $output->writeln(sprintf('<info>  ✓ localized %d seeded header link(s)</info>', $translated));
        }

        // Seed default settings + menu items (both idempotent)
        $seeded = $this->seedDefaultSettings();
        $menuSeeded = $this->seedDefaultMenu();

        $output->writeln(sprintf(
            '<info>  ✓ Created tables: settings (%d defaults), menu_items (%d defaults), design_tokens</info>',
            $seeded,
            $menuSeeded,
        ));
    }

    /**
     * Settings table — key/value store with type metadata.
     */
    private function createSettingsTable(): void
    {
        $this->pdo->exec(<<<SQL
                CREATE TABLE IF NOT EXISTS settings (
                    id VARCHAR(32) PRIMARY KEY,
                    setting_key VARCHAR(100) UNIQUE NOT NULL,
                    setting_value TEXT,
                    value_type VARCHAR(20) DEFAULT 'string',
                    group_name VARCHAR(50) DEFAULT 'general',
                    is_public INTEGER DEFAULT 0,
                    created_at {$this->timestamp} DEFAULT CURRENT_TIMESTAMP,
                    updated_at {$this->timestamp} DEFAULT CURRENT_TIMESTAMP
                )
            SQL);
    }

    /**
     * Navigation menu items (all menu locations).
     */
    private function createMenuItemsTable(): void
    {
        $this->pdo->exec(<<<SQL
                CREATE TABLE IF NOT EXISTS menu_items (
                    id VARCHAR(32) PRIMARY KEY,
                    label VARCHAR(100) NOT NULL,
                    label_key VARCHAR(100) DEFAULT '',
                    href VARCHAR(255) NOT NULL,
                    parent_item_id VARCHAR(32) REFERENCES menu_items(id) ON DELETE CASCADE,
                    sort_order INTEGER DEFAULT 0,
                    location VARCHAR(50) NOT NULL,
                    external BOOLEAN DEFAULT {$this->dialect->booleanDefault(false)},
                    target VARCHAR(20),
                    is_active INTEGER DEFAULT 1,
                    created_at {$this->timestamp} DEFAULT CURRENT_TIMESTAMP,
                    updated_at {$this->timestamp} DEFAULT CURRENT_TIMESTAMP
                )
            SQL);
    }

    /**
     * Design tokens — JSON key/value for theme customisation.
     */
    private function createDesignTokensTable(): void
    {
        $this->pdo->exec(<<<SQL
                CREATE TABLE IF NOT EXISTS design_tokens (
                    id VARCHAR(32) PRIMARY KEY,
                    token_key VARCHAR(100) UNIQUE NOT NULL,
                    token_value TEXT NOT NULL,
                    created_at {$this->timestamp} DEFAULT CURRENT_TIMESTAMP,
                    updated_at {$this->timestamp} DEFAULT CURRENT_TIMESTAMP
                )
            SQL);
    }

    /**
     * Add a column to a table if it does not already exist (idempotent).
     */
    private function addColumnIfMissing(string $table, string $column, string $definition): void
    {
        foreach ($this->dialect->columnNames($this->pdo, $table) as $present) {
            if ($present === $column) {
                return;
            }
        }

        $this->pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    }

    /**
     * Move rows seeded under the pre-rename `admin` location to `mark`.
     *
     * The location is a data value (`menu_items.location`), not a route: ids,
     * parents and sort order stay put, so a deployment's own nav edits survive
     * the rename. A legacy row is dropped only when the same label already
     * sits at `mark` for the same href — otherwise the entry would render
     * twice.
     */
    private function renameLegacyPanelLocation(): int
    {
        $delete = Statement::prepare($this->connection,
            "DELETE FROM menu_items
             WHERE location = 'admin'
               AND EXISTS (
                   SELECT 1 FROM menu_items AS mark
                   WHERE mark.location = 'mark'
                     AND mark.label = menu_items.label
                     AND mark.href = menu_items.href
               )",
        );
        $delete->execute();

        $update = Statement::prepare($this->connection,
            "UPDATE menu_items SET location = 'mark', updated_at = CURRENT_TIMESTAMP WHERE location = 'admin'",
        );
        $update->execute();

        return $update->rowCount();
    }

    /**
     * Move the shipped English header rows to the Slovak fallback labels and
     * give them their translation keys.
     *
     * The seed is matched by label AND href AND location, so an operator who
     * renamed `Home` to `Start` or repointed the row is never overwritten: only
     * the rows this module itself wrote are touched. Without this step an
     * upgraded deployment would keep the English rows and the idempotent seed
     * would add the Slovak ones beside them, because its existence probe is
     * label + location.
     */
    private function translateSeededHeaderLabels(): int
    {
        $rows = [
            ['Home', '/', 'Domov', 'nav.home'],
            ['Articles', '/blog', 'Články', 'nav.blog'],
        ];
        $changed = 0;

        foreach ($rows as [$legacyLabel, $href, $label, $key]) {
            $stmt = Statement::prepare($this->connection,
                "UPDATE menu_items SET label = :label, label_key = :key, updated_at = CURRENT_TIMESTAMP
                 WHERE location = 'header' AND href = :href AND label = :legacy",
            );
            $stmt->execute([':label' => $label, ':key' => $key, ':href' => $href, ':legacy' => $legacyLabel]);
            $changed += $stmt->rowCount();
        }

        // The Mark row keeps its label; it only gains the key, so a signed-in
        // editor reads `Mark` in every language and the row participates in
        // the same translation contract as the rest.
        $stmt = Statement::prepare($this->connection,
            "UPDATE menu_items SET label_key = 'nav.admin', updated_at = CURRENT_TIMESTAMP
             WHERE location = 'header' AND href = '/mark' AND label = 'Mark'
               AND (label_key IS NULL OR label_key = '')",
        );
        $stmt->execute();
        $changed += $stmt->rowCount();

        return $changed;
    }

    /**
     * Retitle the seeded header link that still says `Admin`.
     *
     * The label is content an operator can edit, so only the exact seeded row
     * (`header`, `/mark`, label `Admin`) is touched; a renamed link is left
     * alone.
     */
    private function renameLegacyHeaderLabel(): int
    {
        $update = Statement::prepare($this->connection,
            "UPDATE menu_items SET label = 'Mark', updated_at = CURRENT_TIMESTAMP
             WHERE location = 'header' AND href = '/mark' AND label = 'Admin'",
        );
        $update->execute();

        return $update->rowCount();
    }

    private function createIndexes(): void
    {
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_settings_group ON settings(group_name)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_settings_key ON settings(setting_key)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_menu_items_location ON menu_items(location)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_menu_items_parent ON menu_items(parent_item_id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_menu_items_sort ON menu_items(location, sort_order)');
    }

    /**
     * Seed default settings through the dialect's conflict clause (idempotent).
     */
    private function seedDefaultSettings(): int
    {
        $defaults = [
            ['site_name', 'Nativa PHP Core', 'string', 'general', 1],
            ['site_description', 'Nativa PHP Core site', 'string', 'general', 1],
            ['admin_email', 'admin@example.test', 'string', 'general', 0],
            ['timezone', 'UTC', 'string', 'general', 0],
            ['locale', 'sk_SK', 'string', 'general', 1],
            ['registration_enabled', '1', 'boolean', 'security', 1],
            ['maintenance_mode', '0', 'boolean', 'security', 0],
            ['theme', 'kernel', 'string', 'design', 0],
            // The mail vocabulary exists before an operator ever opens the Mail
            // tab, so `settings:profile` can name these keys. The values are
            // what their absence already resolved to: `auto`, and empty strings
            // that fall back to the environment and then the built-in default.
            [MailConfiguration::KEY_TRANSPORT, MailTransport::Auto->value, 'string', 'mail', 0],
            [MailConfiguration::KEY_FROM, '', 'string', 'mail', 0],
            [MailConfiguration::KEY_SENDMAIL_PATH, '', 'string', 'mail', 0],
            [MailConfiguration::KEY_API_URL, '', 'string', 'mail', 0],
            [MailConfiguration::KEY_API_KEY, '', 'string', 'mail', 0],
            // SEO defaults: empty abstains, robots defaults to index/follow,
            // sitemap defaults to enabled.
            [SeoSettings::KEY_TITLE_DEFAULT, '', 'string', 'seo', 1],
            [SeoSettings::KEY_DESCRIPTION, '', 'string', 'seo', 1],
            [SeoSettings::KEY_OG_IMAGE, '', 'string', 'seo', 1],
            [SeoSettings::KEY_TWITTER_HANDLE, '', 'string', 'seo', 1],
            [SeoSettings::KEY_CANONICAL_BASE, '', 'string', 'seo', 1],
            [SeoSettings::KEY_ROBOTS_DEFAULT, 'index, follow', 'string', 'seo', 1],
            [SeoSettings::KEY_SITEMAP_ENABLED, '1', 'boolean', 'seo', 1],
            [SeoSettings::KEY_ORG_NAME, '', 'string', 'seo', 1],
            [SeoSettings::KEY_ORG_LOGO, '', 'string', 'seo', 1],
            [SeoSettings::KEY_ORG_URL, '', 'string', 'seo', 1],
        ];

        $inserted = 0;
        $stmt = Statement::prepare($this->connection, $this->dialect->insertOrIgnore(
            'INSERT INTO settings (id, setting_key, setting_value, value_type, group_name, is_public, created_at, updated_at)
             VALUES (:id, :key, :value, :type, :group, :public, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
        ));

        foreach ($defaults as [$key, $value, $type, $group, $isPublic]) {
            $stmt->execute([
                ':id'     => bin2hex(random_bytes(16)),
                ':key'    => $key,
                ':value'  => $value,
                ':type'   => $type,
                ':group'  => $group,
                ':public' => $isPublic,
            ]);

            if ($stmt->rowCount() > 0) {
                $inserted++;
            }
        }

        return $inserted;
    }

    /**
     * Seed a minimal navigation menu (header + footer) into an EMPTY table.
     *
     * The table is the unit, not the row. A site that ships its own menu can
     * hold a subset of the default links on purpose: the ohniva-show export
     * seeds `Domov`, `Info`, `Blog`, `Akcie`, `Časté otázky`, `Galéria` and
     * `Kontakt` and deliberately omits `Články` and `Mark`. A per-row probe
     * cannot tell that omission from a fresh install missing a default, and it
     * appended both links on the first request after the export's import.
     * An existing row is the operator's or the profile's answer, so the kernel
     * does not add a second one.
     */
    private function seedDefaultMenu(): int
    {
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM menu_items')->fetchColumn();

        if ($count > 0) {
            return 0;
        }

        $inserted = 0;
        $existsStmt = Statement::prepare($this->connection, 'SELECT 1 FROM menu_items WHERE label = :label AND location = :loc LIMIT 1');
        $stmt = Statement::prepare($this->connection,
            'INSERT INTO menu_items (id, label, label_key, href, sort_order, location, icon, is_active, created_at, updated_at)
             VALUES (:id, :label, :label_key, :href, :sort, :loc, :icon, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
        );

        foreach (self::DEFAULT_MENU_ITEMS as $item) {
            $inserted += $this->seedMenuItem($existsStmt, $stmt, $item);
        }

        return $inserted;
    }

    /**
     * Insert one default menu item unless its label+location already exists.
     *
     * @param StatementInterface                                                  $existsStmt prepared existence probe (label + location)
     * @param StatementInterface                                                  $stmt       prepared INSERT for one menu item
     * @param array{label: string, href: string, location: string, sort: int, key: string} $item one seeded row
     */
    private function seedMenuItem(StatementInterface $existsStmt, StatementInterface $stmt, array $item): int
    {
        $existsStmt->execute([':label' => $item['label'], ':loc' => $item['location']]);

        if (false !== $existsStmt->fetch()) {
            return 0;
        }

        $stmt->execute([
            ':id'        => bin2hex(random_bytes(16)),
            ':label'     => $item['label'],
            ':label_key' => $item['key'],
            ':href'      => $item['href'],
            ':sort'      => $item['sort'],
            ':loc'       => $item['location'],
            ':icon'      => '',
        ]);

        return 1;
    }

}
