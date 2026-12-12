<?php

declare(strict_types = 1);

namespace Modules\Glossary\Tests;

use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Kernel\Contracts\RouterInterface;
use Modules\Glossary\Application\Services\GlossaryUrl;
use Modules\Glossary\Interfaces\HTTP\Actions\MarkGlossaryAction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * MarkGlossaryTest — the panel writes, lists and removes a term.
 *
 * The fixtures are terms under unique slugs in the tree's own
 * `storage/glossary/` (the action constructs its catalog from the real path,
 * exactly as the running panel does) and every one of them is deleted in
 * tearDown, including on a failure halfway through.
 */
final class MarkGlossaryTest extends TestCase
{
    /** @var list<string> slugs written during the test */
    private array $saved = [];

    protected function setUp(): void
    {
        if (!is_dir(APP_BASE_PATH . '/src/Modules/Glossary')) {
            $this->markTestSkipped('Glossary is not installed.');
        }
    }

    protected function tearDown(): void
    {
        if (!is_dir(APP_BASE_PATH . '/src/Modules/Glossary')) {
            return;
        }

        foreach ($this->saved as $slug) {
            foreach ([GlossaryUrl::FAMILY, GlossaryUrl::FAMILY . '/en'] as $directory) {
                $file = APP_BASE_PATH . '/storage/' . $directory . '/' . $slug . '.md';

                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        $this->saved = [];
    }

    #[Test]
    public function aTermIsSavedListedAndDeleted(): void
    {
        $slug = 'test-term-' . bin2hex(random_bytes(4));
        $action = new MarkGlossaryAction(self::router());

        $response = $action->save(self::request([
            'locale' => 'sk',
            'original' => '',
            'term' => 'Testovací pojem',
            'slug' => $slug,
            'body' => 'Prvá veta definície.',
            'aliases' => 'alias, druhy alias',
            'translation' => '',
        ]));

        $this->saved[] = $slug;

        self::assertSame(302, $response->getStatusCode());
        self::assertFileExists(APP_BASE_PATH . '/storage/glossary/' . $slug . '.md');

        $page = $action->handle(self::request([], 'GET', '/mark/glossary', ['locale' => 'sk']));

        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('Testovací pojem', $page->getContent());
        self::assertStringContainsString('alias, druhy alias', $page->getContent());

        $deleted = $action->remove(self::request([
            'locale' => 'sk',
            'slug' => $slug,
        ], 'POST', '/mark/glossary/delete'));

        self::assertSame(302, $deleted->getStatusCode());
        self::assertFileDoesNotExist(APP_BASE_PATH . '/storage/glossary/' . $slug . '.md');
    }

    #[Test]
    public function aSlugTakenByAnotherTermIsRefusedAndNothingIsWritten(): void
    {
        $slug = 'test-term-' . bin2hex(random_bytes(4));
        $action = new MarkGlossaryAction(self::router());

        $action->save(self::request([
            'locale' => 'sk',
            'original' => '',
            'term' => 'Prvý',
            'slug' => $slug,
            'body' => 'Definícia.',
            'aliases' => '',
            'translation' => '',
        ]));

        $this->saved[] = $slug;

        $before = (string) file_get_contents(APP_BASE_PATH . '/storage/glossary/' . $slug . '.md');

        $refused = $action->save(self::request([
            'locale' => 'sk',
            'original' => '',
            'term' => 'Druhý',
            'slug' => $slug,
            'body' => 'Iná definícia.',
            'aliases' => '',
            'translation' => '',
        ]));

        self::assertSame(302, $refused->getStatusCode());
        self::assertStringContainsString('error=', (string) $refused->getHeaders()['Location']);
        self::assertSame($before, (string) file_get_contents(APP_BASE_PATH . '/storage/glossary/' . $slug . '.md'));
    }

    private static function router(): RouterInterface
    {
        return new class implements RouterInterface {
            public function match(Request $request): ?array
            {
                return null;
            }

            public function url(string $name, array $params = []): string
            {
                return match ($name) {
                    'glossary.admin' => '/mark/glossary',
                    'glossary.admin.save' => '/mark/glossary/save',
                    'glossary.admin.delete' => '/mark/glossary/delete',
                    default => '/mark/stub/' . $name,
                };
            }
        };
    }

    /**
     * @param array<string, string> $body
     */
    private static function request(array $body, string $method = 'POST', string $path = '/mark/glossary/save', array $query = []): Request
    {
        $request = Request::create($method, $path, $query, $body);
        $request->setAttribute('locale', 'sk_SK');

        return $request;
    }
}
