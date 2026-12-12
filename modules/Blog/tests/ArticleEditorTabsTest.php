<?php

declare(strict_types = 1);

namespace Modules\Blog\Tests;

use Modules\Blog\Application\Services\BlogArticlesService;
use Modules\Blog\Infrastructure\Persistence\Migrations\BlogDatabaseMigrator;
use Modules\Blog\Interfaces\HTTP\Actions\ArticlesEditAction;
use Modules\Cardboard\Interfaces\HTTP\MarkTabs;
use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Core\Kernel\Contracts\RouterInterface;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Settings\Infrastructure\Persistence\Migrations\SettingsDatabaseMigrator;
use Modules\Users\Infrastructure\Persistence\Migrations\UsersDatabaseMigrator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\SqliteDatabase;

/**
 * ArticleEditorTabsTest — the article editor's tabs, and the tab a refusal opens.
 *
 * The editor was one column of eleven fields with a twenty-row body under it.
 * It now opens on Article, with Cover, Publishing and Content behind tabs.
 * Every field stays in the document, so the POST reads the same payload
 * whichever tab was open and a page with no script shows them stacked.
 *
 * The form is read through the action's own `form()` so the test drives the
 * installed class, and every database it touches (users, questions, blog,
 * settings) is a temporary file, so it never reads a developer's storage.
 *
 * Like every module test it drives the INSTALLED copy and skips when a module
 * it needs is absent.
 */
final class ArticleEditorTabsTest extends TestCase
{
    use SqliteDatabase;

    private string $slug = '';

    private string $locale = '';

    /** @var list<string> */
    private array $created = [];

    /** @var array<string, string> env name → the value it had */
    private array $previousEnv = [];

    protected function setUp(): void
    {
        $this->pinSqliteDatabase();

        parent::setUp();

        if (!class_exists(ArticlesEditAction::class) || !class_exists(MarkTabs::class)) {
            $this->markTestSkipped('The article editor is not installed.');
        }

        foreach (['settings', 'config', 'blog', 'users', 'questions'] as $module) {
            $this->useTemporaryDatabase($module);
        }

        $quiet = $this->quietOutput();
        $manager = DatabaseConnectionManager::instance();

        (new SettingsDatabaseMigrator($manager->connection('settings')))->run($quiet);
        (new SettingsDatabaseMigrator($manager->connection('config')))->run($quiet);
        (new BlogDatabaseMigrator($manager->connection('blog')))->run($quiet);
        (new UsersDatabaseMigrator($manager->connection('users')))->run($quiet);
        // Fully-qualified on purpose: Blog does not depend on Questions, and a
        // `use` line here would be a second install edge (Questions already
        // imports Blog) that the catalogue's cycle check would rightly refuse.
        // The editor's read-only question sidebar is the only reason the form
        // touches that database at all.
        // Questions is optional and absent from the export profile, and the
        // action skips the sidebar when the module is missing, so this does too.
        if (is_dir(APP_BASE_PATH . '/src/Modules/Questions')) {
            (new \Modules\Questions\Infrastructure\Persistence\Migrations\QuestionsDatabaseMigrator(
                $manager->connection('questions'),
            ))->run($quiet);
        }

        $this->locale = ContentLocaleServices::mapper()->defaultLocale();
        $this->slug = 'zz-article-tabs-' . bin2hex(random_bytes(4));

        $this->writeArticle();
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
    public function theArticleEditorIsFourTabs(): void
    {
        $html = $this->form();

        self::assertMatchesRegularExpression(
            '/data-tab="details".*data-tab="cover".*data-tab="publishing".*data-tab="content"/s',
            $html,
            'The tabs appear as Article, Cover, Publishing and Content.',
        );
        self::assertMatchesRegularExpression(
            '/class="m-tabs__btn m-tabs__btn--active"[^>]*id="tab-details"/',
            $html,
            'The editor opens on Article.',
        );

        foreach (['details', 'cover', 'publishing', 'content'] as $key) {
            self::assertStringContainsString(
                'id="panel-' . $key . '"',
                $html,
                'The ' . $key . ' panel is in the document, so a page with no script still posts it.',
            );
        }

        self::assertStringContainsString('data-mark-tabs', $html, 'The bar is the script marker.');
    }

    #[Test]
    public function everyFieldStaysInTheDocument(): void
    {
        $html = $this->form();

        foreach ([
            'title', 'slug', 'date', 'category', 'tags', 'excerpt', 'author_email',
            'image', 'members_only', 'published', 'translation', 'body',
        ] as $name) {
            self::assertStringContainsString(
                'name="' . $name . '"',
                $html,
                'The ' . $name . ' field must survive the split, whichever tab is open.',
            );
        }
    }

    #[Test]
    public function aRefusedBodyOpensTheContentTab(): void
    {
        $method = new ReflectionMethod(ArticlesEditAction::class, 'refusedStage');
        $action = new ArticlesEditAction($this->routing());

        self::assertSame(
            'content',
            $method->invoke($action, ['title' => 'Tab case', 'date' => '2026-12-06', 'body' => '']),
            'A refused body names the tab that holds it.',
        );
        self::assertSame(
            'details',
            $method->invoke($action, ['title' => '', 'date' => '2026-12-06', 'body' => '']),
            'A refused title names Article, because that is where the first message points.',
        );

        $html = $this->form('content');

        self::assertMatchesRegularExpression(
            '/class="m-tabs__btn m-tabs__btn--active"[^>]*id="tab-content"/',
            $html,
            'The tab that holds the refused field is the one the form opens on.',
        );
    }

    private function form(?string $refusedStage = null): string
    {
        $method = new ReflectionMethod(ArticlesEditAction::class, 'form');

        return (string) $method->invoke(
            new ArticlesEditAction($this->routing()),
            ['meta' => ['title' => 'Tab case', 'date' => '2026-12-06'], 'body' => 'Body'],
            $this->slug,
            $this->locale,
            [],
            [],
            null,
            $refusedStage,
        );
    }

    private function routing(): RouterInterface
    {
        return new class () implements RouterInterface {
            public function match(Request $request): ?array
            {
                return null;
            }

            public function url(string $name, array $params = []): string
            {
                return match ($name) {
                    'articles.index' => '/mark/articles',
                    'articles.edit' => '/mark/articles/' . (string) ($params['slug'] ?? '') . '/edit',
                    default => '/mark/stub/' . $name,
                };
            }
        };
    }

    private function writeArticle(): void
    {
        $dir = AppPaths::instance()->storage(BlogArticlesService::directoryFor($this->locale));

        if (!is_dir($dir)) {
            mkdir($dir, 0o775, true);
            $this->created[] = $dir;
        }

        $front = [
            '---',
            'title: "Article tabs case ' . $this->slug . '"',
            'date: 2026-12-06',
            'published: true',
            '---',
        ];

        $file = $dir . DIRECTORY_SEPARATOR . $this->slug . '.md';
        file_put_contents($file, implode("\n", $front) . "\n\nBody\n");

        if (!in_array($file, $this->created, true)) {
            $this->created[] = $file;
        }
    }

    private function useTemporaryDatabase(string $name): void
    {
        $key = 'DB_' . strtoupper($name);
        $this->previousEnv[$key] = getenv($key) ?: '';
        putenv($key . '=' . sys_get_temp_dir() . '/nativa-article-tabs-' . $name . '-' . bin2hex(random_bytes(4)) . '.db');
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
