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
 * MediaGalleryRepositoryTest — SQL, ordering and cascade.
 *
 * The tie case is the point of the second ordering key: positions are edited
 * by hand and may be equal, and the page must render the same order twice. A
 * query that only ordered by position would leave that to SQLite's mood.
 */
final class MediaGalleryRepositoryTest extends TestCase
{
    use SqliteDatabase;

    private string $dir = '';

    protected function setUp(): void
    {
        $this->pinSqliteDatabase();

        if (!is_dir(APP_BASE_PATH . '/src/Modules/Media')) {
            $this->markTestSkipped('Media is not installed.');
        }

        $this->dir = sys_get_temp_dir() . '/media-gallery-repo-' . bin2hex(random_bytes(6));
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
    public function itemsAreOrderedByPositionThenId(): void
    {
        $gallery = $this->gallery('remeselnici');

        $this->insertItem($gallery->id(), 'b', 10);
        $this->insertItem($gallery->id(), 'a', 10);
        $this->insertItem($gallery->id(), 'c', 20);

        $ids = array_map(
            static fn (MediaGalleryItem $item): string => $item->id(),
            MediaServices::galleryRepository()->itemsFor($gallery->id()),
        );

        self::assertSame(['a', 'b', 'c'], $ids);
    }

    #[Test]
    public function theGalleryCarriesItsItemCount(): void
    {
        $gallery = $this->gallery('galashow');
        $this->insertItem($gallery->id(), 'a', 10);
        $this->insertItem($gallery->id(), 'b', 20);

        self::assertSame(2, MediaServices::galleryRepository()->findById($gallery->id())?->itemCount());
        self::assertSame(2, MediaServices::galleryRepository()->findBySlug('galashow')?->itemCount());
    }

    #[Test]
    public function deleteWithItemsRemovesBothRows(): void
    {
        $gallery = $this->gallery('ohnova-show');
        $this->insertItem($gallery->id(), 'a', 10);
        $this->insertItem($gallery->id(), 'b', 20);

        self::assertSame(2, MediaServices::galleryRepository()->deleteWithItems($gallery->id()));
        self::assertNull(MediaServices::galleryRepository()->findById($gallery->id()));
        self::assertSame([], MediaServices::galleryRepository()->itemsFor($gallery->id()));
    }

    #[Test]
    public function duplicateUrlLookupIsPerGallery(): void
    {
        $first = $this->gallery('first');
        $second = $this->gallery('second');
        $this->insertItem($first->id(), 'a', 10, '/storage/x.jpg');

        $repository = MediaServices::galleryRepository();

        self::assertTrue($repository->hasUrl($first->id(), '/storage/x.jpg'));
        self::assertFalse($repository->hasUrl($second->id(), '/storage/x.jpg'));
        self::assertFalse($repository->hasUrl($first->id(), '/storage/y.jpg'));
    }

    #[Test]
    public function anItemFetchedByIdCarriesItsGallery(): void
    {
        $gallery = $this->gallery('komedianti');
        $this->insertItem($gallery->id(), 'i1', 10);

        self::assertSame($gallery->id(), MediaServices::galleryRepository()->findItem('i1')?->galleryId());
    }

    #[Test]
    public function nextPositionStartsAtTenAndFollowsTheMaximum(): void
    {
        $gallery = $this->gallery('next');
        $repository = MediaServices::galleryRepository();

        self::assertSame(10, $repository->nextPosition($gallery->id()));

        $this->insertItem($gallery->id(), 'a', 40);

        self::assertSame(50, $repository->nextPosition($gallery->id()));
    }

    #[Test]
    public function theFactoryIsCachedAndResettable(): void
    {
        $service = MediaServices::galleries();

        self::assertSame($service, MediaServices::galleries());

        MediaServices::reset();

        self::assertNotSame($service, MediaServices::galleries());
    }

    private function gallery(string $slug): MediaGallery
    {
        $gallery = MediaGallery::create($slug, ucfirst($slug));
        MediaServices::galleryRepository()->insert($gallery);

        return $gallery;
    }

    private function insertItem(string $galleryId, string $id, int $position, string $url = '/storage/x.jpg'): void
    {
        $stmt = DatabaseConnectionManager::instance()->connect('media')->prepare(
            'INSERT INTO media_gallery_items (id, gallery_id, url, alt, position)'
            . ' VALUES (:id, :gallery_id, :url, :alt, :position)',
        );
        $stmt->execute([
            ':id'         => $id,
            ':gallery_id' => $galleryId,
            ':url'        => $url,
            ':alt'        => 'Alt ' . $id,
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
