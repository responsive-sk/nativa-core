<?php

declare(strict_types = 1);

namespace Modules\Media\Tests;

use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Media\Infrastructure\Persistence\Migrations\MediaDatabaseMigrator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * MediaGalleryMigrationTest — the gallery tables are created idempotently.
 *
 * The migrator runs on the first request of every install and on every fresh
 * database, so a second run that dropped rows would erase a gallery on a
 * deploy that only touched one unrelated table. Rows inserted between the two
 * runs are the assertion that `IF NOT EXISTS` is the only thing happening.
 */
final class MediaGalleryMigrationTest extends TestCase
{
    private string $file = '';

    protected function setUp(): void
    {
        if (!is_dir(APP_BASE_PATH . '/src/Modules/Media')) {
            $this->markTestSkipped('Media is not installed.');
        }

        $this->file = sys_get_temp_dir() . '/media-gallery-migration-' . bin2hex(random_bytes(6)) . '.db';
    }

    protected function tearDown(): void
    {
        if ('' !== $this->file && is_file($this->file)) {
            unlink($this->file);
        }
    }

    #[Test]
    public function aSecondRunKeepsGalleriesAndItems(): void
    {
        $pdo = new \PDO('sqlite:' . $this->file);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        $migrator = new MediaDatabaseMigrator($pdo);
        $migrator->run($this->quietOutput());

        $pdo->exec("INSERT INTO media_galleries (id, slug, title) VALUES ('g1', 'remeselnici', 'Remeselníci')");
        $pdo->exec("INSERT INTO media_gallery_items (id, gallery_id, url, alt, position)
            VALUES ('i1', 'g1', '/storage/x.jpg', 'X', 10)");

        $migrator->run($this->quietOutput());

        self::assertSame(1, $this->rowCount($pdo, 'media_galleries'));
        self::assertSame(1, $this->rowCount($pdo, 'media_gallery_items'));

        $indexes = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND name = 'idx_gallery_items_gallery'")
            ->fetchAll(\PDO::FETCH_COLUMN);
        self::assertContains('idx_gallery_items_gallery', $indexes);
    }

    #[Test]
    public function aFreshDatabaseGetsBothTables(): void
    {
        $pdo = new \PDO('sqlite:' . $this->file);
        (new MediaDatabaseMigrator($pdo))->run($this->quietOutput());

        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")
            ->fetchAll(\PDO::FETCH_COLUMN);

        self::assertContains('media_galleries', $tables);
        self::assertContains('media_gallery_items', $tables);
    }

    private function rowCount(\PDO $pdo, string $table): int
    {
        return (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }

    private function quietOutput(): CliOutput
    {
        return new class implements CliOutput {
            public function writeln(string $message): void
            {
            }
        };
    }
}
