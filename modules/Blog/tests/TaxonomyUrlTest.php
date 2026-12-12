<?php

declare(strict_types = 1);

namespace Modules\Blog\Tests;

use Modules\Blog\Application\Services\BlogArticleHelper;
use Modules\Blog\Application\Services\TaxonomyUrl;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * TaxonomyUrlTest — one link builder, and the diacritics it has to fold.
 *
 * The taxonomy routes compare a path segment to the folded slug, so a link
 * that encodes the DISPLAY value is a 404. Measured on this tree's corpus:
 * `architektúra` (11 articles), `bezpečnosť`, `témy`, `plán`, `schema.org` and
 * the category `Nástroje` (7 articles) were all unreachable from the tag chips
 * because `rawurlencode` turned them into `architekt%C3%BAra` and
 * `urlencode(strtolower())` turned them into `architekt%c3%bahra`.
 *
 * The suite skips rather than fails on a kernel-only tree: Blog is a module,
 * and this file lives beside the code it covers so the analyser of a tree
 * without that module never sees it.
 */
final class TaxonomyUrlTest extends TestCase
{
    private const MODULE = 'Blog';

    protected function setUp(): void
    {
        if (!is_dir(APP_BASE_PATH . '/src/Modules/' . self::MODULE)) {
            $this->markTestSkipped(self::MODULE . ' is not installed — TaxonomyUrl is a Blog service.');
        }
    }

    #[Test]
    public function aTagWithDiacriticsLinksAtItsFoldedSlug(): void
    {
        self::assertSame('/blog/tags/architektura', TaxonomyUrl::tag('architektúra'));
        self::assertSame('/blog/tags/bezpecnost', TaxonomyUrl::tag('bezpečnosť'));
        self::assertSame('/blog/tags/temy', TaxonomyUrl::tag('témy'));
        self::assertSame('/blog/tags/plan', TaxonomyUrl::tag('plán'));
    }

    #[Test]
    public function aCategoryFoldsTheSameWay(): void
    {
        self::assertSame('/blog/categories/nastroje', TaxonomyUrl::category('Nástroje'));
    }

    #[Test]
    public function punctuationBecomesADashAndNotADot(): void
    {
        self::assertSame('/blog/tags/schema-org', TaxonomyUrl::tag('schema.org'));
        self::assertSame('/blog/tags/php-typy', TaxonomyUrl::tag('PHP typy'));
    }

    #[Test]
    public function aRequestedSegmentMatchesTheTermItNames(): void
    {
        self::assertTrue(TaxonomyUrl::matches('architektura', 'Architektúra'));

        // A hand-typed URL arrives decoded, so the segment may still carry the
        // diacritics the router unescaped: both sides go through the slug.
        self::assertTrue(TaxonomyUrl::matches('architektúra', 'architektúra'));
        self::assertFalse(TaxonomyUrl::matches('architektura', 'bezpečnosť'));
    }

    #[Test]
    public function theArticleTagChipsUseTheSameBuilder(): void
    {
        $html = BlogArticleHelper::tagChips(['tags' => ['architektúra', 'schema.org']]);

        self::assertStringContainsString('href="/blog/tags/architektura"', $html);
        self::assertStringContainsString('href="/blog/tags/schema-org"', $html);
        self::assertStringContainsString('>architektúra</a>', $html);
    }
}
