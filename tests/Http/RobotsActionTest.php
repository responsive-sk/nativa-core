<?php

declare(strict_types = 1);

namespace Tests\Http;

use Modules\Core\Domain\MarkRoutePolicy;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Interfaces\HTTP\Actions\DiscoveryManifestAction;
use Modules\Core\Interfaces\HTTP\Actions\RobotsAction;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\Router;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RobotsActionTest extends TestCase
{
    #[Test]
    public function itAllowsThePublicAssetPathsTheShellEmits(): void
    {
        $body = self::body(new RobotsAction());

        foreach ([
            '/dist/',
            '/fonts/',
            '/favicon.ico',
            '/favicon.svg',
            '/apple-touch-icon.png',
            '/robots.txt',
            DiscoveryManifestAction::FALLBACK_PATH,
        ] as $path) {
            self::assertStringContainsString('Allow: ' . $path . "\n", $body);
        }
    }

    #[Test]
    public function itCachesTheCrawlPolicyForOneHour(): void
    {
        $response = (new RobotsAction())->handle(self::request());

        self::assertSame('public, max-age=3600', $response->getHeader('Cache-Control'));
        self::assertSame('text/plain; charset=utf-8', $response->getHeader('Content-Type'));
        self::assertStringStartsWith("User-agent: *\nDisallow: /\n", $response->getContent());
        self::assertStringContainsString(
            "Sitemap: http://responsive.sk/sitemap.xml\n",
            $response->getContent(),
        );
        self::assertStringContainsString(
            '# Agentmap: http://responsive.sk' . DiscoveryManifestAction::FALLBACK_PATH . "\n",
            $response->getContent(),
            'The crawl policy points an agent at the manifest the shell links, under the name the host serves.',
        );
    }

    /**
     * RFC 9309 has no extension point, so a parser that meets a directive it
     * does not know reports the whole file as invalid: `Agentmap:` answered
     * Google's checker with one error and no crawler ever read it. The agent
     * pointer therefore rides in a comment, which every parser skips.
     */
    #[Test]
    public function itWritesOnlyTheDirectivesTheGrammarDefines(): void
    {
        $lines = explode("\n", self::body(new RobotsAction()));
        self::assertNotEmpty($lines);

        foreach ($lines as $line) {
            if ('' === trim($line) || str_starts_with(ltrim($line), '#')) {
                continue;
            }

            self::assertMatchesRegularExpression(
                '/^(User-agent|Allow|Disallow|Sitemap): \S/',
                $line,
                'A line outside the grammar is an error to the checker: ' . $line,
            );
        }
    }

    #[Test]
    public function itKeepsAdminDebugAndUploadPathsDisallowed(): void
    {
        $body = self::body(new RobotsAction());

        self::assertStringStartsWith("User-agent: *\nDisallow: /\n", $body);

        foreach ([MarkRoutePolicy::prefix(), '/debug', '/storage/uploads'] as $path) {
            self::assertStringNotContainsString('Allow: ' . $path . "\n", $body);
        }
    }

    #[Test]
    public function itNamesNoPrivatePathAndAllowsThePublicRoots(): void
    {
        $body = self::body(new RobotsAction());

        foreach ([MarkRoutePolicy::prefix(), '/debug', '/storage/uploads', '/login'] as $path) {
            self::assertStringNotContainsString(
                $path,
                $body,
                'robots.txt must not advertise a private path by naming it: ' . $path,
            );
        }

        foreach (['Allow: /$', 'Allow: /sk', 'Allow: /en'] as $line) {
            self::assertStringContainsString($line, $body);
        }
    }

    #[Test]
    public function itAdvertisesLlmsWhenTheRouterFallsBackOrFindsTheRoute(): void
    {
        self::assertStringContainsString("Allow: /llms.txt\n", self::body(new RobotsAction()));

        $router = new Router([], discover: false);
        self::assertStringNotContainsString("Allow: /llms.txt\n", self::body(new RobotsAction($router)));

        $router->register(new Route('/llms.txt', 'GET'), RobotsAction::class);

        self::assertStringContainsString(
            "Allow: /llms.txt\n",
            self::body(new RobotsAction($router)),
        );
    }

    private static function body(RobotsAction $action): string
    {
        return $action->handle(self::request())->getContent();
    }

    private static function request(): Request
    {
        return Request::create('GET', '/robots.txt', headers: ['host' => 'responsive.sk']);
    }
}
