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
 * PageImageTest, an image written into a page body reaches the reader intact.
 *
 * The Markdown renderer once treated `![Alt](/storage/a.jpg)` as a literal `!`
 * next to a link, so a gallery page shipped as a list of links instead of the
 * photos its editor wrote. `MarkdownImageTest` pins the renderer; this file
 * pins the page surface that uses it, because a renderer that is correct in a
 * unit test and bypassed by the action would still show the old page.
 */
final class PageImageTest extends TestCase
{
    use SqliteDatabase;

    private string $tmpDir = '';

    private string $slug = '';

    private string $locale = '';

    protected function setUp(): void
    {
        $this->pinSqliteDatabase();

        if (!class_exists(PageViewAction::class)) {
            $this->markTestSkipped('Pages is not installed — the page surface ships with this module.');
        }

        $this->tmpDir = sys_get_temp_dir() . '/nativa-page-image-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o775, true);

        putenv('DB_CONFIG=' . $this->tmpDir . '/config.db');
        DatabaseConnectionManager::resetInstance();
        SettingsServices::reset();

        $pdo = new \PDO('sqlite:' . $this->tmpDir . '/config.db');
        (new SettingsDatabaseMigrator($pdo))->run($this->quietOutput());

        $this->locale = ContentLocaleServices::mapper()->defaultLocale();
        $this->slug = 'image-page-' . bin2hex(random_bytes(4));

        (new PageCrudService())->save($this->slug, [
            'title' => 'Gallery page',
            'published' => true,
        ], '## Photos' . "\n\n" . '![A photo](/storage/blog-images/pages/test/photo.jpg)' . "\n\n" . 'Text after.' . "\n", $this->locale);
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
    public function anImageInAPageBodyRendersAsAnImage(): void
    {
        $html = $this->renderPage();

        self::assertStringContainsString(
            '<img src="/storage/blog-images/pages/test/photo.jpg" alt="A photo" loading="lazy">',
            $html,
            'The page body must carry the photo, not its Markdown source.',
        );
        self::assertStringNotContainsString(
            '!<a ',
            $html,
            'A stray `!` before an anchor is the exact defect this pins.',
        );
    }

    #[Test]
    public function anUnsafeImageSourceInAPageStaysLiteral(): void
    {
        (new PageCrudService())->save($this->slug, [
            'title' => 'Gallery page',
            'published' => true,
        ], '![Bad](javascript:alert(1))' . "\n", $this->locale);

        $html = $this->renderPage();

        self::assertStringNotContainsString('src="javascript:', $html, 'An unsafe source must not become an image.');
        self::assertStringNotContainsString('href="javascript:', $html, 'An unsafe source must not become a link either.');
        self::assertStringContainsString('javascript:alert(1)', $html, 'The rejected source stays visible as text.');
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
