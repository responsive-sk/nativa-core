<?php

declare(strict_types = 1);

namespace Modules\Blog\Tests;

use Modules\Core\Infrastructure\Paths\AppPaths;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * BlogNotFoundThemeTest: a 404 from the blog wears the active theme.
 *
 * Measured 2026-12-08 on an iskra site: `/blog/tato-neexistuje` answered 404 in
 * `kernel-shell` with the starter theme's `st-hero` classes, because four blog
 * actions built their own "not found" block and passed no theme to
 * `FrontendLayout::render`. Every other 404 in the app goes through
 * `ErrorPageRenderer`, which resolves the theme from the path and asks it for
 * `ThemeModule::errorContent()`; `PageViewAction` had already been moved over
 * for exactly this reason and its docblock names the bug.
 *
 * A rendered-response test would need the whole action stack, so this file
 * holds the two things that would regress alone: every one of those 404s goes
 * through the shared renderer, and none of them spells the starter's hero
 * classes. The article action still uses `st-article*` for its member gate,
 * which is a different surface and not an error page.
 *
 * Skips when the module is not installed; the tearDown guard is deliberate,
 * because PHPUnit runs it even after a skipped setUp.
 */
final class BlogNotFoundThemeTest extends TestCase
{
    /**
     * The actions that answer 404 for a missing article, author, category and
     * tag. `ArticlesEditAction` is not here: it answers in the panel's own
     * `CardboardLayout`, which is another surface with its own shell.
     *
     * A method rather than a constant: `NameOwnershipContractTest` counts const
     * declarations, and this is a gate's list, not a name the tree has to own.
     *
     * @return list<string>
     */
    private static function actions(): array
    {
        return [
            'BlogArticleAction.php',
            'AuthorProfileAction.php',
            'BlogCategoriesAction.php',
            'BlogTagsAction.php',
        ];
    }

    protected function setUp(): void
    {
        if (!is_dir(APP_BASE_PATH . '/src/Modules/Blog')) {
            $this->markTestSkipped('Blog is not installed, its 404 pages ship with this module.');
        }
    }

    protected function tearDown(): void
    {
        if (!is_dir(APP_BASE_PATH . '/src/Modules/Blog')) {
            $this->markTestSkipped('Blog is not installed, its 404 pages ship with this module.');
        }
    }

    #[Test]
    public function everyBlogNotFoundGoesThroughTheSharedThemeAwareRenderer(): void
    {
        foreach (self::actions() as $action) {
            $source = self::source($action);

            self::assertStringContainsString(
                'ErrorPageRenderer::response(',
                $source,
                $action . ' answers 404 without the shared renderer, so the page wears whatever theme the local markup names.',
            );
            self::assertStringNotContainsString(
                'class="st-hero',
                $source,
                $action . ' spells the starter theme\'s hero classes for its 404; that is the defect ErrorPageRenderer exists to prevent.',
            );
        }
    }

    private static function source(string $action): string
    {
        $path = AppPaths::instance()->join('modules', 'Blog', 'Interfaces', 'HTTP', 'Actions', $action);
        $source = is_file($path) ? file_get_contents($path) : false;

        self::assertIsString($source, $action . ' is missing, so this gate measured nothing.');

        return $source;
    }
}
