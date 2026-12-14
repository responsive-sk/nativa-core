<?php

declare(strict_types = 1);

namespace Modules\Pages\Interfaces\HTTP;

use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Core\Application\Services\HomepageSectionRegistry;
use Modules\Core\Domain\Contracts\HomepageSurface;
use Modules\Core\Domain\Homepage;
use Modules\Core\Infrastructure\Attributes\AsHomepageSurface;
use Modules\Core\Interfaces\HTTP\FrontendLayout;
use Modules\Core\Interfaces\HTTP\PageContext;
use Modules\Core\Interfaces\HTTP\ThemeKernel;
use Modules\Markdown\Application\Services\MarkdownRenderer;
use Modules\Markdown\Interfaces\HTTP\Markdown\MarkdownBlockContext;
use Modules\Pages\Application\Services\PageCrudService;
use Modules\Pages\Domain\HomePageSlug;

/**
 * PagesHomepageSurface — the site root as a page the operator edits.
 *
 * The page is `storage/pages/home.md` (or the locale's directory), edited at
 * `/mark/pages/home/edit`. The surface renders its body at `/` and keeps the
 * kernel's route, shell, canonical URL and structured data.
 *
 * ## Why the priority is 10
 *
 * `Site` is the other landing surface, at priority 0. A tree that installs
 * both keeps the landing it had; removing `Site` is the explicit act that
 * hands `/` to Pages. That keeps a fresh clone unchanged and makes the
 * switch one command, not a silent reordering of two modules.
 *
 * ## Why it renders no questions and no form
 *
 * `PageCacheService::isCacheable()` refuses any body that carries the
 * visitor's CSRF token. A questions block or an embedded form prints one, so
 * a page that carried either would never be cached. The root is the one URL
 * a cache matters most for, so this surface renders the body alone. A page
 * that needs a form can still be read at its own slug.
 *
 * ## The opening band
 *
 * A module may fill the opening band through `HomepageSectionRegistry::hero()`,
 * exactly as the Site landing did. The page's own title is the floor: no
 * section, an empty answer, or a section that throws leaves it in place.
 *
 * ## What it does not decide
 *
 * A missing or unpublished home page falls back to the theme's homepage,
 * exactly as a tree with no surface does. The head fields come from the
 * page's front matter; the canonical is the locale root, which is where the
 * page is served.
 */
#[AsHomepageSurface(priority: 10)]
final class PagesHomepageSurface implements HomepageSurface
{
    public function homepage(PageContext $context): Homepage
    {
        $theme = ThemeKernel::for($context->theme);
        $mapper = ContentLocaleServices::mapper();
        $locale = $mapper->code($context->locale);
        $page = (new PageCrudService())->find(HomePageSlug::slug(), $locale);

        if (null === $page || true !== ($page['meta']['published'] ?? false)) {
            return new Homepage(content: $theme->homepage($context));
        }

        $title = self::title($page['meta']);
        $prefix = $theme->prefix();
        $body = (new MarkdownRenderer())->render(
            $page['body'],
            new MarkdownBlockContext($locale, $prefix, $context->request->getPathInfo()),
        );
        $hero = self::hero($context);

        return new Homepage(
            content: null === $hero
                ? '<section class="' . $prefix . '-section">'
                    . '<h1 class="' . $prefix . '-section__title">' . FrontendLayout::e($title) . '</h1>'
                    . '<div class="' . $prefix . '-article__body">' . $body . '</div>'
                    . '</section>'
                : $hero . '<section class="' . $prefix . '-section" id="sluzby">'
                    . '<div class="' . $prefix . '-article__body">' . $body . '</div>'
                    . '</section>',
            title: self::seoTitle($page['meta'], $title),
            description: self::seoDescription($page['meta']),
            lang: $mapper->languageCode($locale),
            hreflang: self::hreflang($context),
        );
    }

    /**
     * The opening band a module may own. The page's own title is the floor:
     * no section, an empty answer, or a section that throws all leave it in
     * place. The throw is logged and swallowed, because a decoration must not
     * turn the front door into a 500.
     */
    private static function hero(PageContext $context): ?string
    {
        $section = HomepageSectionRegistry::hero();

        if (null === $section) {
            return null;
        }

        try {
            $html = $section->render($context);
        } catch (\Throwable $e) {
            error_log('[pages] homepage section skipped: ' . $e->getMessage());

            return null;
        }

        return is_string($html) && '' !== trim($html) ? $html : null;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private static function title(array $meta): string
    {
        $title = $meta['title'] ?? null;

        return is_string($title) && '' !== trim($title) ? $title : ucfirst(HomePageSlug::slug());
    }

    /**
     * @param array<string, mixed> $meta
     */
    private static function seoTitle(array $meta, string $title): string
    {
        $seo = $meta['seo_title'] ?? null;
        $title = is_string($seo) && '' !== trim($seo) ? $seo : $title;

        return $title . ' — ' . FrontendLayout::brandSuffix();
    }

    /**
     * @param array<string, mixed> $meta
     */
    private static function seoDescription(array $meta): ?string
    {
        $description = $meta['seo_description'] ?? null;

        return is_string($description) && '' !== trim($description) ? $description : null;
    }

    /**
     * The locale roots this page answers, and only those with a published
     * home page: an alternate that falls back to the theme is not this page.
     *
     * @return array<string, string>
     */
    private static function hreflang(PageContext $context): array
    {
        $mapper = ContentLocaleServices::mapper();
        $base = $context->request->absoluteUrl('');
        $links = [];

        foreach ($mapper->locales() as $code) {
            $page = (new PageCrudService())->find(HomePageSlug::slug(), $code);

            if (null === $page || true !== ($page['meta']['published'] ?? false)) {
                continue;
            }

            $links[$mapper->languageCode($code)] = $base . $mapper->urlPrefix($code) . '/';
        }

        $default = $mapper->languageCode($mapper->defaultLocale());

        if (isset($links[$default])) {
            $links['x-default'] = $links[$default];
        }

        return $links;
    }
}
