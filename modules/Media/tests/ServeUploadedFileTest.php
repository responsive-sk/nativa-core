<?php

declare(strict_types = 1);

namespace Modules\Media\Tests;

use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Media\Interfaces\HTTP\Actions\ServeUploadedFileAction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ServeUploadedFileTest — /storage/uploads/{path*} actually answers.
 *
 * Every avatar, article image and media-picker URL is emitted as a
 * `/storage/uploads/...` path, but the kernel deleted its serving action in
 * Boot 7 and Media never picked the route up. The result was a file that
 * exists on disk and a URL that answers the generic page 404.
 *
 * The whitelist is the point: a file is served only when its server-detected
 * MIME matches its extension, and traversal/dotfile paths never reach the
 * filesystem. `MediaService` is only touched from the DisposalRegistry
 * callback, which this test does not run, so no media.db is needed.
 */
final class ServeUploadedFileTest extends TestCase
{
    /** @var list<string> files this test created, removed in tearDown */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!is_dir(APP_BASE_PATH . '/src/Modules/Media')) {
            $this->markTestSkipped('Media is not installed — the uploads route ships with this module.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->created as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    #[Test]
    public function anAllowedUploadIsServedWithItsDetectedType(): void
    {
        $relative = 'tests/serve-' . bin2hex(random_bytes(8)) . '.png';
        $bytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2ZQAAAABJRU5ErkJggg==',
            true,
        );
        self::assertIsString($bytes);

        $full = AppPaths::instance()->storage('uploads/' . $relative);
        AppPaths::instance()->ensureDir(dirname($full));
        file_put_contents($full, $bytes);
        $this->created[] = $full;

        $request = Request::create('GET', '/storage/uploads/' . $relative);
        $request->setRouteParams(['path' => $relative]);

        $response = (new ServeUploadedFileAction())->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeader('Content-Type'));
        $this->assertSame('public, max-age=31536000, immutable', $response->getHeader('Cache-Control'));
        $this->assertSame('bytes', $response->getHeader('Accept-Ranges'));
        $this->assertSame($bytes, $response->getContent());
    }

    #[Test]
    public function aRangeAnswersAByteSlice(): void
    {
        $relative = 'tests/range-' . bin2hex(random_bytes(8)) . '.txt';
        $full = AppPaths::instance()->storage('uploads/' . $relative);
        AppPaths::instance()->ensureDir(dirname($full));
        file_put_contents($full, '01234567');
        $this->created[] = $full;

        $action = new ServeUploadedFileAction();

        $slice = Request::create('GET', '/storage/uploads/' . $relative, headers: ['range' => 'bytes=0-3']);
        $slice->setRouteParams(['path' => $relative]);
        $response = $action->handle($slice);

        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('bytes', $response->getHeader('Accept-Ranges'));
        $this->assertSame('bytes 0-3/8', $response->getHeader('Content-Range'));
        $this->assertSame('4', $response->getHeader('Content-Length'));
        $this->assertSame('0123', $response->getContent());

        $beyond = Request::create('GET', '/storage/uploads/' . $relative, headers: ['range' => 'bytes=8-']);
        $beyond->setRouteParams(['path' => $relative]);
        $unsatisfiable = $action->handle($beyond);

        $this->assertSame(416, $unsatisfiable->getStatusCode());
        $this->assertSame('bytes */8', $unsatisfiable->getHeader('Content-Range'));

        $malformed = Request::create('GET', '/storage/uploads/' . $relative, headers: ['range' => 'bytes=abc']);
        $malformed->setRouteParams(['path' => $relative]);
        $whole = $action->handle($malformed);

        $this->assertSame(200, $whole->getStatusCode());
        $this->assertSame('bytes', $whole->getHeader('Accept-Ranges'));
        $this->assertSame('01234567', $whole->getContent());
    }

    #[Test]
    public function aMissingFileIsNotFound(): void
    {
        $relative = 'tests/missing-' . bin2hex(random_bytes(8)) . '.png';
        $request = Request::create('GET', '/storage/uploads/' . $relative);
        $request->setRouteParams(['path' => $relative]);

        $response = (new ServeUploadedFileAction())->handle($request);

        $this->assertSame(404, $response->getStatusCode());
    }

    #[Test]
    public function traversalIsRejectedBeforeTheFilesystemIsRead(): void
    {
        $request = Request::create('GET', '/storage/uploads/../.env');
        $request->setRouteParams(['path' => '../.env']);

        $response = (new ServeUploadedFileAction())->handle($request);

        $this->assertSame(404, $response->getStatusCode());
    }
}
