<?php

declare(strict_types = 1);

namespace Modules\Glossary\Interfaces\HTTP\Actions;

use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\FrontendLayout;
use Modules\Core\Interfaces\HTTP\ThemeKernel;
use Modules\Core\Interfaces\HTTP\ThemeResolver;
use Modules\Glossary\Application\Services\GlossaryCatalog;
use Modules\Glossary\Application\Services\GlossaryUrl;
use Modules\Glossary\Domain\Term;

/**
 * GlossaryIndexAction — GET /slovnik and GET /glossary.
 *
 * The glossary is indexable: a term's canonical definition is the page a
 * reader (and a crawler) is looking for, so unlike the blog's tag cloud these
 * pages carry a canonical URL and their rows are in `/sitemap.xml`.
 *
 * The route decides the LANGUAGE, not the visitor: `/glossary` is English even
 * for a Slovak session, exactly as `/slovnik` is Slovak even for an English
 * one. That is why the two routes pass their language in rather than reading
 * `locale` — and why the pair declares itself through hreflang, so a crawler
 * reads `/slovnik` and `/en/glossary` as one document in two languages.
 */
#[Route(path: GlossaryUrl::SLOVAK_PATH, method: 'GET', name: 'glossary.index', handlerMethod: 'slovak')]
#[Route(path: GlossaryUrl::ENGLISH_PATH, method: 'GET', name: 'glossary.index.en', handlerMethod: 'english')]
final readonly class GlossaryIndexAction
{
    public function __construct(private GlossaryCatalog $catalog = new GlossaryCatalog())
    {
    }

    public function slovak(Request $request): Response
    {
        return $this->render($request, GlossaryUrl::SLOVAK_PATH);
    }

    public function english(Request $request): Response
    {
        return $this->render($request, GlossaryUrl::ENGLISH_PATH);
    }

    private function render(Request $request, string $surfacePath): Response
    {
        $language = GlossaryUrl::language($surfacePath);
        $locale = GlossaryUrl::localeCode($language);
        $theme = (new ThemeResolver())->resolve($request);
        $terms = $this->catalog->all($locale);

        return Response::html(FrontendLayout::render(
            GlossaryUrl::name($language) . ' — ' . FrontendLayout::brandSuffix(),
            $this->content(ThemeKernel::for($theme)->prefix(), $language, $terms),
            description: $this->description($language),
            currentPath: $request->getPathInfo(),
            canonicalUrl: $request->absoluteUrl(GlossaryUrl::index($language)),
            lang: $language,
            noindex: false,
            theme: $theme,
        ));
    }

    private function description(string $language): string
    {
        return 'sk' === $language
            ? 'Pojmy, ktoré tento web používa, a ich definície.'
            : 'The terms this site uses, and what they mean.';
    }

    /**
     * @param list<Term> $terms
     */
    private function content(string $prefix, string $language, array $terms): string
    {
        $html = '<section class="' . $prefix . '-section">'
            . '<h1 class="' . $prefix . '-section__title">' . FrontendLayout::e(GlossaryUrl::name($language)) . '</h1>'
            . '<p>' . FrontendLayout::e($this->description($language)) . '</p>';

        if ([] === $terms) {
            return $html . '</section>';
        }

        $html .= '<div class="' . $prefix . '-article__body"><dl>';

        foreach ($terms as $term) {
            $html .= '<dt><a href="' . FrontendLayout::e(GlossaryUrl::term($language, $term->slug)) . '">'
                . FrontendLayout::e($term->term) . '</a></dt>'
                . '<dd>' . FrontendLayout::e($term->definition) . '</dd>';
        }

        return $html . '</dl></div></section>';
    }
}
