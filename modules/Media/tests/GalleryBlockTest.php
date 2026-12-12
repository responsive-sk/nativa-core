<?php

declare(strict_types = 1);

namespace Modules\Media\Tests;

use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Markdown\Interfaces\HTTP\Markdown\MarkdownBlockContext;
use Modules\Markdown\Interfaces\HTTP\Markdown\MarkdownBlockRegistry;
use Modules\Media\Domain\Model\MediaGallery;
use Modules\Media\Domain\Model\MediaGalleryItem;
use Modules\Media\Infrastructure\Persistence\Migrations\MediaDatabaseMigrator;
use Modules\Media\Interfaces\HTTP\Markdown\GalleryBlock;
use Modules\Media\Interfaces\HTTP\MediaServices;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SqliteDatabase;

/**
 * GalleryBlockTest — `{{gallery:<slug>}}` through the Markdown seam.
 *
 * The block is exercised directly, not through a page renderer: the contract
 * is "given already-rendered HTML and a theme prefix, return safe markup", and
 * a test that booted the whole public page would be asserting the theme at the
 * same time. The discovery test does use the real registry, because a block
 * the registry never finds is a block no page can render.
 */
final class GalleryBlockTest extends TestCase
{
    use SqliteDatabase;

    private string $dir = '';

    protected function setUp(): void
    {
        $this->pinSqliteDatabase();

        if (!is_dir(APP_BASE_PATH . '/src/Modules/Media') || !is_dir(APP_BASE_PATH . '/src/Modules/Markdown')) {
            $this->markTestSkipped('Media or Markdown is not installed.');
        }

        $this->dir = sys_get_temp_dir() . '/media-gallery-block-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o775, true);

        putenv('DB_MEDIA=' . $this->dir . '/media.db');
        DatabaseConnectionManager::resetInstance();
        MediaServices::reset();
        MarkdownBlockRegistry::reset();

        (new MediaDatabaseMigrator(new \PDO('sqlite:' . $this->dir . '/media.db')))->run($this->quietOutput());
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
        MarkdownBlockRegistry::reset();

        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->dir);
        $this->restoreDatabaseEnvironment();
    }

    #[Test]
    public function itRendersTheThemePrefixedMarkup(): void
    {
        $gallery = $this->gallery('remeselnici');
        $this->item($gallery->id(), 'a', 10, '/storage/blog-images/a.jpg', 'Remeselník "na koni"');
        $this->item($gallery->id(), 'b', 20, 'https://res.cloudinary.com/demo/image/upload/b.jpg', 'Cloud');

        $html = (new GalleryBlock())->expand(
            '<p>{{gallery:remeselnici}}</p>',
            new MarkdownBlockContext('sk', 'oh'),
        );

        self::assertStringContainsString('class="oh-gallery" data-gallery', $html);
        self::assertStringContainsString('class="oh-gallery__link" data-gallery-link', $html);
        self::assertSame(2, substr_count($html, 'data-gallery-link'));
        self::assertStringContainsString('class="oh-gallery__thumb"', $html);
        self::assertSame(2, substr_count($html, 'oh-gallery__link'));
        self::assertStringContainsString('https://res.cloudinary.com/demo/image/upload/b.jpg', $html);
        self::assertStringContainsString('Remeselník &quot;na koni&quot;', $html);
        self::assertStringNotContainsString('{{gallery:', $html);
    }

    #[Test]
    public function thePrefixComesFromTheContext(): void
    {
        $gallery = $this->gallery('prefix');
        $this->item($gallery->id(), 'a', 10, '/storage/a.jpg', 'A');

        $html = (new GalleryBlock())->expand(
            '{{gallery:prefix}}',
            new MarkdownBlockContext('sk', 'mag'),
        );

        self::assertStringContainsString('class="mag-gallery"', $html);
        self::assertStringNotContainsString('oh-gallery', $html);
    }

    #[Test]
    public function anUnknownSlugLogsOneLineAndRendersNothing(): void
    {
        $lines = [];
        $block = new GalleryBlock(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $html = $block->expand(
            'before {{gallery:missing}} after',
            new MarkdownBlockContext('sk', 'oh'),
        );

        self::assertSame('before  after', $html);
        self::assertSame(['[media] gallery "missing" was not found.'], $lines);
    }

    #[Test]
    public function anEmptyGalleryRendersNothing(): void
    {
        $this->gallery('empty');

        $html = (new GalleryBlock())->expand(
            '{{gallery:empty}}',
            new MarkdownBlockContext('sk', 'oh'),
        );

        self::assertSame('', $html);
    }

    #[Test]
    public function unservableReferencesAreSkipped(): void
    {
        $gallery = $this->gallery('unsafe');
        $this->item($gallery->id(), 'a', 10, 'javascript:alert(1)', 'Script');
        $this->item($gallery->id(), 'b', 20, 'data:image/png;base64,AAAA', 'Data');
        $this->item($gallery->id(), 'c', 30, '/storage/../secret.jpg', 'Traversal');
        $this->item($gallery->id(), 'd', 40, '//evil.example/x.jpg', 'Protocol relative');
        $this->item($gallery->id(), 'e', 50, 'ftp://example.com/x.jpg', 'FTP');
        $this->item($gallery->id(), 'f', 60, '/storage/ok.jpg', 'Safe');

        $html = (new GalleryBlock())->expand(
            '{{gallery:unsafe}}',
            new MarkdownBlockContext('sk', 'oh'),
        );

        self::assertSame(1, substr_count($html, 'oh-gallery__link'));
        self::assertStringContainsString('/storage/ok.jpg', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringNotContainsString('data:', $html);
        self::assertStringNotContainsString('secret.jpg', $html);
        self::assertStringNotContainsString('evil.example', $html);
        self::assertStringNotContainsString('ftp://', $html);
    }

    #[Test]
    public function htmlWithoutThePlaceholderIsUntouched(): void
    {
        $html = '<p>No gallery here.</p>';

        self::assertSame($html, (new GalleryBlock())->expand($html, new MarkdownBlockContext('sk', 'oh')));
    }

    #[Test]
    public function theRegistryDiscoversTheBlock(): void
    {
        $names = array_map(
            static fn ($block): string => $block->name(),
            MarkdownBlockRegistry::all(),
        );

        self::assertContains('gallery', $names);
    }

    private function gallery(string $slug): MediaGallery
    {
        $gallery = MediaGallery::create($slug, ucfirst($slug));
        MediaServices::galleryRepository()->insert($gallery);

        return $gallery;
    }

    private function item(string $galleryId, string $id, int $position, string $url, string $alt): void
    {
        MediaServices::galleryRepository()->insertItem(new MediaGalleryItem(
            id: $id,
            galleryId: $galleryId,
            url: $url,
            alt: $alt,
            position: $position,
        ));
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
