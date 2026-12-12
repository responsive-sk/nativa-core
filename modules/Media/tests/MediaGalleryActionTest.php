<?php

declare(strict_types = 1);

namespace Modules\Media\Tests;

use Modules\Audit\Infrastructure\Persistence\Migrations\AuditDatabaseMigrator;
use Modules\Audit\Interfaces\HTTP\AuditServices;
use Modules\Cardboard\Infrastructure\Registry\CardboardNavRegistry;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Core\Interfaces\HTTP\Router;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Media\Domain\Model\MediaAsset;
use Modules\Media\Domain\Model\MediaGallery;
use Modules\Media\Infrastructure\Persistence\Migrations\MediaDatabaseMigrator;
use Modules\Media\Interfaces\HTTP\Actions\MediaGalleriesAction;
use Modules\Media\Interfaces\HTTP\Actions\MediaGalleryAddAction;
use Modules\Media\Interfaces\HTTP\Actions\MediaGalleryCreateAction;
use Modules\Media\Interfaces\HTTP\Actions\MediaGalleryDeleteAction;
use Modules\Media\Interfaces\HTTP\Actions\MediaGalleryEditAction;
use Modules\Media\Interfaces\HTTP\Actions\MediaIndexAction;
use Modules\Media\Interfaces\HTTP\MediaServices;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SqliteDatabase;

/**
 * MediaGalleryActionTest — the panel's five gallery routes.
 *
 * HTMX requests render the fragment, which is how the list and edit page are
 * asserted without a session, a theme or the admin shell. Native POSTs are
 * asserted on their redirect and their toast, and every write is held to one
 * audit row: a gallery operation that leaves no trace is an operation the
 * panel cannot explain later.
 */
final class MediaGalleryActionTest extends TestCase
{
    use SqliteDatabase;

    private string $dir = '';

    protected function setUp(): void
    {
        $this->pinSqliteDatabase();

        if (!is_dir(APP_BASE_PATH . '/src/Modules/Media') || !is_dir(APP_BASE_PATH . '/src/Modules/Audit')) {
            $this->markTestSkipped('Media or Audit is not installed.');
        }

        $this->dir = sys_get_temp_dir() . '/media-gallery-actions-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o775, true);

        putenv('DB_MEDIA=' . $this->dir . '/media.db');
        putenv('DB_AUDIT=' . $this->dir . '/audit.db');
        DatabaseConnectionManager::resetInstance();
        MediaServices::reset();
        AuditServices::reset();
        CardboardNavRegistry::reset();
        $_SESSION = [];

        (new MediaDatabaseMigrator(new \PDO('sqlite:' . $this->dir . '/media.db')))->run($this->quietOutput());
        (new AuditDatabaseMigrator(new \PDO('sqlite:' . $this->dir . '/audit.db')))->run($this->quietOutput());
    }

    protected function tearDown(): void
    {
        $this->restoreDatabaseEnvironment();

        if ('' === $this->dir || !is_dir($this->dir)) {
            return;
        }

        putenv('DB_MEDIA');
        putenv('DB_AUDIT');
        DatabaseConnectionManager::resetInstance();
        MediaServices::reset();
        AuditServices::reset();
        CardboardNavRegistry::reset();

        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->dir);
        $this->restoreDatabaseEnvironment();
    }

    #[Test]
    public function theListRendersTheCreateForm(): void
    {
        $response = $this->listAction()->handle($this->request('GET', '/mark/media/galleries', htmx: true));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Create gallery', $response->getContent());
        self::assertStringContainsString('action="/mark/media/galleries/create"', $response->getContent());
        self::assertStringContainsString('No galleries yet', $response->getContent());
    }

    #[Test]
    public function createStoresTheGalleryAndWritesOneAuditRow(): void
    {
        $response = $this->createAction()->handle($this->request('POST', '/mark/media/galleries/create', [
            'title' => 'Remeselníci',
            'slug'  => 'remeselnici',
        ]));

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('/mark/media/galleries?', (string) $response->getHeader('Location'));
        self::assertNotNull(MediaServices::galleries()->findBySlug('remeselnici'));

        self::assertSame(1, $this->auditCount());
        self::assertSame('media.gallery-create', $this->lastAuditAction());
    }

    #[Test]
    public function aMalformedSlugIsRefusedAndWritesNothing(): void
    {
        $response = $this->createAction()->handle($this->request('POST', '/mark/media/galleries/create', [
            'title' => 'Bad',
            'slug'  => '..',
        ]));

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('toast-type=error', (string) $response->getHeader('Location'));
        self::assertSame([], MediaServices::galleries()->all());
        self::assertSame(0, $this->auditCount());
    }

    #[Test]
    public function theEditPageRendersTheTitleAndEveryRow(): void
    {
        $gallery = $this->gallery('remeselnici');
        $this->item($gallery->id(), 'a', 10, 'First');
        $this->item($gallery->id(), 'b', 20, 'Second');

        $response = $this->editAction()->handle($this->request(
            'GET',
            '/mark/media/galleries/' . $gallery->id() . '/edit',
            route: ['id' => $gallery->id()],
            htmx: true,
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('/mark/media/galleries/' . $gallery->id() . '/edit', $response->getContent());
        self::assertStringContainsString('name="items[0][id]"', $response->getContent());
        self::assertStringContainsString('value="First"', $response->getContent());
        self::assertStringContainsString('name="items[1][position]"', $response->getContent());
    }

    #[Test]
    public function anEditSavesReorderAndRemovalInOnePost(): void
    {
        $gallery = $this->gallery('galashow');
        $this->item($gallery->id(), 'a', 10, 'A');
        $this->item($gallery->id(), 'b', 20, 'B');
        $this->item($gallery->id(), 'c', 30, 'C');

        $response = $this->editAction()->handle($this->request(
            'POST',
            '/mark/media/galleries/' . $gallery->id() . '/edit',
            [
                'title' => 'Nový názov',
                'items' => [
                    ['id' => 'a', 'alt' => 'A2', 'position' => '30', 'remove' => ''],
                    ['id' => 'b', 'alt' => 'B', 'position' => '20', 'remove' => '1'],
                    ['id' => 'c', 'alt' => 'C', 'position' => '10', 'remove' => ''],
                ],
            ],
            ['id' => $gallery->id()],
        ));

        self::assertSame(302, $response->getStatusCode());

        $gallery = MediaServices::galleries()->findById($gallery->id());
        self::assertSame('Nový názov', $gallery?->title());

        $items = MediaServices::galleries()->itemsFor($gallery->id());

        self::assertSame(['c', 'a'], array_map(static fn ($item): string => $item->id(), $items));
        self::assertSame(1, $this->auditCount());
        self::assertSame('media.gallery-update', $this->lastAuditAction());
    }

    #[Test]
    public function aForeignKeyRefusalReRendersAndChangesNothing(): void
    {
        $first = $this->gallery('first');
        $second = $this->gallery('second');
        $this->item($first->id(), 'a', 10, 'A');
        $this->item($second->id(), 'b', 10, 'B');

        $response = $this->editAction()->handle($this->request(
            'POST',
            '/mark/media/galleries/' . $first->id() . '/edit',
            [
                'title' => 'Changed',
                'items' => [
                    ['id' => 'b', 'alt' => 'Hijacked', 'position' => '10', 'remove' => '1'],
                ],
            ],
            ['id' => $first->id()],
            htmx: true,
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('does not belong', $response->getContent());
        self::assertSame('First', MediaServices::galleries()->findById($first->id())?->title());
        self::assertSame('B', MediaServices::galleries()->itemsFor($second->id())[0]->alt());
        self::assertSame(0, $this->auditCount());
    }

    #[Test]
    public function deleteRemovesTheGalleryAndItsItems(): void
    {
        $gallery = $this->gallery('delete-me');
        $this->item($gallery->id(), 'a', 10);

        $response = $this->deleteAction()->handle($this->request(
            'POST',
            '/mark/media/galleries/' . $gallery->id() . '/delete',
            route: ['id' => $gallery->id()],
        ));

        self::assertSame(302, $response->getStatusCode());
        self::assertNull(MediaServices::galleries()->findById($gallery->id()));
        self::assertSame([], MediaServices::galleries()->itemsFor($gallery->id()));
        self::assertSame(1, $this->auditCount());
        self::assertSame('media.gallery-delete', $this->lastAuditAction());
    }

    #[Test]
    public function addAppendsTheSelectedAssetsOnce(): void
    {
        $gallery = $this->gallery('add');
        $this->asset('asset-a', 'a.jpg', 'Alt A');
        $this->asset('asset-b', 'b.jpg', 'Alt B');

        $response = $this->addAction()->handle($this->request('POST', '/mark/media/galleries/add', [
            'gallery_id' => $gallery->id(),
            'ids'        => ['asset-a', 'asset-b'],
        ]));

        self::assertSame(302, $response->getStatusCode());
        self::assertCount(2, MediaServices::galleries()->itemsFor($gallery->id()));
        self::assertSame(1, $this->auditCount());
        self::assertSame('media.gallery-add', $this->lastAuditAction());

        $this->addAction()->handle($this->request('POST', '/mark/media/galleries/add', [
            'gallery_id' => $gallery->id(),
            'ids'        => ['asset-a', 'asset-b'],
        ]));

        self::assertCount(2, MediaServices::galleries()->itemsFor($gallery->id()));
    }

    #[Test]
    public function addWithoutIdsRefusesAndWritesNothing(): void
    {
        $gallery = $this->gallery('no-ids');

        $response = $this->addAction()->handle($this->request('POST', '/mark/media/galleries/add', [
            'gallery_id' => $gallery->id(),
            'ids'        => [],
        ]));

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('toast-type=error', (string) $response->getHeader('Location'));
        self::assertSame([], MediaServices::galleries()->itemsFor($gallery->id()));
        self::assertSame(0, $this->auditCount());
    }

    #[Test]
    public function theNavListsGalleriesUnderMedia(): void
    {
        $items = CardboardNavRegistry::all();
        $galleries = array_values(array_filter(
            $items,
            static fn (array $item): bool => 'Galleries' === $item['label'],
        ));

        self::assertCount(1, $galleries);
        self::assertSame('/mark/media/galleries', $galleries[0]['href']);
        self::assertSame('_media', $galleries[0]['parent_id']);
    }

    private function listAction(): MediaGalleriesAction
    {
        return new MediaGalleriesAction($this->router());
    }

    private function createAction(): MediaGalleryCreateAction
    {
        return new MediaGalleryCreateAction($this->router());
    }

    private function editAction(): MediaGalleryEditAction
    {
        return new MediaGalleryEditAction($this->router());
    }

    private function deleteAction(): MediaGalleryDeleteAction
    {
        return new MediaGalleryDeleteAction($this->router());
    }

    private function addAction(): MediaGalleryAddAction
    {
        return new MediaGalleryAddAction($this->router());
    }

    private function router(): Router
    {
        return Router::fromEntries([], [
            // The edit page links to the media library by name, so the fixture
            // carries the route that resolves it.
            ['path' => '/mark/media', 'method' => 'GET', 'name' => 'media.index', 'handlerMethod' => null, 'action' => MediaIndexAction::class],
            ['path' => '/mark/media/galleries', 'method' => 'GET', 'name' => 'media.galleries', 'handlerMethod' => null, 'action' => MediaGalleriesAction::class],
            ['path' => '/mark/media/galleries/create', 'method' => 'POST', 'name' => 'media.gallery-create', 'handlerMethod' => null, 'action' => MediaGalleryCreateAction::class],
            ['path' => '/mark/media/galleries/{id}/edit', 'method' => 'GET|POST', 'name' => 'media.gallery-edit', 'handlerMethod' => null, 'action' => MediaGalleryEditAction::class],
            ['path' => '/mark/media/galleries/{id}/delete', 'method' => 'POST', 'name' => 'media.gallery-delete', 'handlerMethod' => null, 'action' => MediaGalleryDeleteAction::class],
            ['path' => '/mark/media/galleries/add', 'method' => 'POST', 'name' => 'media.gallery-add', 'handlerMethod' => null, 'action' => MediaGalleryAddAction::class],
        ]);
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $route
     */
    private function request(string $method, string $path, array $body = [], array $route = [], bool $htmx = false): Request
    {
        $request = Request::create(
            $method,
            $path,
            body: $body,
            headers: $htmx ? ['hx-request' => 'true'] : [],
        );
        $request->setRouteParams($route);

        return $request;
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

    private function asset(string $id, string $file, string $alt): void
    {
        $asset = MediaAsset::create(
            filename: $file,
            originalName: $file,
            path: 'tests/' . $file,
            size: 100,
            mimeType: 'image/jpeg',
            uploadedBy: 'test',
            provider: 'local',
        );

        DatabaseConnectionManager::instance()->connect('media')->prepare(
            'INSERT INTO assets (id, filename, original_name, path, size, mime_type, uploaded_by, created_at, alt_text, provider)'
            . ' VALUES (:id, :filename, :original_name, :path, :size, :mime_type, :uploaded_by, :created_at, :alt_text, :provider)',
        )->execute([
            ':id'            => $id,
            ':filename'      => $asset->filename(),
            ':original_name' => $asset->originalName(),
            ':path'          => $asset->path(),
            ':size'          => $asset->size(),
            ':mime_type'     => $asset->mimeType(),
            ':uploaded_by'   => $asset->uploadedBy(),
            ':created_at'    => $asset->createdAt(),
            ':alt_text'      => $alt,
            ':provider'      => $asset->provider(),
        ]);
    }

    private function auditCount(): int
    {
        return (int) (new \PDO('sqlite:' . $this->dir . '/audit.db'))
            ->query('SELECT COUNT(*) FROM audit_log')
            ->fetchColumn();
    }

    private function lastAuditAction(): string
    {
        return (string) (new \PDO('sqlite:' . $this->dir . '/audit.db'))
            ->query('SELECT action FROM audit_log ORDER BY rowid DESC LIMIT 1')
            ->fetchColumn();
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
