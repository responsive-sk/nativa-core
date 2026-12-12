<?php

declare(strict_types = 1);

namespace Modules\Locales\Infrastructure\Persistence\Migrations;

use Modules\Core\Infrastructure\Attributes\AsMigrator;
use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Core\Interfaces\CLI\MigratorInterface;
use Modules\Database\Contracts\ConnectionInterface;
use Modules\Database\Infrastructure\Persistence\PdoConnection;
use Modules\Database\Infrastructure\Persistence\SqlDialect;
use Modules\Locales\Infrastructure\Persistence\SeedData;
use Modules\Locales\Infrastructure\Persistence\Statement;

/**
 * Locales Database Migrator — creates the locales.db schema.
 *
 * Table: translations (group-prefixed key + locale + value + group).
 * Every statement is idempotent (CREATE TABLE IF NOT EXISTS); the seed
 * uses the dialect's conflict clause so re-running never duplicates rows.
 */
#[AsMigrator(module: 'locales', table: 'translations')]
final readonly class LocalesDatabaseMigrator implements MigratorInterface
{
    private ConnectionInterface $connection;

    private SqlDialect $dialect;

    private string $timestamp;

    public function __construct(private \PDO $pdo)
    {
        // DDL stays on the raw handle, which is why the migrator keeps `\PDO`.
        // The seed binds values, so it goes through the contract the
        // repository uses, on the one connection this migrator owns.
        $this->connection = new PdoConnection($pdo, 'locales');
        $this->dialect = SqlDialect::forPdo($pdo);
        $this->timestamp = $this->dialect->timestampType();
    }

    public function run(CliOutput $output): void
    {
        $output->writeln('<info>Migrating locales.db...</info>');

        $this->createTranslationsTable();
        $this->createIndexes();

        $renamed = $this->renameLegacyPanelGroup();

        if ($renamed > 0) {
            $output->writeln(sprintf('<info>  ✓ renamed %d translation(s) from the `admin` group to `mark`</info>', $renamed));
        }

        $retitled = $this->retitleSeededCopy();

        if ($retitled > 0) {
            $output->writeln(sprintf('<info>  ✓ retitled %d seeded translation value(s)</info>', $retitled));
        }

        $seeded = $this->seedDefaultTranslations();

        $output->writeln(sprintf(
            '<info>  ✓ Created table: translations (%d defaults seeded)</info>',
            $seeded,
        ));
    }

    /**
     * Translations table — one row per (key, locale) pair.
     */
    private function createTranslationsTable(): void
    {
        $this->pdo->exec(<<<SQL
                CREATE TABLE IF NOT EXISTS translations (
                    id VARCHAR(26) PRIMARY KEY,
                    translation_key VARCHAR(200) NOT NULL,
                    locale VARCHAR(10) NOT NULL,
                    value TEXT NOT NULL DEFAULT '',
                    group_name VARCHAR(50) DEFAULT 'general',
                    created_at {$this->timestamp} DEFAULT CURRENT_TIMESTAMP,
                    updated_at {$this->timestamp} DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE(translation_key, locale)
                )
            SQL);
    }

    private function createIndexes(): void
    {
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_translations_key ON translations(translation_key)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_translations_locale ON translations(locale)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_translations_group ON translations(group_name)');
    }

    /**
     * Rename the seeded `admin.*` translation group to `mark.*` in place.
     *
     * The key and its `group_name` are data a deployment can edit, so the rows
     * are renamed, not replaced: their ids and their values survive. The UNIQUE
     * (translation_key, locale) index means a `mark.*` row that a newer seed
     * already wrote has to be kept and the legacy duplicate dropped first —
     * otherwise the rename fails on the constraint.
     */
    private function renameLegacyPanelGroup(): int
    {
        $delete = Statement::prepare($this->connection,
            "DELETE FROM translations
             WHERE translation_key LIKE 'admin.%'
               AND EXISTS (
                   SELECT 1 FROM translations AS mark
                   WHERE mark.translation_key = " . $this->dialect->concat("'mark.'", 'substr(translations.translation_key, 7)') . "
                     AND mark.locale = translations.locale
               )",
        );
        $delete->execute();

        $update = Statement::prepare($this->connection,
            "UPDATE translations
             SET translation_key = " . $this->dialect->concat("'mark.'", 'substr(translation_key, 7)') . ",
                 group_name = 'mark',
                 updated_at = CURRENT_TIMESTAMP
             WHERE translation_key LIKE 'admin.%'",
        );
        $update->execute();

        return $update->rowCount();
    }

    /**
     * Retitle the seeded public copy in place: `Admin` became `Mark`, and the
     * home copy lost the em dash the prose rule bans.
     *
     * The keys stay as they are (`nav.admin`, `home.cta_admin`,
     * `ms.nav_admin`, `mag.nav_admin`, `ms.cta_admin`, `home.*`): the words a
     * reader sees move, the contract does not. Only a row still holding the
     * exact old default is rewritten, so an operator's own translation
     * survives.
     */
    private function retitleSeededCopy(): int
    {
        $pairs = [
            ['nav.admin', 'sk_SK', 'Admin', 'Mark'],
            ['nav.admin', 'en_US', 'Admin', 'Mark'],
            ['home.cta_admin', 'sk_SK', 'Otvoriť admin', 'Otvoriť Mark'],
            ['home.cta_admin', 'en_US', 'Open admin', 'Open Mark'],
            ['mag.nav_admin', 'sk_SK', 'Admin', 'Mark'],
            ['mag.nav_admin', 'en_US', 'Admin', 'Mark'],
            ['ms.nav_admin', 'sk_SK', 'Admin', 'Mark'],
            ['ms.nav_admin', 'en_US', 'Admin', 'Mark'],
            ['ms.cta_admin', 'sk_SK', 'Admin panel', 'Mark panel'],
            ['ms.cta_admin', 'en_US', 'Admin Panel', 'Mark panel'],
            // The seed used to ship `Blog` in both languages, which is the
            // menu row's own fallback rather than the words each language
            // uses for the list of articles. Only the old default is moved.
            ['nav.blog', 'sk_SK', 'Blog', 'Články'],
            ['nav.blog', 'en_US', 'Blog', 'Articles'],
            // The seeded thank-you sentence carried an em dash, which the
            // house prose rule bans in reader-facing copy: a comma says the
            // same thing without it.
            ['forms.thanks', 'sk_SK', 'Ďakujeme — vaša odpoveď bola uložená.', 'Ďakujeme, vaša odpoveď bola uložená.'],
            ['forms.thanks', 'en_US', 'Thank you — your response has been saved.', 'Thank you, your response has been saved.'],
            // The seeded home copy carried an em dash, which the house prose
            // rule bans in reader-facing copy: a sentence break or a comma
            // says the same thing without it. The pairs are the strings the
            // seed wrote before 2026-12-01 and the ones it writes now.
            ['home.hero_subtitle', 'sk_SK', 'Malý a čitateľný základ: modulárny monolit, per-module SQLite, routovanie na atribútoch a prísna bezpečnosť — postavené od nuly.', 'Malý a čitateľný základ: modulárny monolit, per-module SQLite, routovanie na atribútoch a prísna bezpečnosť, postavené od nuly.'],
            ['home.hero_subtitle', 'en_US', 'A tiny, auditable foundation: modular monolith, per-module SQLite, attribute-based routing and strict security — built from scratch.', 'A tiny, auditable foundation: modular monolith, per-module SQLite, attribute-based routing and strict security, built from scratch.'],
            ['home.layer1_card1_text', 'sk_SK', 'Žiadny Composer runtime, žiadny framework. Hand-rolled PSR-4 autoloader nabootuje aplikáciu aj bez vendor/ — celý produkčný runtime tvorí 5 PHP extensions.', 'Žiadny Composer runtime, žiadny framework. Hand-rolled PSR-4 autoloader nabootuje aplikáciu aj bez vendor/. Celý produkčný runtime tvorí 5 PHP extensions.'],
            ['home.layer1_card1_text', 'en_US', 'No Composer runtime, no framework. A hand-rolled PSR-4 autoloader boots the app even without vendor/ — the whole production runtime is 5 PHP extensions.', 'No Composer runtime, no framework. A hand-rolled PSR-4 autoloader boots the app even without vendor/. The whole production runtime is 5 PHP extensions.'],
            ['home.layer1_card2_text', 'sk_SK', 'C-pattern: žiadny magic, žiadne service locatory, žiadne generované mapy. Každý riadok vieš prečítať a overiť — žiadna čierna skrinka.', 'C-pattern: žiadny magic, žiadne service locatory, žiadne generované mapy. Každý riadok vieš prečítať a overiť. Žiadna čierna skrinka.'],
            ['home.layer1_card2_text', 'en_US', 'C-pattern: no magic methods, no service locators, no generated maps. Every line is readable and auditable — no black box.', 'C-pattern: no magic methods, no service locators, no generated maps. Every line is readable and auditable. No black box.'],
            ['home.layer1_card3_text', 'sk_SK', 'Jeden databázový súbor na modul — users.db, config.db, locales.db. Žiadna infraštruktúra, žiadny ORM, žiadna migračná sieť.', 'Jeden databázový súbor na modul: users.db, config.db, locales.db. Žiadna infraštruktúra, žiadny ORM, žiadna migračná sieť.'],
            ['home.layer1_card3_text', 'en_US', 'One database file per module — users.db, config.db, locales.db. No infrastructure, no ORM, no migration maze.', 'One database file per module: users.db, config.db, locales.db. No infrastructure, no ORM, no migration maze.'],
            ['home.layer2_card2_text', 'sk_SK', 'SQLite je celé v C — najrýchlejšia cesta k dátam bez ORM vrstvy. Built-in funkcie PHP sú prekompilované C knižnice.', 'SQLite je celé v C. Najrýchlejšia cesta k dátam bez ORM vrstvy. Built-in funkcie PHP sú prekompilované C knižnice.'],
            ['home.layer2_card2_text', 'en_US', 'SQLite is pure C — the fastest path to data with no ORM layer. PHP built-ins are precompiled C libraries.', 'SQLite is pure C. The fastest path to data with no ORM layer. PHP built-ins are precompiled C libraries.'],
            ['home.ratio_label', 'sk_SK', 'Pomer ~126:1 — celý produkčný runtime je menší ako jedna fotka z mobilu.', 'Pomer ~126:1, celý produkčný runtime je menší ako jedna fotka z mobilu.'],
            ['home.ratio_label', 'en_US', '~126:1 — the entire production runtime is smaller than one phone photo.', '~126:1, the entire production runtime is smaller than one phone photo.'],
        ];

        $stmt = Statement::prepare($this->connection,
            'UPDATE translations SET value = :value, updated_at = CURRENT_TIMESTAMP
             WHERE translation_key = :key AND locale = :locale AND value = :old',
        );

        $retitled = 0;

        foreach ($pairs as [$key, $locale, $old, $new]) {
            $stmt->execute([':key' => $key, ':locale' => $locale, ':old' => $old, ':value' => $new]);
            $retitled += $stmt->rowCount();
        }

        return $retitled;
    }

    /**
     * Seed default translations through the dialect's conflict clause (idempotent).
     */
    private function seedDefaultTranslations(): int
    {
        $stmt = Statement::prepare($this->connection, $this->dialect->insertOrIgnore(
            'INSERT INTO translations (id, translation_key, locale, value, group_name, created_at, updated_at)
             VALUES (:id, :key, :locale, :value, :group, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
        ));

        $inserted = 0;

        foreach (SeedData::getDefaults() as $entry) {
            foreach (['sk_SK', 'en_US'] as $locale) {
                $stmt->execute([
                    ':id'     => bin2hex(random_bytes(13)),
                    ':key'    => $entry['key'],
                    ':locale' => $locale,
                    ':value'  => $entry[$locale],
                    ':group'  => $entry['group'],
                ]);

                if ($stmt->rowCount() > 0) {
                    $inserted++;
                }
            }
        }

        return $inserted;
    }
}
