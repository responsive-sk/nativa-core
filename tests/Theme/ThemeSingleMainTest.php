<?php

declare(strict_types = 1);

namespace Tests\Theme;

use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Interfaces\HTTP\FrontendLayout;
use Modules\Core\Interfaces\HTTP\PageContext;
use Modules\Core\Interfaces\HTTP\ThemeRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ThemeSingleMainTest: one page, one main landmark.
 *
 * `FrontendLayout::render` wraps a surface in `pageWrap()` once. A theme that
 * wraps its own surface again nests `<main>` inside `<main>`, and every
 * stylesheet that gives the column a gutter then subtracts it twice, which is
 * how a phone ends up with a 341 px column on a 500 px screen.
 *
 * Two halves, because the defect has two ways back in. The source half reads
 * the catalogue and the kernel's own theme, and fails on a call either makes
 * to its own `pageWrap()`; it needs no installed module, so the kernel-only
 * export still checks the catalogue it ships. The render half walks the installed themes, renders the
 * tags surface through the layout and counts the landmark in the document, so
 * a theme whose markup grew a `<main>` by another route is caught too.
 *
 * The render half skips when no theme is installed, and the skip sits in the
 * test rather than in `setUp()` because the source half must keep running in a
 * tree with no installed slice.
 */
final class ThemeSingleMainTest extends TestCase
{
    /**
     * A theme may own the element through `pageWrap()` and must not author a
     * second one. The call is the whole defect: a surface that writes the tag
     * by hand fails the render half.
     */
    #[Test]
    public function noThemeWrapsItsOwnContent(): void
    {
        $files = [];

        foreach (['/modules/Themes/*/Theme/*.php', '/src/Modules/KernelTheme/Theme/*.php'] as $pattern) {
            foreach (glob(APP_BASE_PATH . $pattern) ?: [] as $file) {
                $files[] = $file;
            }
        }

        if ([] === $files) {
            $this->markTestSkipped('No theme catalogue in this tree.');
        }

        $offenders = [];

        foreach ($files as $file) {
            $source = file_get_contents($file);

            if (false === $source) {
                $this->fail('Could not read ' . $file);
            }

            $calls = substr_count($source, '$this->pageWrap(');

            if ($calls > 0) {
                $offenders[] = basename(\dirname($file, 2)) . ': ' . $calls . ' call(s)';
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'FrontendLayout::render owns the only wrap. A theme that calls its own '
            . 'pageWrap() nests <main> inside <main>: ' . implode(', ', $offenders),
        );
    }

    /**
     * The tags surface is the one every theme renders from a small context,
     * with no search field and no locale service behind it, so every installed
     * theme can answer it in a kernel test.
     */
    #[Test]
    public function everyInstalledThemeRendersOneMain(): void
    {
        $themes = ThemeRegistry::all();

        if ([] === $themes) {
            $this->markTestSkipped('No theme module is installed — run `php bin/nativa module:add Themes` and the theme slice.');
        }

        foreach (array_keys($themes) as $name) {
            $theme = ThemeRegistry::get($name);

            if (null === $theme) {
                $this->fail('Theme ' . $name . ' is registered and did not construct.');
            }

            $context = PageContext::forBlogTags(
                Request::create('GET', '/blog/tag/php'),
                $name,
                'sk',
                ['php'],
                ['php' => 1],
                tag: 'php',
            );

            $surface = $theme->blogTags($context);
            $page = FrontendLayout::render(
                'Test',
                $surface,
                currentPath: '/blog/tag/php',
                theme: $name,
            );

            $this->assertSame(
                0,
                substr_count($surface, '<main'),
                $name . ' wraps its own tags surface: FrontendLayout::render owns the only <main>.',
            );
            $this->assertSame(
                1,
                substr_count($page, '<main'),
                $name . ' must render exactly one <main> in the document.',
            );
        }
    }
}
