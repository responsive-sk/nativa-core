<?php

declare(strict_types = 1);

namespace Modules\Nativella\Tests;

use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Nativella\Interfaces\HTTP\Actions\NativellaEventAction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * NativellaEventActionTest: the endpoint the desktop runtime posts its native
 * events to. The claim is narrow and worth pinning on both sides: the route is
 * exactly the path NATIVELLA sends to, and only a request the runtime marked as
 * its own reaches the 204. A header that spells the marker cannot, because a
 * header arrives as `HTTP_NATIVELLA_INTERNAL`.
 *
 * Nativella is a module, so this file lives beside it and skips when the slice
 * is not installed. Both `setUp()` and `tearDown()` are guarded: PHPUnit runs
 * `tearDown()` even after a skipped `setUp()`, the rule
 * `modules/Blog/tests/TaxonomyRegistryTest.php` spells out.
 */
final class NativellaEventActionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!self::installed()) {
            self::markTestSkipped('Nativella is not installed in this tree.');
        }
    }

    protected function tearDown(): void
    {
        if (!self::installed()) {
            self::markTestSkipped('Nativella is not installed in this tree.');
        }

        parent::tearDown();
    }

    #[Test]
    public function theRouteIsThePathTheRuntimePostsTo(): void
    {
        $attributes = (new ReflectionClass(NativellaEventAction::class))->getAttributes(Route::class);

        self::assertCount(1, $attributes);
        $route = $attributes[0]->newInstance();

        self::assertSame('/_nativella/event', $route->path);
        self::assertSame('POST', $route->method);
    }

    #[Test]
    public function anEventFromTheRuntimeIsAcknowledgedWithoutABody(): void
    {
        $response = (new NativellaEventAction())->handle(self::request(['NATIVELLA_INTERNAL' => '1']));

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', $response->getContent());
    }

    #[Test]
    public function aRequestWithoutTheRuntimesMarkerIsNotFound(): void
    {
        foreach (
            [
                'no marker'      => [],
                'another value'  => ['NATIVELLA_INTERNAL' => 'true'],
            ] as $case => $server
        ) {
            $response = (new NativellaEventAction())->handle(self::request($server));

            self::assertSame(404, $response->getStatusCode(), $case);
        }
    }

    #[Test]
    public function aHeaderCannotStandInForTheServerVariable(): void
    {
        $response = (new NativellaEventAction())->handle(self::request(
            headers: ['nativella-internal' => '1', 'NATIVELLA_INTERNAL' => '1'],
        ));

        self::assertSame(404, $response->getStatusCode());
    }

    private static function installed(): bool
    {
        return is_dir(APP_BASE_PATH . '/src/Modules/Nativella');
    }

    /**
     * @param array<string, mixed>  $server
     * @param array<string, string> $headers
     */
    private static function request(array $server = [], array $headers = []): Request
    {
        return Request::create('POST', '/_nativella/event', server: $server, headers: $headers);
    }
}
