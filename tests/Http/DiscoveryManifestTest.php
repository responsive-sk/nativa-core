<?php

declare(strict_types = 1);

namespace Tests\Http;

use Modules\Core\Application\Services\DiscoveryEntryRegistry;
use Modules\Core\Domain\Contracts\DiscoveryContributor;
use Modules\Core\Domain\DiscoveryEntry;
use Modules\Core\Domain\DiscoverySpec;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Actions\DiscoveryManifestAction;
use Modules\Core\Interfaces\HTTP\FrontendLayout;
use Modules\Core\Interfaces\HTTP\Router;
use Modules\Core\Interfaces\HTTP\ThemeResolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\PreservesCache;

/**
 * DiscoveryManifestTest — the machine-readable answer to "what can an agent
 * reach on this origin?".
 *
 * Two halves, and the split is the requirement. A tree whose modules contribute
 * nothing answers with an empty `entries` array and stays a valid manifest. A
 * tree whose modules do contribute answers with entries that name the artifact,
 * its media type and an absolute URL, and every one of those URLs resolves in
 * the router: an entry that points at a 404 is worse than no entry, because a
 * registry trusts it. Both well-known paths and the dot-free fallback serve the
 * same bytes, and the shell points at the fallback because a host can refuse
 * the canonical name before PHP runs.
 */
final class DiscoveryManifestTest extends TestCase
{
    use PreservesCache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->captureCache();
    }

    protected function tearDown(): void
    {
        $this->restoreCache();

        parent::tearDown();
    }

    #[Test]
    public function theArdManifestIsValidJsonWithNoContributors(): void
    {
        $response = self::handle(DiscoveryManifestAction::ARD_PATH, []);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json; charset=utf-8', $response->getHeader('Content-Type'));
        self::assertSame('public, max-age=3600', $response->getHeader('Cache-Control'));

        $manifest = self::decode($response->getContent());

        self::assertSame(DiscoverySpec::AiCatalog->value, $manifest['specVersion']);
        self::assertSame([], $manifest['entries'], 'A tree that contributes no artifact answers with an empty list, not an invented entry.');

        $host = $manifest['host'];

        self::assertIsArray($host);
        self::assertArrayHasKey('displayName', $host);
        self::assertIsString($host['displayName']);
        self::assertNotSame('', $host['displayName']);
    }

    #[Test]
    public function aContributorIsServedAsAnArdEntry(): void
    {
        $manifest = self::decode(self::handle(DiscoveryManifestAction::ARD_PATH, [self::contributor()])->getContent());
        $entries = $manifest['entries'];

        self::assertIsArray($entries);
        self::assertCount(1, $entries);

        $entry = $entries[0] ?? null;

        self::assertIsArray($entry);
        self::assertSame('urn:air:localhost:probe', $entry['identifier'], 'The publisher segment is the host that served the document.');
        self::assertSame('A probe artifact', $entry['displayName']);
        self::assertSame('application/json', $entry['type']);
        self::assertSame('http://localhost/probe.json', $entry['url']);
        self::assertSame('One line about the probe.', $entry['description']);
        self::assertSame(['what is the probe'], $entry['representativeQueries']);
    }

    #[Test]
    public function aThrowingContributorLeavesTheManifestValid(): void
    {
        $broken = new class () implements DiscoveryContributor {
            public function entries(): array
            {
                throw new RuntimeException('fixture failure');
            }
        };

        $response = self::handle(DiscoveryManifestAction::ARD_PATH, [$broken, self::contributor()]);
        $manifest = self::decode($response->getContent());
        $entries = $manifest['entries'];

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($entries);

        $identifiers = [];

        foreach ($entries as $entry) {
            self::assertIsArray($entry);
            $identifiers[] = $entry['identifier'];
        }

        self::assertSame(
            ['urn:air:localhost:probe'],
            $identifiers,
            'One module failure must not hide the entries the other modules own.',
        );
    }

    /**
     * The defect this exists for: an entry whose URL no route answers. The
     * registry is the installed tree, so the assertion is vacuous on a
     * kernel-only checkout and load-bearing on a deployment.
     */
    #[Test]
    public function everyContributedEntryResolvesInTheRouter(): void
    {
        $router = new Router([APP_BASE_PATH . '/src/Modules']);
        $manifest = self::decode(
            self::handle(DiscoveryManifestAction::ARD_PATH, null, DiscoveryEntryRegistry::fromModules())->getContent(),
        );
        $entries = $manifest['entries'];

        self::assertIsArray($entries);

        foreach ($entries as $entry) {
            self::assertIsArray($entry);
            $url = $entry['url'] ?? null;
            self::assertIsString($url);

            $path = parse_url($url, PHP_URL_PATH);

            self::assertIsString($path);
            self::assertTrue(
                $router->hasPath($path),
                sprintf('The manifest advertises %s, which no installed module routes.', $path),
            );
        }
    }

    #[Test]
    public function theAiCatalogPredecessorServesTheSameDocument(): void
    {
        $ard = self::handle(DiscoveryManifestAction::ARD_PATH, [self::contributor()]);
        $catalog = self::handle(DiscoveryManifestAction::AI_CATALOG_PATH, [self::contributor()]);

        self::assertSame($ard->getContent(), $catalog->getContent(), 'One manifest, two names; the bytes must not drift.');
        self::assertSame(
            'application/ai-catalog+json; charset=utf-8',
            $catalog->getHeader('Content-Type'),
            'The predecessor path keeps the media type its spec names.',
        );
    }

    /**
     * The regression this pins: `php -S -t public` answers a missing file from
     * the front controller only while no real directory shadows it. A Chrome
     * DevTools workspace file used to be tracked as
     * `public/.well-known/appspecific/com.chrome.devtools.json`, so the built-in
     * server answered both discovery paths with its own 404 and an agent
     * auditing a checkout found no catalog to validate. The file is ignored
     * now; this test keeps the router start honest for a checkout where the
     * browser has written the directory back.
     */
    #[Test]
    public function theDevServerAnswersTheWellKnownPaths(): void
    {
        $server = self::startDevServer();

        try {
            foreach ([
                DiscoveryManifestAction::ARD_PATH => 'application/json',
                DiscoveryManifestAction::AI_CATALOG_PATH => 'application/ai-catalog+json',
                DiscoveryManifestAction::FALLBACK_PATH => 'application/json',
            ] as $path => $mediaType) {
                [$status, $headers, $body] = self::get(self::$devUrl . $path);

                self::assertSame(200, $status, 'The dev server must answer ' . $path . '.');
                self::assertStringContainsString($mediaType, strtolower($headers));

                $manifest = self::decode($body);

                self::assertSame(
                    DiscoverySpec::AiCatalog->value,
                    $manifest['specVersion'],
                    'The path a dev origin answers is the manifest, not the server\'s 404.',
                );
                self::assertArrayHasKey('entries', $manifest);
            }
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    /**
     * A host that refuses every leading-dot path answers the canonical name
     * before PHP runs, so the manifest needs a name no such rule can match.
     * Same document, same cache header, plain JSON media type.
     */
    #[Test]
    public function theFallbackPathServesTheSameDocument(): void
    {
        $ard = self::handle(DiscoveryManifestAction::ARD_PATH, [self::contributor()]);
        $fallback = self::handle(DiscoveryManifestAction::FALLBACK_PATH, [self::contributor()]);

        self::assertSame(200, $fallback->getStatusCode());
        self::assertSame($ard->getContent(), $fallback->getContent());
        self::assertSame('application/json; charset=utf-8', $fallback->getHeader('Content-Type'));
        self::assertSame($ard->getHeader('Cache-Control'), $fallback->getHeader('Cache-Control'));
    }

    #[Test]
    public function theRouterServesEveryManifestPath(): void
    {
        $router = new Router([APP_BASE_PATH . '/src/Modules']);

        self::assertTrue($router->hasPath(DiscoveryManifestAction::ARD_PATH));
        self::assertTrue($router->hasPath(DiscoveryManifestAction::AI_CATALOG_PATH));
        self::assertTrue(
            $router->hasPath(DiscoveryManifestAction::FALLBACK_PATH),
            'The path the shell advertises must be one the tree answers.',
        );
    }

    #[Test]
    public function thePublicShellPointsAtTheArdManifest(): void
    {
        $html = FrontendLayout::render('Test', '<p>x</p>', theme: ThemeResolver::KERNEL_THEME);

        self::assertStringContainsString(
            '<link rel="ard" href="' . DiscoveryManifestAction::FALLBACK_PATH . '">',
            $html,
            'An agent reading the page needs the same pointer robots.txt carries, under a name the host serves.',
        );
    }

    /**
     * @param list<DiscoveryContributor>|null $contributors
     */
    private static function handle(string $path, ?array $contributors, ?DiscoveryEntryRegistry $registry = null): Response
    {
        $registry ??= DiscoveryEntryRegistry::fromContributors($contributors ?? []);

        return (new DiscoveryManifestAction($registry))->handle(Request::create('GET', $path));
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $body): array
    {
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private static function contributor(): DiscoveryContributor
    {
        return new class () implements DiscoveryContributor {
            public function entries(): array
            {
                return [new DiscoveryEntry(
                    name: 'probe',
                    displayName: 'A probe artifact',
                    type: 'application/json',
                    path: '/probe.json',
                    description: 'One line about the probe.',
                    queries: ['what is the probe'],
                )];
            }
        };
    }

    private static string $devUrl = '';

    /**
     * The real `php -S` the tree documents, started with the router `make dev`
     * uses. A subprocess rather than an in-process call, because the defect was
     * in the server's own path resolution and no in-process test can see it.
     *
     * @return resource
     */
    private static function startDevServer()
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);

        if (false === $probe) {
            self::fail(sprintf('Could not reserve a loopback port: %s (%d).', $error, $errno));
        }

        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $root = dirname(__DIR__, 2);

        $server = proc_open(
            [
                PHP_BINARY,
                '-d',
                'opcache.enable_cli=0',
                '-S',
                '127.0.0.1:' . $port,
                '-t',
                'public',
                'bin/dev/dev-server-router.php',
            ],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', '/dev/null', 'w'],
                2 => ['file', '/dev/null', 'w'],
            ],
            $pipes,
            $root,
        );

        if (!is_resource($server)) {
            self::fail('Could not start the dev server with php -S.');
        }

        self::$devUrl = 'http://127.0.0.1:' . $port;

        $deadline = microtime(true) + 5.0;

        while (microtime(true) < $deadline) {
            $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);

            if (is_resource($connection)) {
                fclose($connection);

                return $server;
            }

            usleep(20_000);
        }

        self::fail('The dev server did not accept a connection within five seconds.');
    }

    /**
     * @return array{int, string, string}
     */
    private static function get(string $url): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]);
        $body = file_get_contents($url, false, $context);
        $headers = implode("\n", $http_response_header);

        if (!is_string($body)) {
            self::fail('No response from ' . $url . '.');
        }

        preg_match('#^HTTP/\S+\s+(\d{3})#', $headers, $matches);

        return [(int) ($matches[1] ?? 0), $headers, $body];
    }
}
