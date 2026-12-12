<?php

declare(strict_types = 1);

namespace Modules\Glossary\Application\Services;

use Modules\Core\Domain\Contracts\SitemapContributor;
use Modules\Core\Domain\SitemapEntry;
use Modules\Core\Infrastructure\Attributes\AsSitemapContributor;

/**
 * GlossarySitemapContributor — both glossaries and every term they publish.
 *
 * These rows are the reason the glossary needs no canonical-sitemap exemption:
 * a term is a 200, indexable page with its own canonical URL, so it belongs in
 * `/sitemap.xml` beside the articles it explains.
 *
 * A locale with no terms still contributes its index: the index is a served
 * surface whose empty state is a real page, the same rule the blog's index
 * follows.
 */
#[AsSitemapContributor(priority: 0)]
final readonly class GlossarySitemapContributor implements SitemapContributor
{
    /**
     * @return list<SitemapEntry>
     */
    public function entries(): array
    {
        $catalog = new GlossaryCatalog();
        $entries = [];

        foreach (GlossaryUrl::languages() as $language) {
            $entries[] = new SitemapEntry(GlossaryUrl::index($language), 'weekly', '0.7');

            foreach ($catalog->all(GlossaryUrl::localeCode($language)) as $term) {
                $entries[] = new SitemapEntry(GlossaryUrl::term($language, $term->slug));
            }
        }

        return $entries;
    }
}
