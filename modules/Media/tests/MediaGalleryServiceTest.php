<?php

declare(strict_types = 1);

namespace Modules\Media\Tests;

use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Media\Domain\Model\MediaGallery;
use Modules\Media\Domain\Model\MediaGalleryItem;
use Modules\Media\Infrastructure\Persistence\Migrations\MediaDatabaseMigrator;
use Modules\Media\Interfaces\HTTP\MediaServices;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SqliteDatabase;

/**
 * MediaGalleryServiceTest — the decisions, without a request.
 *
 * Every refusal asserts the database too: a message is not a refusal if a row
 * was written first. The foreign-id case is the one that matters most, because
 * a crafted edit form could otherwise rename or delete another gallery's
 * photos while the panel answered 200.
 */
final class MediaGalleryServiceTest extends TestCase
{
    use SqliteDatabase;

    private string $dir = '';

    protected function setUp(): void
    {
        $this->pinSqliteDatabase();

        if (!is_dir(APP_BASE_PATH . '/src/Modules/Media')) {
            $this->markTestSkipped('Media is not installed.');
        }

        $this->dir = sys_get_temp_dir() . '/media-gallery-service-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o775, true);

        putenv('DB_MEDIA=' . $this->dir . '/media.db');
        DatabaseConnectionManager::resetInstance();
        MediaServices::reset();

        $pdo = new \PDO('sqlite:' . $this->dir . '/media.db');
        (new MediaDatabaseMigrator($pdo))->run($this->quietOutput());
    }

    protected function tearDown(): void
    {
        $this->restoreDatabaseEnvironment();

        if ('' === $this->dir || !is_dir($this->dir)) {
            return;
        }

        putenv('DB_MEDIA');
        DatabaseConnectionManager::resetInstance();
        MediaServices::reset();

        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->dir);
        $this->restoreDatabaseEnvironment();
    }

    #[Test]
    public function createStoresAGallery(): void
    {
        $result = $this->service()->create('Remeselníci', 'remeselnici');

        self::assertTrue($result->ok);
        self::assertSame('remeselnici', $result->context['slug']);
        self::assertNotNull($this->service()->findBySlug('remeselnici'));
    }

    #[Test]
    public function aMalformedSlugIsRefusedAndNothingIsWritten(): void
    {
        foreach (['..', '', 'Upper', str_repeat('a', 81)] as $slug) {
            $result = $this->service()->create('Title', $slug);

            self::assertFalse($result->ok, $slug . ' must be refused.');
        }

        self::assertSame([], $this->service()->all());
    }

    #[Test]
    public function anEmptyTitleIsRefusedAndNothingIsWritten(): void
    {
        $result = $this->service()->create('   ', 'ok-slug');

        self::assertFalse($result->ok);
        self::assertSame([], $this->service()->all());
    }

    #[Test]
    public function aDuplicateSlugIsRefused(): void
    {
        self::assertTrue($this->service()->create('First', 'galashow')->ok);

        $result = $this->service()->create('Second', 'galashow');

        self::assertFalse($result->ok);
        self::assertSame(1, count($this->service()->all()));
    }

    #[Test]
    public function anUpdateCanRenameReorderAndRemoveInOneCall(): void
    {
        $gallery = $this->gallery('remeselnici');
        $this->item($gallery->id(), 'a', 10, 'A');
        $this->item($gallery->id(), 'b', 20, 'B');
        $this->item($gallery->id(), 'c', 30, 'C');

        $result = $this->service()->update($gallery->id(), 'Nový názov', [
            ['id' => 'a', 'alt' => 'A2', 'position' => '30', 'remove' => ''],
            ['id' => 'b', 'alt' => 'B', 'position' => '20', 'remove' => '1'],
            ['id' => 'c', 'alt' => 'C', 'position' => '10', 'remove' => ''],
        ]);

        self::assertTrue($result->ok);
        self::assertSame(2, $result->context['items']);
        self::assertSame(1, $result->context['removed']);

        $gallery = $this->service()->findById($gallery->id());
        self::assertSame('Nový názov', $gallery?->title());

        $items = $this->service()->itemsFor($gallery->id());

        self::assertSame(['c', 'a'], array_map(static fn (MediaGalleryItem $item): string => $item->id(), $items));
        self::assertSame('A2', $items[1]->alt());
    }

    #[Test]
    public function aForeignItemIdRefusesTheWholeSave(): void
    {
        $first = $this->gallery('first');
        $second = $this->gallery('second');
        $this->item($first->id(), 'a', 10, 'A');
        $this->item($second->id(), 'b', 10, 'B');

        $result = $this->service()->update($first->id(), 'Changed', [
            ['id' => 'a', 'alt' => 'A', 'position' => 10, 'remove' => ''],
            ['id' => 'b', 'alt' => 'Hijacked', 'position' => 20, 'remove' => '1'],
        ]);

        self::assertFalse($result->ok);
        self::assertSame('First', $this->service()->findById($first->id())?->title());
        self::assertSame('B', $this->service()->itemsFor($second->id())[0]->alt());
        self::assertCount(1, $this->service()->itemsFor($second->id()));
    }

    #[Test]
    public function anEmptyTitleRefusesTheUpdate(): void
    {
        $gallery = $this->gallery('empty-title');
        $this->item($gallery->id(), 'a', 10, 'A');

        $result = $this->service()->update($gallery->id(), '   ', []);

        self::assertFalse($result->ok);
        self::assertSame('Empty-title', $this->service()->findById($gallery->id())?->title());
    }

    #[Test]
    public function addAssetsSkipsAnEmptyUrlAndCountsIt(): void
    {
        $gallery = $this->gallery('add');

        $result = $this->service()->addAssets($gallery->id(), [
            ['url' => '/storage/a.jpg', 'alt' => 'A'],
            ['url' => '', 'alt' => 'Missing'],
            ['url' => '/storage/b.jpg', 'alt' => 'B'],
        ]);

        self::assertTrue($result->ok);
        self::assertSame(2, $result->context['added']);
        self::assertSame(1, $result->context['skipped']);

        $items = $this->service()->itemsFor($gallery->id());

        self::assertSame([10, 20], array_map(static fn (MediaGalleryItem $item): int => $item->position(), $items));
    }

    #[Test]
    public function aRepeatedAddChangesNothing(): void
    {
        $gallery = $this->gallery('repeat');
        $this->service()->addAssets($gallery->id(), [['url' => '/storage/a.jpg', 'alt' => 'A']]);

        $result = $this->service()->addAssets($gallery->id(), [['url' => '/storage/a.jpg', 'alt' => 'A']]);

        self::assertTrue($result->ok);
        self::assertSame(0, $result->context['added']);
        self::assertSame(1, $result->context['skipped']);
        self::assertCount(1, $this->service()->itemsFor($gallery->id()));
    }

    #[Test]
    public function deleteRemovesTheGalleryAndItsItems(): void
    {
        $gallery = $this->gallery('delete-me');
        $this->item($gallery->id(), 'a', 10);
        $this->item($gallery->id(), 'b', 20);

        $result = $this->service()->delete($gallery->id());

        self::assertTrue($result->ok);
        self::assertSame(2, $result->context['items']);
        self::assertNull($this->service()->findById($gallery->id()));
        self::assertSame([], $this->service()->itemsFor($gallery->id()));
    }

    #[Test]
    public function aMalformedPositionRefusesTheUpdate(): void
    {
        $gallery = $this->gallery('position');
        $this->item($gallery->id(), 'a', 10);

        $result = $this->service()->update($gallery->id(), 'Title', [
            ['id' => 'a', 'alt' => 'A', 'position' => 'ten', 'remove' => ''],
        ]);

        self::assertFalse($result->ok);
        self::assertSame(10, $this->service()->itemsFor($gallery->id())[0]->position());
    }

    private function service(): \Modules\Media\Application\Services\MediaGalleryService
    {
        return MediaServices::galleries();
    }

    private function gallery(string $slug): MediaGallery
    {
        $gallery = MediaGallery::create($slug, ucfirst($slug));
        MediaServices::galleryRepository()->insert($gallery);

        return $gallery;
    }

    private function item(string $galleryId, string $id, int $position, string $alt = 'Alt'): void
    {
        $stmt = DatabaseConnectionManager::instance()->connect('media')->prepare(
            'INSERT INTO media_gallery_items (id, gallery_id, url, alt, position)'
            . ' VALUES (:id, :gallery_id, :url, :alt, :position)',
        );
        $stmt->execute([
            ':id'         => $id,
            ':gallery_id' => $galleryId,
            ':url'        => '/storage/' . $id . '.jpg',
            ':alt'        => $alt,
            ':position'   => $position,
        ]);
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
