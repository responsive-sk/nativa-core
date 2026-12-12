<?php

declare(strict_types = 1);

namespace Modules\Blog\Tests;

use Modules\Blog\Application\Services\BlogArticlesService;
use Modules\Blog\Infrastructure\Persistence\Migrations\BlogDatabaseMigrator;
use Modules\Blog\Interfaces\HTTP\Actions\BlogArticleAction;
use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Settings\Infrastructure\Persistence\Migrations\SettingsDatabaseMigrator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SqliteDatabase;

/**
 * ArticleImageTest, an image written into an article body reaches the reader.
 *
 * The Markdown renderer once treated `![Alt](/storage/a.jpg)` as a literal `!`
 * next to a link, so a body full of photos shipped as a list of links.
 * `MarkdownImageTest` pins the renderer; this file pins the article surface
 * that uses it, because an action that renders the body by another path would
 * still show the old page.
 *
 * The fixture article is written into the tree's own `storage/blog` under a
 * slug no one else uses, the way `ArticleCoverDeletionTest` does, and removed
 * in tearDown. Every database the action touches is a temporary file, so the
 * test does not read a developer's configuration or count a real view.
 */
final class ArticleImageTest extends TestCase
{
    use SqliteDatabase;

    private string $slug = '';

    private string $locale = '';

    /** @var list<string> files and directories this test created */
    private array $created = [];

    /** @var array<string, string> env name → the value it had */
    private array $previousEnv = [];

    protected function setUp(): void
    {
        $this->pinSqliteDatabase();

        if (!is_dir(APP_BASE_PATH . '/src/Modules/Blog')) {
            $this->markTestSkipped('Blog is not installed.');
        }

        foreach (['settings', 'config', 'blog'] as $module) {
            $this->useTemporaryDatabase($module);
        }

        $quiet = $this->quietOutput();
        (new SettingsDatabaseMigrator(DatabaseConnectionManager::instance()->connection('settings')))->run($quiet);
        (new SettingsDatabaseMigrator(DatabaseConnectionManager::instance()->connection('config')))->run($quiet);
        (new BlogDatabaseMigrator(DatabaseConnectionManager::instance()->connection('blog')))->run($quiet);

        $this->locale = ContentLocaleServices::mapper()->defaultLocale();
        $this->slug = 'zz-test-article-image-' . bin2hex(random_bytes(4));

        $this->writeArticle($this->articleBody());
    }

    protected function tearDown(): void
    {
        if (is_dir(APP_BASE_PATH . '/src/Modules/Blog')) {
            foreach (array_reverse($this->created) as $path) {
                if (is_file($path)) {
                    unlink($path);
                } elseif (is_dir($path)) {
                    @rmdir($path);
                }
            }
        }

        $this->created = [];

        foreach (array_reverse($this->previousEnv, true) as $name => $value) {
            if ('' === $value) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }

        $this->previousEnv = [];

        AppPaths::resetInstance();
        DatabaseConnectionManager::resetInstance();

        $this->restoreDatabaseEnvironment();

        parent::tearDown();
    }

    #[Test]
    public function anImageInAnArticleBodyRendersAsAnImage(): void
    {
        $html = $this->renderArticle();

        self::assertStringContainsString(
            '<img src="/storage/blog-images/pages/test/photo.jpg" alt="A photo" loading="lazy">',
            $html,
            'The article body must carry the photo, not its Markdown source.',
        );
        self::assertStringNotContainsString(
            '!<a ',
            $html,
            'A stray `!` before an anchor is the exact defect this pins.',
        );
    }

    #[Test]
    public function anUnsafeImageSourceInAnArticleStaysLiteral(): void
    {
        $this->writeArticle('![Bad](javascript:alert(1))' . "\n");

        $html = $this->renderArticle();

        self::assertStringNotContainsString('src="javascript:', $html, 'An unsafe source must not become an image.');
        self::assertStringNotContainsString('href="javascript:', $html, 'An unsafe source must not become a link either.');
        self::assertStringContainsString('javascript:alert(1)', $html, 'The rejected source stays visible as text.');
    }

    private function articleBody(): string
    {
        return '## Photos' . "\n\n" . '![A photo](/storage/blog-images/pages/test/photo.jpg)' . "\n\n" . 'Text after.' . "\n";
    }

    private function renderArticle(): string
    {
        $request = Request::create('GET', '/blog/' . $this->slug);
        $request->setRouteParams(['slug' => $this->slug]);

        $response = (new BlogArticleAction())->handle($request);

        self::assertSame(200, $response->getStatusCode(), 'The fixture article must render, not 404.');

        return $response->getContent();
    }

    /**
     * Replace the fixture article's body, keeping the front matter that keeps
     * the cover generator out of the test.
     */
    private function writeArticle(string $body): void
    {
        $dir = AppPaths::instance()->storage(BlogArticlesService::directoryFor($this->locale));

        if (!is_dir($dir)) {
            mkdir($dir, 0o775, true);
            $this->created[] = $dir;
        }

        $front = [
            '---',
            'title: "Article image case ' . $this->slug . '"',
            'date: 2026-10-16',
            'published: true',
            'image: "/storage/blog-images/pages/test/cover.svg"',
            '---',
        ];

        $file = $dir . DIRECTORY_SEPARATOR . $this->slug . '.md';
        file_put_contents($file, implode("\n", $front) . "\n\n" . $body);

        if (!in_array($file, $this->created, true)) {
            $this->created[] = $file;
        }
    }

    private function useTemporaryDatabase(string $name): void
    {
        $this->previousEnv['DB_' . strtoupper($name)] = getenv('DB_' . strtoupper($name)) ?: '';
        putenv('DB_' . strtoupper($name) . '=' . sys_get_temp_dir() . '/nativa-article-image-' . $name . '-' . bin2hex(random_bytes(4)) . '.db');
        AppPaths::resetInstance();
        DatabaseConnectionManager::resetInstance();
    }

    private function quietOutput(): CliOutput
    {
        return new class () implements CliOutput {
            public function writeln(string $message): void
            {
            }
        };
    }
}
