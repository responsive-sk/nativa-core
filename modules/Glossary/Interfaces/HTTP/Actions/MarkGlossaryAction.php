<?php

declare(strict_types = 1);

namespace Modules\Glossary\Interfaces\HTTP\Actions;

use Modules\Cardboard\Interfaces\HTTP\CardboardLayout;
use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\ResolvesRouteUrls;
use Modules\Glossary\Application\Services\GlossaryCatalog;
use Modules\Glossary\Application\Services\GlossaryUrl;
use Modules\Glossary\Application\Services\GlossaryWriter;
use Modules\Glossary\Domain\Term;
use Modules\Markdown\Application\Services\MarkdownRenderer;

/**
 * The glossary panel — GET /mark/glossary, POST /mark/glossary/save,
 * POST /mark/glossary/delete.
 *
 * The list is the catalog's own answer per language, so a term the panel did
 * not write and a term it did are the same row. The form is one form for
 * create and edit: a `slug` that already answers pre-fills it, and a save
 * under a new slug removes the old file in the same request, which is the
 * rename the file-name-as-slug convention needs.
 */
#[Route(path: '/mark/glossary', method: 'GET', name: 'glossary.admin')]
#[Route(path: '/mark/glossary/save', method: 'POST', name: 'glossary.admin.save', handlerMethod: 'save')]
#[Route(path: '/mark/glossary/delete', method: 'POST', name: 'glossary.admin.delete', handlerMethod: 'remove')]
final class MarkGlossaryAction
{
    use ResolvesRouteUrls;

    public function handle(Request $request): Response
    {
        $catalog = new GlossaryCatalog();
        $locale = $this->locale($request->queryString('locale'));
        $editing = $catalog->find($locale, $request->queryString('slug'));

        $content = '<div class="m-card">'
            . '<h2 class="m-heading">Glossary</h2>'
            . '<p class="m-card-intro">A term is a markdown file in <code>storage/glossary/</code>'
            . ' (Slovak) or <code>storage/glossary/en/</code> (English). The file name is the URL'
            . ' slug, the front matter carries the name, the aliases and the pair, and the body is'
            . ' the definition.</p>'
            . $this->form($locale, $editing)
            . '</div>'
            . $this->tables($catalog)
            . $this->toast($request);

        return Response::html(CardboardLayout::render(
            'Glossary',
            $content,
            GlossaryUrl::FAMILY,
            [['label' => 'New term', 'href' => $this->url('glossary.admin') . '#term-form']],
            router: $this->router(),
        ));
    }

    public function save(Request $request): Response
    {
        $catalog = new GlossaryCatalog();
        $writer = new GlossaryWriter($catalog);
        $locale = $this->locale($request->bodyString('locale'));
        $original = trim($request->bodyString('original'));
        $term = trim($request->bodyString('term'));
        $slug = trim($request->bodyString('slug'));

        if ('' === $slug) {
            $slug = MarkdownRenderer::slugify($term);
        }

        if (!$writer->isSafeSlug($slug)) {
            return $this->back($locale, $original, 'The slug may only use a-z, 0-9 and dashes.');
        }

        if ($writer->taken($locale, $slug, '' === $original ? null : $original)) {
            return $this->back($locale, $original, 'A term already answers to this slug.');
        }

        $translation = trim($request->bodyString('translation'));
        $saved = $writer->save($locale, [
            'slug' => $slug,
            'term' => $term,
            'body' => $request->bodyString('body'),
            'aliases' => $this->aliases($request->bodyString('aliases')),
            'translation' => $translation,
        ]);

        if (null === $saved) {
            return $this->back($locale, $original, 'The term needs a name and a definition.');
        }

        if ('' !== $original && $original !== $saved) {
            $writer->delete($locale, $original);
        }

        $this->flush($locale, $saved);

        return Response::redirect(
            $this->url('glossary.admin')
            . '?locale=' . ContentLocaleServices::mapper()->languageCode($locale)
            . '&toast=' . rawurlencode('Term saved'),
        );
    }

    public function remove(Request $request): Response
    {
        $locale = $this->locale($request->bodyString('locale'));
        $slug = trim($request->bodyString('slug'));

        (new GlossaryWriter())->delete($locale, $slug);
        $this->flush($locale, $slug);

        return Response::redirect(
            $this->url('glossary.admin')
            . '?locale=' . ContentLocaleServices::mapper()->languageCode($locale)
            . '&toast=' . rawurlencode('Term deleted'),
        );
    }

    private function form(string $locale, ?Term $editing): string
    {
        $term = null === $editing ? '' : CardboardLayout::e($editing->term);
        $slug = null === $editing ? '' : CardboardLayout::e($editing->slug);
        $aliases = null === $editing ? '' : CardboardLayout::e(implode(', ', $editing->aliases));
        $translation = null === $editing || null === $editing->translation
            ? ''
            : CardboardLayout::e($editing->translation);
        $body = null === $editing ? '' : CardboardLayout::e($editing->body);

        return '<form id="term-form" method="POST" action="'
            . CardboardLayout::e($this->url('glossary.admin.save')) . '" class="m-form">'
            . CardboardLayout::csrfField()
            . '<input type="hidden" name="locale" value="' . CardboardLayout::e($locale) . '">'
            . '<input type="hidden" name="original" value="' . $slug . '">'
            . '<label class="m-field"><span class="m-label">Term</span>'
            . '<input class="m-input" type="text" name="term" value="' . $term . '" required></label>'
            . '<label class="m-field"><span class="m-label">Slug</span>'
            . '<input class="m-input" type="text" name="slug" value="' . $slug . '" placeholder="from the term when empty">'
            . '</label>'
            . '<label class="m-field"><span class="m-label">Aliases (comma separated)</span>'
            . '<input class="m-input" type="text" name="aliases" value="' . $aliases . '"></label>'
            . '<label class="m-field"><span class="m-label">Translation (slug in the other language)</span>'
            . '<input class="m-input" type="text" name="translation" value="' . $translation . '"></label>'
            . '<label class="m-field"><span class="m-label">Definition (markdown)</span>'
            . '<textarea class="m-input m-textarea" name="body" rows="8" required>' . $body . '</textarea></label>'
            . '<div class="m-btn-group"><button class="m-btn m-btn-primary">'
            . (null === $editing ? 'Create term' : 'Save term') . '</button>'
            . '<a class="m-btn" href="' . CardboardLayout::e($this->url('glossary.admin')) . '">Clear</a></div>'
            . '</form>';
    }

    private function tables(GlossaryCatalog $catalog): string
    {
        $html = '';

        foreach (GlossaryUrl::languages() as $language) {
            $locale = GlossaryUrl::localeCode($language);
            $terms = $catalog->all($locale);
            $heading = 'sk' === $language ? 'Slovenský slovník' : 'English glossary';

            $html .= '<div class="m-card"><h2 class="m-heading">' . CardboardLayout::e($heading) . '</h2>';

            if ([] === $terms) {
                $html .= CardboardLayout::emptyState('No terms yet', 'Create one above; the index links every term.');

                continue;
            }

            $html .= '<table class="m-table"><thead><tr><th>Term</th><th>Slug</th><th>Aliases</th>'
                . '<th>Pair</th><th></th></tr></thead><tbody>';

            foreach ($terms as $term) {
                $slug = CardboardLayout::e($term->slug);
                $edit = CardboardLayout::e(
                    $this->url('glossary.admin')
                    . '?locale=' . $language . '&slug=' . rawurlencode($term->slug) . '#term-form',
                );

                $html .= '<tr>'
                    . '<td><strong>' . CardboardLayout::e($term->term) . '</strong></td>'
                    . '<td><code>' . $slug . '</code></td>'
                    . '<td>' . CardboardLayout::e(implode(', ', $term->aliases)) . '</td>'
                    . '<td>' . CardboardLayout::e($term->translation ?? '') . '</td>'
                    . '<td><div class="m-btn-group">'
                    . '<a class="m-btn m-btn-sm" href="' . $edit . '">Edit</a>'
                    . '<form method="POST" action="' . CardboardLayout::e($this->url('glossary.admin.delete')) . '" class="m-inline-form">'
                    . CardboardLayout::csrfField()
                    . '<input type="hidden" name="locale" value="' . CardboardLayout::e($locale) . '">'
                    . '<input type="hidden" name="slug" value="' . $slug . '">'
                    . '<button class="m-btn m-btn-error m-btn-sm" data-confirm="Delete this term?">Delete</button>'
                    . '</form></div></td>'
                    . '</tr>';
            }

            $html .= '</tbody></table></div>';
        }

        return $html;
    }

    /**
     * A refused save returns to the form with the sentence, never a bare 302:
     * the panel user has to know which field was wrong.
     */
    private function back(string $locale, string $slug, string $message): Response
    {
        $query = '?locale=' . ContentLocaleServices::mapper()->languageCode($locale)
            . ('' !== $slug ? '&slug=' . rawurlencode($slug) : '')
            . '&error=' . rawurlencode($message)
            . '#term-form';

        return Response::redirect($this->url('glossary.admin') . $query);
    }

    private function toast(Request $request): string
    {
        $message = $request->queryString('error');
        $message = '' !== $message ? $message : $request->queryString('toast');

        return '' !== $message ? CardboardLayout::toast(urldecode($message)) : '';
    }

    /**
     * A term edit changes a public page, so the cached copy of it goes with the
     * write. Guarded, not imported: a tree without PageCache stores nothing to
     * invalidate.
     */
    private function flush(string $locale, string $slug): void
    {
        if (!class_exists('Modules\\PageCache\\Application\\Services\\CacheInvalidator')) {
            return;
        }

        $language = ContentLocaleServices::mapper()->languageCode($locale);

        \Modules\PageCache\Application\Services\CacheInvalidator::invalidate(
            GlossaryUrl::index($language),
            GlossaryUrl::term($language, $slug),
        );
    }

    /**
     * @return list<string>
     */
    private function aliases(string $raw): array
    {
        $aliases = [];

        foreach (explode(',', $raw) as $alias) {
            $alias = trim($alias);

            if ('' !== $alias && !in_array($alias, $aliases, true)) {
                $aliases[] = $alias;
            }
        }

        return $aliases;
    }

    /**
     * A language code or a locale code from the query/body, resolved through
     * the mapper so `en` and `en_US` name the same language.
     */
    private function locale(string $raw): string
    {
        $raw = trim($raw);

        return ContentLocaleServices::mapper()->code('' === $raw ? 'sk' : $raw);
    }
}
