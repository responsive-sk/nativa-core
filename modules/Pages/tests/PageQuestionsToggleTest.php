<?php

declare(strict_types = 1);

namespace Modules\Pages\Tests;

use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Pages\Application\Services\PageCrudService;
use Modules\Pages\Interfaces\HTTP\Actions\PageViewAction;
use Modules\Settings\Infrastructure\Persistence\Migrations\SettingsDatabaseMigrator;
use Modules\Settings\Interfaces\HTTP\SettingsServices;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SqliteDatabase;

/**
 * PageQuestionsToggleTest, a page can turn its reader questions off.
 *
 * The questions box was appended to every page the moment Questions was
 * installed, so a product or contact page carried a reader forum nobody asked
 * for and the editor had no word to say about it. `questions: false` in the
 * front matter is that word, and the default stays on: a page that says
 * nothing keeps the box it always had.
 *
 * The check reads the rendered page, not the meta array, because the defect
 * this replaces was a block that rendered regardless of what the page said.
 */
final class PageQuestionsToggleTest extends TestCase
{
    use SqliteDatabase;

    private string $tmpDir = '';

    private string $slug = '';

    private string $locale = '';

    protected function setUp(): void
    {
        $this->pinSqliteDatabase();

        if (!class_exists(PageViewAction::class)) {
            $this->markTestSkipped('Pages is not installed.');
        }

        if (!class_exists(\Modules\Questions\Interfaces\HTTP\QuestionBlockRenderer::class)) {
            $this->markTestSkipped('Questions is not installed — there is no box to turn off.');
        }

        $this->tmpDir = sys_get_temp_dir() . '/nativa-page-questions-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o775, true);

        putenv('DB_CONFIG=' . $this->tmpDir . '/config.db');
        DatabaseConnectionManager::resetInstance();
        SettingsServices::reset();

        $pdo = new \PDO('sqlite:' . $this->tmpDir . '/config.db');
        (new SettingsDatabaseMigrator($pdo))->run($this->quietOutput());

        $this->locale = ContentLocaleServices::mapper()->defaultLocale();
        $this->slug = 'questions-page-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (is_dir(APP_BASE_PATH . '/src/Modules/Pages')) {
            if ('' !== $this->slug) {
                (new PageCrudService())->delete($this->slug, $this->locale);
            }

            SettingsServices::reset();

            putenv('DB_CONFIG');
            DatabaseConnectionManager::resetInstance();

            foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($this->tmpDir);
        }

        $this->restoreDatabaseEnvironment();

        parent::tearDown();
    }

    #[Test]
    public function aPageCanTurnItsQuestionsOff(): void
    {
        $this->save(['title' => 'Quiet page', 'published' => true, 'questions' => false]);

        $html = $this->renderPage();

        self::assertStringNotContainsString(
            'id="questions"',
            $html,
            'A page that turned its questions off must render no box.',
        );
        self::assertStringNotContainsString(
            '-questions__title',
            $html,
            'The box is absent, not merely empty: a title is the block, an empty list is not.',
        );
    }

    #[Test]
    public function aPageWithoutTheKeyKeepsItsQuestions(): void
    {
        $this->save(['title' => 'Loud page', 'published' => true]);

        $html = $this->renderPage();

        self::assertStringContainsString(
            'id="questions"',
            $html,
            'The default is on, so a page that said nothing keeps the box it always had.',
        );
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function save(array $meta): void
    {
        (new PageCrudService())->save($this->slug, $meta, 'Text of the page.' . "\n", $this->locale);
    }

    private function renderPage(): string
    {
        $request = Request::create('GET', '/' . $this->slug);
        $request->setRouteParams(['slug' => $this->slug]);

        $response = (new PageViewAction())->handle($request);

        self::assertSame(200, $response->getStatusCode(), 'The fixture page must render, not 404.');

        return $response->getContent();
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
