<?php

declare(strict_types = 1);

namespace Modules\Presentations\Infrastructure\Persistence;

use Modules\Database\Infrastructure\Persistence\SqlDialect;

/**
 * PresentationsSchema — the module's tables, in one owner.
 *
 * The migrator and the lazy service both ask this class, so a fresh request
 * and `bin/nativa migrate` cannot create two different schemas. Every statement
 * is idempotent; the migrator runs it once, and the service calls it on the
 * first query of a request that reached the tree before the marker did.
 *
 * The one-hero rule is a partial unique index on SQLite, where the runtime
 * keeps its per-module file. PostgreSQL and MariaDB have no portable partial
 * index, so there the service's same-transaction clear is the rule and the
 * index is absent, not silently different: the code is the guarantee on every
 * driver, the index is the backstop where it exists.
 */
final class PresentationsSchema
{
    public static function install(\PDO $pdo): void
    {
        $dialect = SqlDialect::forPdo($pdo);
        $id = $dialect->autoIncrementColumn();
        $timestamp = $dialect->timestampType();

        $pdo->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS presentations (
                {$id},
                locale      VARCHAR(10) NOT NULL,
                slug        VARCHAR(120) NOT NULL,
                title       VARCHAR(200) NOT NULL,
                eyebrow     VARCHAR(120) NOT NULL DEFAULT '',
                summary     VARCHAR(400) NOT NULL DEFAULT '',
                cta_label   VARCHAR(80) NOT NULL DEFAULT '',
                hero_media  VARCHAR(300) NOT NULL DEFAULT '',
                is_hero     INTEGER NOT NULL DEFAULT 0,
                mono_motion INTEGER NOT NULL DEFAULT 0,
                split       INTEGER NOT NULL DEFAULT 1,
                transition  VARCHAR(10) NOT NULL DEFAULT 'none',
                autoplay    INTEGER NOT NULL DEFAULT 0,
                status      VARCHAR(20) NOT NULL DEFAULT 'draft',
                created_at  {$timestamp} DEFAULT CURRENT_TIMESTAMP,
                updated_at  {$timestamp} DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (locale, slug)
            )
            SQL);

        $pdo->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS presentation_slides (
                {$id},
                presentation_id {$dialect->foreignKeyType()} NOT NULL REFERENCES presentations(id) ON DELETE CASCADE,
                position        INTEGER NOT NULL,
                eyebrow         VARCHAR(120) NOT NULL DEFAULT '',
                title           VARCHAR(200) NOT NULL,
                body            TEXT NOT NULL DEFAULT '',
                media           VARCHAR(300) NOT NULL DEFAULT '',
                media_alt       VARCHAR(200) NOT NULL DEFAULT '',
                tone            VARCHAR(10) NOT NULL DEFAULT 'dark',
                notes           TEXT NOT NULL DEFAULT '',
                layout          VARCHAR(10) NOT NULL DEFAULT 'auto',
                UNIQUE (presentation_id, position)
            )
            SQL);

        // One section starts in each cell. The unique key is the placement
        // rule itself, so a form bug cannot store two sections in one cell and
        // the renderer never has to choose. A section may cover a rectangle of
        // cells; the service refuses an overlap, because a start cell is the
        // only coordinate the key can see. `grid_row` and `grid_column` are not
        // `row` and `position`, because the first is a SQL keyword and the
        // second is the slide's own order.
        $pdo->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS presentation_slide_sections (
                {$id},
                slide_id    {$dialect->foreignKeyType()} NOT NULL REFERENCES presentation_slides(id) ON DELETE CASCADE,
                grid_row    INTEGER NOT NULL,
                grid_column INTEGER NOT NULL,
                row_span    INTEGER NOT NULL DEFAULT 1,
                column_span INTEGER NOT NULL DEFAULT 1,
                kind        VARCHAR(10) NOT NULL,
                body        TEXT NOT NULL DEFAULT '',
                media       VARCHAR(300) NOT NULL DEFAULT '',
                media_alt   VARCHAR(200) NOT NULL DEFAULT '',
                background  VARCHAR(7) NOT NULL DEFAULT '',
                background_image VARCHAR(300) NOT NULL DEFAULT '',
                UNIQUE (slide_id, grid_row, grid_column)
            )
            SQL);

        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_presentations_locale ON presentations(locale, status)');

        // `CREATE TABLE IF NOT EXISTS` does not add a column to a table that
        // already exists, so a deployment that installed an earlier slice needs
        // this conditional ALTER. The check makes it idempotent on all three
        // engines and keeps the fresh install above the only schema definition.
        $columns = $dialect->columnNames($pdo, 'presentations');

        if (!in_array('mono_motion', $columns, true)) {
            $pdo->exec('ALTER TABLE presentations ADD COLUMN mono_motion INTEGER NOT NULL DEFAULT 0');
        }

        // Both new columns default to no motion and no clock, so a deployed
        // deck keeps its cut until the operator chooses otherwise.
        if (!in_array('transition', $columns, true)) {
            $pdo->exec('ALTER TABLE presentations ADD COLUMN transition VARCHAR(10) NOT NULL DEFAULT \'none\'');
        }

        if (!in_array('autoplay', $columns, true)) {
            $pdo->exec('ALTER TABLE presentations ADD COLUMN autoplay INTEGER NOT NULL DEFAULT 0');
        }

        // The split defaults to on, so a deck that installed an earlier slice
        // opens with the body in the right half without an edit.
        if (!in_array('split', $columns, true)) {
            $pdo->exec('ALTER TABLE presentations ADD COLUMN split INTEGER NOT NULL DEFAULT 1');
        }

        // A slide installed before this round keeps the arrangement it always
        // rendered: `auto` is the deck's split or stack, not an empty grid.
        $slideColumns = $dialect->columnNames($pdo, 'presentation_slides');

        if (!in_array('layout', $slideColumns, true)) {
            $pdo->exec('ALTER TABLE presentation_slides ADD COLUMN layout VARCHAR(10) NOT NULL DEFAULT \'auto\'');
        }

        // A section installed before spans keeps the one cell it already
        // occupied: both defaults describe the rectangle it had.
        $sectionColumns = $dialect->columnNames($pdo, 'presentation_slide_sections');

        if (!in_array('row_span', $sectionColumns, true)) {
            $pdo->exec('ALTER TABLE presentation_slide_sections ADD COLUMN row_span INTEGER NOT NULL DEFAULT 1');
        }

        if (!in_array('column_span', $sectionColumns, true)) {
            $pdo->exec('ALTER TABLE presentation_slide_sections ADD COLUMN column_span INTEGER NOT NULL DEFAULT 1');
        }

        // A section installed before this round keeps the slide's own surface:
        // an empty background is "draw no colour", not a black cell.
        if (!in_array('background', $sectionColumns, true)) {
            $pdo->exec('ALTER TABLE presentation_slide_sections ADD COLUMN background VARCHAR(7) NOT NULL DEFAULT \'\'');
        }

        // Same default as the colour: a section installed earlier keeps the
        // slide's surface until an operator names an image.
        if (!in_array('background_image', $sectionColumns, true)) {
            $pdo->exec('ALTER TABLE presentation_slide_sections ADD COLUMN background_image VARCHAR(300) NOT NULL DEFAULT \'\'');
        }

        if ($dialect->isSqlite()) {
            $pdo->exec(
                "CREATE UNIQUE INDEX IF NOT EXISTS idx_presentations_one_hero
                 ON presentations(locale)
                 WHERE is_hero = 1 AND status = 'published'",
            );
        }
    }
}
