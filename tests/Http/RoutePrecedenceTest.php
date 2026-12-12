<?php

declare(strict_types = 1);

namespace Tests\Http;

use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\Router;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * RoutePrecedenceTest — a literal segment beats a placeholder in the same pass.
 *
 * The panel has two routes under `/mark/presentations/{id}/slides/`: the editor
 * at `{slideId}` and the create form at `create`. Both match
 * `/mark/presentations/1/slides/create`, and action files are scanned in
 * filesystem order, so "first registered" answered with the editor and a slide
 * id of `create`. Measured 2026-12-06: the admin smoke job caught it as a 404
 * while every unit test stayed green, including the one that renders the create
 * form's own URL, because no test asked the router which route a request gets.
 *
 * The paths below are deliberately neutral. A router test that spelled the
 * panel's real paths would add counted places for a value the action classes
 * own, and this file is here to pin precedence, not to become a second copy of
 * two routes. The case that raised the bug is described, not duplicated.
 */
final class RoutePrecedenceTest extends TestCase
{
    #[Test]
    public function aLiteralSegmentBeatsAPlaceholderWhateverTheScanOrder(): void
    {
        $editor = new Route('/a/{id}/b/{child}', 'GET', null);
        $create = new Route('/a/{id}/b/create', 'GET', null);

        $cases = [
            'editor registered first' => [$editor, $create],
            'create registered first' => [$create, $editor],
        ];

        foreach ($cases as $order => $routes) {
            $router = new Router([], discover: false);

            foreach ($routes as $route) {
                $router->register($route, $route === $editor ? Router::class : Request::class);
            }

            $match = $router->match(Request::create('GET', '/a/1/b/create'));
            self::assertNotNull($match, $order);
            self::assertSame(Request::class, $match['action'], $order);
        }
    }

    /**
     * Specificity does not take the parameter away: a real child id still
     * reaches the placeholder route, with both values read off the path.
     */
    #[Test]
    public function aPlaceholderStillServesTheIdItNames(): void
    {
        $router = new Router([], discover: false);
        $router->register(new Route('/a/{id}/b/{child}', 'GET', null), Router::class);

        $match = $router->match(Request::create('GET', '/a/1/b/7'));

        self::assertNotNull($match);
        self::assertSame(Router::class, $match['action']);
        self::assertSame(['id' => '1', 'child' => '7'], $match['params']);
    }
}
