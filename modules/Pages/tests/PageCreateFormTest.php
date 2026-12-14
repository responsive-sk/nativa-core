<?php

declare(strict_types = 1);

namespace Modules\Pages\Tests;

use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Kernel\Contracts\RouterInterface;
use Modules\Pages\Application\Services\PageCrudService;
use Modules\Pages\Interfaces\HTTP\Actions\PagesCreateAction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\AuditDatabase;

/**
 * PageCreateFormTest — what /mark/pages/create makes, and what it refuses.
 *
 * The editor and the validation messages had pins of their own; the create
 * action had none. Its two behaviours that nothing held were the derived slug
 * (an empty `slug` field is not an error, the title becomes one) and the
 * refusal of a slug a live page or one of its aliases already answers, which
 * is what keeps a create from shadowing a working redirect.
 *
 * Like every module test it drives the INSTALLED copy and skips when the
 * module is absent. The fixtures are written into the tree's own
 * `storage/pages/` under slugs no one else uses, and removed in tearDown.
 */
final class PageCreateFormTest extends TestCase
{
    use AuditDatabase;

    private RouterInterface $router;

    /** @var list<array{string, string}> slug and locale of every page created */
    private array $saved = [];

    private string $locale = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (!is_dir(APP_BASE_PATH . '/src/Modules/Pages')) {
            $this->markTestSkipped('Pages is not installed.');
        }

        // A create writes an audit row; it belongs in this test's log, not in
        // the install's history.
        $this->useAuditDatabase();

        $this->locale = ContentLocaleServices::mapper()->defaultLocale();
        $this->router = new class implements RouterInterface {
            public function match(Request $request): ?array
            {
                return null;
            }

            public function url(string $name, array $params = []): string
            {
                return match ($name) {
                    'pages.index' => '/mark/pages',
                    'pages.create' => '/mark/pages/create',
                    default => '/mark/stub/' . $name,
                };
            }
        };
    }

    protected function tearDown(): void
    {
        if (is_dir(APP_BASE_PATH . '/src/Modules/Pages')) {
            $service = new PageCrudService();

            foreach ($this->saved as [$slug, $locale]) {
                $service->delete($slug, $locale);
            }
        }

        $this->saved = [];

        $this->releaseAuditDatabase();

        parent::tearDown();
    }

    #[Test]
    public function aTitleWithNoSlugGetsADerivedOne(): void
    {
        $title = 'Create form case ' . bin2hex(random_bytes(4));
        $expected = (new PageCrudService())->generateSlug($title);

        self::assertNotSame('', $expected, 'The fixture title has to derive a slug, or the test proves nothing.');

        $response = (new PagesCreateAction($this->router))->handle(
            self::request(['title' => $title, 'slug' => '', 'body' => 'Body']),
        );

        self::assertSame(302, $response->getStatusCode(), 'A created page redirects to the index.');

        $this->saved[] = [$expected, $this->locale];

        $page = (new PageCrudService())->find($expected, $this->locale);

        self::assertNotNull($page, 'A blank slug field must not stop the page being created.');
        self::assertSame($title, $page['meta']['title']);
    }

    #[Test]
    public function aSlugAPageOrAliasAlreadyAnswersIsRefused(): void
    {
        $service = new PageCrudService();
        $slug = 'create-taken-' . bin2hex(random_bytes(4));
        $alias = 'create-alias-' . bin2hex(random_bytes(4));
        $owner = 'create-alias-owner-' . bin2hex(random_bytes(4));

        $service->save($slug, ['title' => 'Taken', 'published' => true], 'Body.', $this->locale);
        $this->saved[] = [$slug, $this->locale];

        $service->save(
            $owner,
            ['title' => 'Alias owner', 'published' => true, 'aliases' => [$alias]],
            'Body.',
            $this->locale,
        );
        $this->saved[] = [$owner, $this->locale];

        foreach ([$slug, $alias] as $taken) {
            $response = (new PagesCreateAction($this->router))->handle(
                self::request(['title' => 'Second page', 'slug' => $taken, 'body' => 'Body']),
            );

            self::assertSame(400, $response->getStatusCode(), 'A taken slug has to be refused.');
            self::assertStringContainsString(
                'Slug is already in use (as a page or a redirect).',
                $response->getContent(),
            );
        }

        self::assertSame('Taken', $service->find($slug, $this->locale)['meta']['title']);
    }

    /**
     * @param array<string, string> $body
     */
    private static function request(array $body): Request
    {
        $request = Request::create('POST', '/mark/pages/create', ['locale' => 'sk'], $body);
        $request->setAttribute('locale', 'sk_SK');

        return $request;
    }
}
