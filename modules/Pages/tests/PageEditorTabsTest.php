<?php

declare(strict_types = 1);

namespace Modules\Pages\Tests;

use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Kernel\Contracts\RouterInterface;
use Modules\Pages\Application\Services\PageCrudService;
use Modules\Pages\Interfaces\HTTP\Actions\PagesCreateAction;
use Modules\Pages\Interfaces\HTTP\Actions\PagesEditAction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\AuditDatabase;

/**
 * PageEditorTabsTest — the page editor's tabs, and the tab a refusal opens.
 *
 * The editor was one column of ten fields with a twenty-row body at the end.
 * It now opens on Page with SEO, Cover and Content behind tabs; every field
 * stays in the document, so the POST reads the same payload whichever tab was
 * open and a page with no script shows them stacked.
 *
 * Like every module test it drives the INSTALLED copy and skips when the module
 * is absent.
 */
final class PageEditorTabsTest extends TestCase
{
    use AuditDatabase;

    private RouterInterface $router;

    /** @var list<string> */
    private array $slugs = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!is_dir(APP_BASE_PATH . '/src/Modules/Pages')) {
            $this->markTestSkipped('Pages is not installed.');
        }

        // The tab tests create and edit pages, which is audit history.
        $this->useAuditDatabase();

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
                    'pages.edit' => '/mark/pages/' . (string) ($params['slug'] ?? '') . '/edit',
                    default => '/mark/stub/' . $name,
                };
            }
        };
    }

    protected function tearDown(): void
    {
        foreach ($this->slugs as $slug) {
            $file = APP_BASE_PATH . '/storage/pages/' . $slug . '.md';

            if (is_file($file)) {
                unlink($file);
            }
        }

        $this->releaseAuditDatabase();

        parent::tearDown();
    }

    #[Test]
    public function thePageEditorIsFourTabs(): void
    {
        $html = $this->createAndOpen();

        self::assertMatchesRegularExpression(
            '/data-tab="details".*data-tab="seo".*data-tab="cover".*data-tab="content"/s',
            $html,
            'The tabs appear as Page, SEO, Cover and Content.',
        );
        self::assertMatchesRegularExpression(
            '/class="m-tabs__btn m-tabs__btn--active"[^>]*id="tab-details"/',
            $html,
            'The editor opens on Page.',
        );

        foreach (['details', 'seo', 'cover', 'content'] as $key) {
            self::assertStringContainsString(
                'id="panel-' . $key . '"',
                $html,
                'The ' . $key . ' panel is in the document, so a page with no script still posts it.',
            );
        }

        self::assertStringContainsString('name="title"', $html);
        self::assertStringContainsString('name="seo_description"', $html);
        self::assertStringContainsString('name="image"', $html);
        self::assertStringContainsString('name="body"', $html);
        self::assertStringContainsString('data-mark-tabs', $html, 'The bar is the script marker.');
    }

    #[Test]
    public function aRefusedBodyOpensTheContentTab(): void
    {
        $slug = $this->create();

        $response = (new PagesEditAction($this->router))->handle(
            self::request('POST', ['body' => ''], $slug),
        );

        self::assertSame(400, $response->getStatusCode());

        $html = $response->getContent();

        self::assertStringContainsString('Content is required.', $html);
        self::assertMatchesRegularExpression(
            '/class="m-tabs__btn m-tabs__btn--active"[^>]*id="tab-content"/',
            $html,
            'The tab that holds the refused field is the one the form opens on.',
        );
    }

    #[Test]
    public function theEditorOffersTheQuestionsToggle(): void
    {
        $slug = $this->create();

        (new PageCrudService())->save($slug, [
            'title' => 'Page tabs case',
            'published' => true,
            'questions' => false,
        ], 'Body', 'sk_SK');

        $response = (new PagesEditAction($this->router))->handle(
            self::request('GET', [], $slug),
        );

        self::assertSame(200, $response->getStatusCode());

        $html = $response->getContent();

        self::assertStringContainsString(
            'name="questions_submitted"',
            $html,
            'The hidden marker keeps an unticked box an answer rather than a missing field.',
        );
        self::assertStringContainsString(
            'name="questions"',
            $html,
            'A page can turn its reader questions off from the editor.',
        );
        self::assertStringNotContainsString(
            'id="questions" name="questions" value="1" checked',
            $html,
            'A page whose questions are off opens with the box unticked, so saving does not turn it back on.',
        );
    }

    private function createAndOpen(): string
    {
        $slug = $this->create();

        $response = (new PagesEditAction($this->router))->handle(
            self::request('GET', [], $slug),
        );

        self::assertSame(200, $response->getStatusCode());

        return $response->getContent();
    }

    private function create(): string
    {
        $slug = 'zz-page-tabs-' . bin2hex(random_bytes(4));
        $this->slugs[] = $slug;

        $status = (new PagesCreateAction($this->router))->handle(self::request('POST', [
            'title' => 'Page tabs case',
            'slug' => $slug,
            'body' => 'Body',
            'published' => '1',
        ]))->getStatusCode();

        self::assertSame(302, $status, 'The fixture page has to exist before the editor opens.');
        self::assertNotNull((new PageCrudService())->find($slug, 'sk_SK'));

        return $slug;
    }

    /**
     * @param array<string, string> $body
     */
    private static function request(string $method, array $body, ?string $slug = null): Request
    {
        $request = Request::create($method, '/mark/pages', ['locale' => 'sk'], $body);
        $request->setAttribute('locale', 'sk_SK');

        if (null !== $slug) {
            $request->setRouteParams(['slug' => $slug]);
        }

        return $request;
    }
}
