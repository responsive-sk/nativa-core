<?php

declare(strict_types = 1);

namespace Modules\Glossary\Interfaces\HTTP\Actions;

use Modules\Core\Domain\Slug;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\ErrorPageRenderer;
use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Core\Interfaces\HTTP\FrontendLayout;
use Modules\Core\Interfaces\HTTP\ThemeKernel;
use Modules\Core\Interfaces\HTTP\ThemeResolver;
use Modules\Glossary\Application\Services\GlossaryCatalog;
use Modules\Glossary\Application\Services\GlossaryUrl;
use Modules\Glossary\Domain\Term;
use Modules\Locales\Domain\Model\Locale;
use Modules\Markdown\Application\Services\MarkdownRenderer;

/**
 * GlossaryTermAction — GET /slovnik/{term} and GET /glossary/{term}.
 *
 * A term is a canonical, indexable page: the definition is what a reader who
 * searches the word needs, so it answers with a canonical URL, an hreflang
 * pair, a `DefinedTerm` block and a sitemap row.
 *
 * Two answers are not the page itself:
 *
 * - an ALIAS (`/slovnik/triedenie` for `taxonomia`) is a 301 to the canonical
 *   slug, because two URLs for one definition is the duplicate the canonical
 *   tag would otherwise have to apologise for;
 * - an unknown slug is the theme's own 404, not an empty page.
 */
#[Route(path: GlossaryUrl::SLOVAK_PATH . '/{term}', method: 'GET', name: 'glossary.term', handlerMethod: 'slovak')]
#[Route(path: GlossaryUrl::ENGLISH_PATH . '/{term}', method: 'GET', name: 'glossary.term.en', handlerMethod: 'english')]
final readonly class GlossaryTermAction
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
        $segment = (string) ($request->routeParam('term') ?? '');
        $locale = GlossaryUrl::localeCode($language);
        $term = $this->catalog->find($locale, $segment);

        if (null === $term) {
            return $this->notFound($request->getPathInfo());
        }

        if ($term->slug !== Slug::of($segment)) {
            return Response::redirect(GlossaryUrl::term($language, $term->slug), 301);
        }

        $theme = (new ThemeResolver())->resolve($request);
        $links = $this->localeLinks($language, $term);
        $canonical = $request->absoluteUrl(GlossaryUrl::term($language, $term->slug));
        $body = (new MarkdownRenderer())->render($term->body);

        $prefix = ThemeKernel::for($theme)->prefix();

        $content = '<section class="' . $prefix . '-section">'
            . '<h1 class="' . $prefix . '-section__title">' . FrontendLayout::e($term->term) . '</h1>'
            . '<div class="' . $prefix . '-article__body">' . $body . '</div>'
            . $this->alternate($language, $term)
            . '</section>';

        return Response::html(FrontendLayout::render(
            $term->term . ' — ' . FrontendLayout::brandSuffix(),
            $content,
            description: '' !== $term->definition ? $term->definition : null,
            currentPath: $request->getPathInfo(),
            localeLinks: $links,
            canonicalUrl: $canonical,
            hreflangLinks: $this->hreflangLinks($request, $links),
            lang: $language,
            structuredData: $this->structuredData(
                $language,
                $term,
                $canonical,
                $request->absoluteUrl(GlossaryUrl::index($language)),
            ),
            theme: $theme,
        ));
    }

    /**
     * The switcher's destinations: this term's own URL plus its PAIRED term in
     * the other language. A pair whose other side is missing is not offered —
     * a language switch that lands on a 404 is worse than no switch.
     *
     * @return array<string, string>
     */
    private function localeLinks(string $language, Term $term): array
    {
        $links = [
            GlossaryUrl::localeCode($language) => GlossaryUrl::term($language, $term->slug),
        ];

        $other = GlossaryUrl::other($language);
        $paired = $this->catalog->translation($term, $other);

        if (null !== $paired) {
            $links[GlossaryUrl::localeCode($other)] = GlossaryUrl::term($other, $paired->slug);
        }

        return $links;
    }

    /**
     * @param array<string, string> $links
     *
     * @return array<string, string>|null
     */
    private function hreflangLinks(Request $request, array $links): ?array
    {
        if (count($links) < 2) {
            return null;
        }

        $baseUrl = $request->absoluteUrl('');
        $hreflang = [];

        foreach ($links as $code => $path) {
            $hreflang[Locale::fromString($code)->language()] = $baseUrl . $path;
        }

        $defaultCode = ContentLocaleServices::mapper()->defaultLocale();
        $fallback = $links[$defaultCode] ?? (string) reset($links);

        if ('' !== $fallback) {
            $hreflang['x-default'] = $baseUrl . $fallback;
        }

        return $hreflang;
    }

    /**
     * `DefinedTerm` — the markup that says "this page defines this word", with
     * the set it belongs to. A reader who lands here from a search result gets
     * the definition quoted, not a paragraph of site chrome.
     */
    private function structuredData(string $language, Term $term, string $canonical, string $setUrl): string
    {
        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'DefinedTerm',
            'name' => $term->term,
            'description' => $term->definition,
            'url' => $canonical,
            'inDefinedTermSet' => [
                '@type' => 'DefinedTermSet',
                'name' => GlossaryUrl::name($language),
                'url' => $setUrl,
            ],
        ];

        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** The visible link to the same term in the other language. */
    private function alternate(string $language, Term $term): string
    {
        $other = GlossaryUrl::other($language);
        $paired = $this->catalog->translation($term, $other);

        if (null === $paired) {
            return '';
        }

        return '<p class="glossary-alternate"><a href="'
            . FrontendLayout::e(GlossaryUrl::term($other, $paired->slug)) . '" hreflang="' . $other . '">'
            . FrontendLayout::e('sk' === $language ? 'English version' : 'Slovenská verzia')
            . '</a></p>';
    }

    private function notFound(string $currentPath): Response
    {
        return ErrorPageRenderer::response(
            404,
            'Not Found',
            'No glossary term answers to this address.',
            $currentPath,
        );
    }
}
