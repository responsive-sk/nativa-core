<?php

declare(strict_types = 1);

namespace Modules\Site\Tests;

use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Interfaces\HTTP\Kernel;
use Modules\Core\Interfaces\HTTP\Router;
use Modules\Site\Application\SiteCopy;
use Modules\Site\Interfaces\HTTP\SiteHomepageSurface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Modules\Core\Application\Services\HomepageSurfaceRegistry;
use Modules\Core\Application\Services\HomepageSectionRegistry;
use Modules\Core\Application\Services\AssetManager;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Core\Interfaces\HTTP\ThemeResolver;
use Modules\Tooling\ModuleInstaller;

/**
 * SiteHomepageTest — `/` answers the site's own page, in the visitor's language.
 *
 * Measured before this module existed (2026-11-19, the responsive.sk artifact):
 * `/` served "Keep PHP. Drop the framework." and "Under the hood of Nativa",
 * because the landing came from the theme and its copy is partly written into
 * the theme's code. Translating rows could not reach it.
 *
 * Two things this pins that a copy test alone would not:
 *
 *   1. the ORDER of the port — the surface is discovered and used at all, not
 *      merely constructible;
 *   2. the locale — `/en` answers the English copy, which is what makes the
 *      language switcher in the shell honest on the front door.
 */
final class SiteHomepageTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(SiteHomepageSurface::class)) {
            $this->markTestSkipped('Site is not installed — the landing lives in this module.');
        }

        HomepageSurfaceRegistry::reset();
        HomepageSectionRegistry::reset();
    }

    protected function tearDown(): void
    {
        self::deleteSectionFixture();
        HomepageSurfaceRegistry::reset();
        HomepageSectionRegistry::reset();
    }

    #[Test]
    public function theLandingIsTheSitesOwnPageAndNotTheThemesPitch(): void
    {
        $html = $this->pageWithItsOwnHero('/');

        self::assertStringContainsString('Weby a aplikácie', $html, 'The Slovak landing copy must render at `/`.');
        self::assertStringContainsString('id="kontakt"', $html, 'The closing call is the page\'s contact target.');
        self::assertStringNotContainsString('Drop the framework', $html, 'The framework pitch is not this site\'s home page.');
        self::assertStringNotContainsString('Under the hood of Nativa', $html);
    }

    #[Test]
    public function theHeadCarriesTheSitesTitleAndItsOwnDescription(): void
    {
        $html = $this->page('/');

        self::assertMatchesRegularExpression(
            '/<title>[^<]*: weby a aplikácie na mieru<\/title>/',
            $html,
            'The landing title names what the site does, not only the site name.',
        );
        self::assertStringContainsString(
            '<meta name="description" content="Tvoríme weby, webové aplikácie a integrácie na mieru',
            $html,
            'The landing description comes from the surface, not from the site-wide fallback.',
        );
    }

    #[Test]
    public function theHeadDeclaresTheLanguageAlternatesAndTheShareImage(): void
    {
        $html = $this->page('/');

        self::assertStringContainsString(
            '<link rel="alternate" hreflang="sk"',
            $html,
            'A bilingual landing with no `sk` alternate is two languages a crawler cannot pair.',
        );
        self::assertStringContainsString('<link rel="alternate" hreflang="en"', $html);
        self::assertStringContainsString(
            '<link rel="alternate" hreflang="x-default"',
            $html,
            'x-default is what a visitor from an unlisted language is served.',
        );
        self::assertMatchesRegularExpression(
            '/<meta property="og:image" content="http:\/\/[^"]+\/og\/home\.png">/',
            $html,
            'A shared link without og:image shows no image at all.',
        );
    }

    #[Test]
    public function theLandingCarriesThePublishedContactAddress(): void
    {
        $html = $this->page('/');

        self::assertStringContainsString(
            'href="mailto:ahoj@responsive.sk"',
            $html,
            'The closing call is where a visitor writes; an empty contact block is a dead end.',
        );
    }

    /**
     * The card is the unit a reader scans, so it says one thing. A second
     * sentence on a card is a paragraph wearing a card's border, and a card
     * longer than this is the paragraph it was meant to replace.
     */
    #[Test]
    public function everyCardSaysOneSentence(): void
    {
        foreach (['sk_SK', 'en_US'] as $locale) {
            $copy = SiteCopy::for($locale, 'responsive.sk');

            foreach (['services', 'process', 'audience'] as $section) {
                $group = $copy[$section] ?? null;

                self::assertIsArray($group, $section . ' has cards in ' . $locale . '.');

                $items = $group['items'] ?? [];
                self::assertIsArray($items, $section . ' lists its cards in ' . $locale . '.');

                foreach ($items as $item) {
                    self::assertIsArray($item);
                    $text = (string) ($item['text'] ?? '');

                    self::assertSame(
                        1,
                        preg_match_all('/[.!?](?=\s|$)/', $text),
                        $locale . '/' . $section . ' card is more than one sentence: ' . $text,
                    );
                    self::assertLessThanOrEqual(
                        110,
                        mb_strlen($text),
                        $locale . '/' . $section . ' card is longer than a card: ' . $text,
                    );
                }
            }
        }
    }

    /**
     * The hero is where the page says what the work is, so the boundary has to
     * be said there. A boundary word in a card below it is not the hero's
     * claim, which is why the assertion reads the hero paragraph alone.
     *
     * The band is rendered with the hero unclaimed: a module that fills it owns
     * the words in it, and the claim being asserted is the site's own copy.
     */
    #[Test]
    public function theHeroNamesTheBoundary(): void
    {
        foreach (['/' => 'hranic', '/en' => 'boundar'] as $path => $needle) {
            $html = $this->pageWithItsOwnHero($path);

            self::assertSame(
                1,
                preg_match('#<p class="site-hero__text">(.*?)</p>#s', $html, $match),
                'The hero has no text paragraph to read.',
            );
            $hero = $match[1] ?? '';

            self::assertStringContainsStringIgnoringCase(
                $needle,
                $hero,
                'The hero does not name the boundary the page sells: ' . $hero,
            );
        }
    }

    /**
     * The prose rule bans the em dash everywhere, and copy is prose. The title
     * test reads one place; this one reads every string the landing carries.
     */
    #[Test]
    public function noCopyCarriesAnEmDash(): void
    {
        foreach (['sk_SK', 'en_US'] as $locale) {
            $json = json_encode(SiteCopy::for($locale, 'responsive.sk'), JSON_UNESCAPED_UNICODE);

            self::assertIsString($json);
            self::assertStringNotContainsString(
                "\u{2014}",
                $json,
                $locale . ' copy carries an em dash, which the prose rule bans.',
            );
        }
    }

    /**
     * The head is prose too. The title says the site and the work, separated
     * by a colon, and the glyph that was there before is gone.
     */
    #[Test]
    public function theHeadNamesTheWorkWithoutAnEmDash(): void
    {
        foreach (['/' => 'weby a aplikácie na mieru', '/en' => 'websites and web applications'] as $path => $work) {
            $html = $this->page($path);

            self::assertSame(1, preg_match('#<title>(.*?)</title>#s', $html, $match));
            $title = $match[1] ?? '';

            self::assertStringContainsString(
                ': ' . $work,
                $title,
                'The title is the site name, a colon and the work in the visitor\'s language: ' . $title,
            );
            self::assertStringNotContainsString(
                "\u{2014}",
                $title,
                'The title is prose, and the prose rule bans the em dash.',
            );
        }
    }

    /**
     * The stack answers "what would you build this in", so it has to nest:
     * backend in PHP, with Nativa or Laravel under that language. A visitor who
     * reads a flat row of chips learns the vocabulary and not the pairing.
     */
    #[Test]
    public function theStackIsReadTopDownGroupThenLanguageThenTools(): void
    {
        $html = $this->page('/');

        self::assertStringContainsString(
            '<h3 class="site-stack__group-title">Backend</h3>',
            $html,
            'The stack groups what belongs to a layer before naming tools.',
        );
        self::assertStringContainsString('<h3 class="site-stack__group-title">Frontend</h3>', $html);

        $php = self::stackLine($html, 'PHP');
        foreach (['Nativa', 'Laravel', 'Symfony', 'Nette'] as $tool) {
            self::assertStringContainsString($tool, $php, $tool . ' is a PHP framework and belongs under PHP.');
        }

        $typescript = self::stackLine($html, 'TypeScript');
        foreach (['React', 'Svelte', 'Vue'] as $tool) {
            self::assertStringContainsString($tool, $typescript, $tool . ' belongs under TypeScript, not beside it.');
        }

        self::assertStringContainsString(
            '<span class="site-stack__line-title">SQLite</span>',
            $html,
            'A tool with no family of its own still has to appear.',
        );
        self::assertStringContainsString(
            'Keď sa dáta zmestia do jedného súboru',
            $html,
            'A tool name alone says what we have used, not when we reach for it.',
        );
    }

    /**
     * The blog is the only place that says how a tool was actually used, so the
     * name of a tool the blog has written about is a door to those posts. A name
     * with nothing behind it stays plain text.
     */
    #[Test]
    public function aToolTheBlogHasWrittenAboutOpensThosePosts(): void
    {
        $html = $this->page('/');

        self::assertStringContainsString(
            '<a class="site-stack__item-title site-stack__link" href="/blog/tags/nativa">Nativa</a>',
            $html,
            'Nativa has twelve posts behind it; the name should reach them.',
        );
        self::assertStringContainsString(
            'href="/blog/tags/php">PHP</a>',
            $html,
            'PHP is the language those posts are written in, so it links too.',
        );
        self::assertStringContainsString(
            'href="/blog/tags/laravel"',
            $html,
            'The Laravel post exists, so the framework name reaches it.',
        );
        self::assertStringNotContainsString(
            'href="/blog/tags/symfony"',
            $html,
            'No post carries that tag; /blog/tags/symfony answers 404.',
        );
    }

    /**
     * The homepage context carries no `blogHref`, so the CTA defaulted to
     * `/blog` in every language and `/en` handed its readers the Slovak posts.
     * The English page has to stay inside `/en`.
     */
    #[Test]
    public function theEnglishLandingKeepsItsBlogLinksInEnglish(): void
    {
        $html = $this->page('/en');

        self::assertStringContainsString(
            'href="/en/blog"',
            $html,
            'The English CTA belongs on the English blog.',
        );
        self::assertStringNotContainsString(
            'class="site-button" href="/blog"',
            $html,
            'The surface\'s own CTA must not fall back to the Slovak blog.',
        );
        self::assertStringNotContainsString(
            '/blog/tags/',
            $html,
            'The English blog has no posts, so tagging nothing is the honest answer.',
        );
    }

    /**
     * An edge is a boundary between two parts the copy already names. If a
     * group is renamed in one locale and the edge is not, the figure would
     * skip it in silence; this test fails instead.
     */
    #[Test]
    public function everyEdgeNamesAGroup(): void
    {
        foreach (['sk_SK', 'en_US'] as $locale) {
            $copy = SiteCopy::for($locale, 'responsive.sk');
            $stack = $copy['stack'] ?? null;

            self::assertIsArray($stack);

            $groups = $stack['groups'] ?? [];
            self::assertIsArray($groups);
            $titles = [];

            foreach ($groups as $group) {
                self::assertIsArray($group);
                $titles[(string) ($group['title'] ?? '')] = true;
            }

            $edges = $stack['edges'] ?? [];
            self::assertIsArray($edges);
            self::assertNotSame([], $edges, 'The copy names at least one boundary in ' . $locale . '.');

            foreach ($edges as $edge) {
                self::assertIsArray($edge);

                foreach (['from', 'to'] as $side) {
                    $title = (string) ($edge[$side] ?? '');

                    self::assertArrayHasKey(
                        $title,
                        $titles,
                        $locale . ' edge names a part the copy does not have: ' . $title,
                    );
                }
            }
        }
    }

    /**
     * The boundary is in the band and in the picture, from one copy array. The
     * band is asserted first, so a run without the build still proves the
     * claim the figure would otherwise carry alone.
     */
    #[Test]
    public function theStackEdgesAreDrawnFromTheCopy(): void
    {
        $cases = [
            '/' => ['Rozhrania', 'kontrakt'],
            '/en' => ['Interfaces', 'contract'],
        ];

        foreach ($cases as $path => [$to, $label]) {
            $html = $this->page($path);

            self::assertMatchesRegularExpression(
                '#<ul class="site-stack__edges">.*?<span class="site-stack__edge-from">Frontend</span>.*?'
                . '<span class="site-stack__edge-to">' . preg_quote($to, '#') . '</span>.*?'
                . '<span class="site-stack__edge-label">' . preg_quote($label, '#') . '</span>#s',
                $html,
                'The band must carry the boundary the copy names in ' . $path . '.',
            );
        }
    }

    /**
     * A tag link is only as good as the posts behind it: `/blog/tags/<tag>` with
     * nothing tagged answers 404, so the day the last post of a tag is retagged
     * or removed this fails instead of shipping a dead link from the front door.
     */
    #[Test]
    public function everyStackLinkPointsAtATagTheBlogActuallyUses(): void
    {
        $posts = glob(APP_BASE_PATH . '/storage/blog/*.md') ?: [];

        if ([] === $posts) {
            $this->markTestSkipped('No blog posts on this install — the links have nothing to point at yet.');
        }

        $tags = [];
        foreach ($posts as $post) {
            $frontMatter = (string) file_get_contents($post);

            if (preg_match('/^tags:\s*\[(.*?)\]/m', $frontMatter, $match) !== 1) {
                continue;
            }

            foreach (explode(',', $match[1]) as $tag) {
                $tags[trim($tag, " \t\"'")] = true;
            }
        }

        preg_match_all('#href="/blog/tags/([^"]+)"#', $this->page('/'), $matches);
        $links = array_values(array_unique($matches[1]));

        self::assertNotSame([], $links, 'The stack should link the names the blog has written about.');

        foreach ($links as $tag) {
            self::assertArrayHasKey(
                urldecode($tag),
                $tags,
                'Nothing in storage/blog is tagged "' . $tag . '", so that link answers 404.',
            );
        }
    }

    #[Test]
    public function theShareImageTheSurfaceNamesActuallyExists(): void
    {
        self::assertFileExists(APP_BASE_PATH . '/public' . SiteCopy::shareImage(), 'The head points at a file the deployment must serve.');
    }

    /**
     * A translated landing is its own page. Before this, `/en` carried the same
     * canonical and og:url as `/`, so the English page told a crawler it WAS the
     * Slovak one — and a canonical that contradicts `hreflang` wins, taking the
     * English home out of the index while every gate stayed green.
     *
     * The title this reads is the hero's, so the band is rendered with the hero
     * unclaimed: a section that fills it carries its own language.
     */
    #[Test]
    public function theCanonicalIsTheLanguagesOwnUrlAndNotTheDefaultOne(): void
    {
        $base = Request::create('GET', '/')->absoluteUrl('/');

        self::assertSame($base, self::canonical($this->page('/')), 'The default locale owns `/`.');
        self::assertSame($base, self::canonical($this->page('/sk')), '`/sk` is an alias of `/`, and says so.');
        self::assertSame(
            $base . 'en/',
            self::canonical($this->page('/en')),
            'The English landing must not claim to be the Slovak one.',
        );
        self::assertStringContainsString(
            '<meta property="og:url" content="' . $base . 'en/">',
            $this->page('/en'),
            'og:url mirrors the canonical; a scraper that disagrees with it shows the wrong language.',
        );
    }

    #[Test]
    public function theEnglishRootRendersTheEnglishCopy(): void
    {
        $html = $this->pageWithItsOwnHero('/en');

        self::assertStringContainsString('Websites and apps', $html, '`/en` must answer English copy.');
        self::assertStringNotContainsString('Weby a aplikácie', $html, '`/en` must not answer the Slovak group.');
        self::assertStringContainsString(
            '<html lang="en"',
            $html,
            'English copy under `<html lang="sk">` is a Slovak page as far as a crawler knows.',
        );
    }

    /**
     * The markup under one line title, up to the end of that line — enough to
     * tell whether a tool sits inside the language or somewhere else on the page.
     */
    #[Test]
    public function everyToolCarriesTheMomentWeReachForItInBothLanguages(): void
    {
        $sk = $this->page('/');
        $en = $this->page('/en');

        $slovakNote = 'Keď má aplikácia vydržať roky a nemá so sebou ťahať aj framework.';
        $englishNote = 'When the application has to last for years without dragging a framework along.';

        self::assertStringContainsString($slovakNote, $sk, 'Nativa needs its sentence in Slovak.');
        self::assertStringContainsString($englishNote, $en, 'Nativa needs its sentence in English.');
        self::assertStringNotContainsString($slovakNote, $en, 'The English page must not fall back to the Slovak copy.');
    }

    #[Test]
    public function theAudienceSectionLinksToAReferencesPageThatAnswers(): void
    {
        if (!class_exists(\Modules\Pages\Interfaces\HTTP\Actions\PageViewAction::class)) {
            $this->markTestSkipped('Pages is not installed — the references page is a page.');
        }

        $slovak = $this->page('/');
        self::assertMatchesRegularExpression(
            '#<p class="site-section__more"><a href="(/referencie)">Referencie: čo si viete overiť</a></p>#',
            $slovak,
            'The audience cards claim a track record; the link must name the page behind it.',
        );

        // The link is only worth having when the page answers: a section that
        // points at a 404 is the defect this test exists to catch.
        self::assertStringContainsString(
            'Prečo tu nie sú logá',
            $this->page('/referencie'),
            'The references page must render its own body, not a shell around an empty page.',
        );

        $english = $this->page('/en');
        self::assertMatchesRegularExpression(
            '#<p class="site-section__more"><a href="(/en/references)">References: what you can check</a></p>#',
            $english,
            'The English landing keeps its references in English.',
        );

        self::assertStringContainsString(
            'Why there are no logos',
            $this->page('/en/references'),
            'The English references page is its own page, not a fallback to the Slovak one.',
        );
    }

    #[Test]
    public function theMeasuredRequestCountInTheCopyMatchesTheLanding(): void
    {
        // The copy states a measured number ("6 requestov"), so the markup has
        // to keep making exactly that many requests: the document, the deferred
        // bundle, the two preloaded fonts and the two icons a desktop browser
        // asks for. A theme or bundle change that adds a request must fail here
        // and send someone back to the measurement, not quietly falsify a
        // published number.
        $slovak = $this->page('/');
        $this->requireBuiltTheme($slovak);
        $this->requireDeploymentTheme($slovak);

        $english = $this->page('/en');

        self::assertMatchesRegularExpression('#(\d+) requestov#', $slovak, 'The landing states how many requests it makes.');
        self::assertMatchesRegularExpression('#(\d+) requests#', $english, 'The English landing states the same.');

        preg_match('#(\d+) requestov#', $slovak, $skCount);
        preg_match('#(\d+) requests#', $english, $enCount);

        self::assertSame((int) $skCount[1], self::requestsIn($slovak), 'The Slovak number is stale — re-measure before changing it.');
        self::assertSame((int) $enCount[1], self::requestsIn($english), 'The English number is stale — re-measure before changing it.');
    }

    /**
     * The landing is rendered inside whatever column the active theme gives
     * `<main>`, and this sheet used to size its bands with `90vw`.
     *
     * Measured on the Iskra landing at 1440px before this rule: the widest
     * band was 1296px inside a 1088px column, so the page grew a horizontal
     * scrollbar and every band ran into the window edge. A band fills its
     * column and never more; where the page is the whole window, `90vw` stays
     * the smaller number and the layout does not change.
     */
    #[Test]
    public function theLandingBandsFitTheColumnThatRendersThem(): void
    {
        $html = $this->page('/');

        self::assertStringContainsString(
            'width:min(90vw,100%)',
            $html,
            'A band wider than its column widens the page.',
        );
        self::assertStringNotContainsString(
            'width:90vw',
            $html,
            'A bare 90vw ignores the column the theme renders the landing in.',
        );
    }

    /**
     * The hero carries the reference's orb, and the orb is COMPLETE in the
     * markup: the theme's script only takes the dot field over to move it, so
     * the stylesheet has to be the one that draws the field the deferred
     * bundle has not arrived for. It is decoration, so it is hidden from
     * assistive tech by the markup itself.
     */
    #[Test]
    public function theHeroCarriesTheOrbAsDecorationOnly(): void
    {
        // The orb belongs to the site's own band, so the fixture keeps a
        // published deck from replacing the band this test reads.
        $html = $this->pageWithItsOwnHero('/');

        self::assertStringContainsString(
            '<div class="site-orb" data-orb aria-hidden="true">',
            $html,
            'The hero must ship the orb box; the script fills the rings into it.',
        );
        // The mark is the tab's artwork, INLINED. An <img> here would be a
        // second request for a file the head already asks for, and the landing
        // states six.
        self::assertMatchesRegularExpression(
            '#<div class="site-orb" data-orb aria-hidden="true"><svg[^>]*class="site-orb__mark"#',
            $html,
            'The site mark belongs inside the orb, inlined from the favicon.',
        );
        self::assertStringNotContainsString('site-orb"><img', $html);
        // The build reorders declarations and drops the spaces, so the rule is
        // read, not its authored byte order.
        self::assertMatchesRegularExpression(
            '#\.site-orb\{[^}]*position:relative#',
            $html,
            'The orb needs its own box to size the rings.',
        );
        // The field is a real child of the orb, so the stylesheet can draw it
        // before the script runs. `:empty` cannot: the orb always carries the
        // mark and the disc, so a rule that waits for it to be empty is dead.
        self::assertStringContainsString(
            '<span class="site-orb__field"></span>',
            $html,
            'The orb needs the box the stylesheet draws its dot field into.',
        );
        self::assertStringContainsString('.site-orb__field{', $html, 'Without the script the field must still be drawn.');
        self::assertStringNotContainsString('.site-orb:empty{', $html, 'The orb is never empty; that selector can never match.');
        self::assertStringContainsString(
            '.site-orb--live .site-orb__field{display:none}',
            $html,
            'Once the script builds its rings the static field must yield, or two dot grids read through each other.',
        );
    }

    /**
     * The stack's picture is the same tree the list renders, and it is NOT part
     * of the first paint: Mermaid arrives only when the figure is scrolled
     * into view, so the six-request number the copy states stays true.
     *
     * The figure ships as a chunk of a built theme's bundle, so a run that
     * renders an unbuilt theme skips: the section then renders without the
     * figure, which is the whole fallback.
     */
    #[Test]
    public function theStackDiagramIsTheSameTreeAndItIsNotInTheFirstPaint(): void
    {
        $html = $this->page('/');
        $this->requireBuiltTheme($html);
        $this->requireDeploymentTheme($html);

        self::assertStringContainsString('class="site-diagram"', $html, 'The stack section carries a picture of the tree.');
        // The attribute is escaped in the document: `"` reaches the browser as
        // `&quot;`, and the assertion reads the markup, not the DOM.
        self::assertStringContainsString('data-mermaid="flowchart LR', $html, 'The diagram is a Mermaid flowchart.');
        self::assertStringContainsString('Strom, na ktorom tento web stojí.', $html);

        foreach (['Backend', 'Frontend', 'Rozhrania'] as $group) {
            self::assertStringContainsString(
                '([&quot;' . $group . '&quot;])',
                $html,
                'The figure must be drawn from the copy the list renders, not from a second list: ' . $group . ' is missing.',
            );
        }

        // Lazily: the figure names the chunk in a data attribute and the inline
        // module imports it, so it is never declared as a <script src> and is
        // not a request the count has to carry.
        self::assertMatchesRegularExpression(
            '#<figure[^>]*data-diagram-chunk="/dist/[^"]+/assets/diagram-[^"]+\.js"#',
            $html,
            'The figure must name the diagram chunk its module imports.',
        );
        self::assertMatchesRegularExpression(
            '#<script type="module"[^>]*>.*?import\([^)]*dataset\.diagramChunk#s',
            $html,
            'The diagram chunk must be imported on demand, not loaded with the page.',
        );
        self::assertDoesNotMatchRegularExpression('#<script[^>]+src="[^"]*diagram-#', $html);

        // The boundary is dotted, not solid: the tree edge is nesting and the
        // dotted edge is the cut. The attribute escapes `>` as `&gt;`.
        self::assertStringContainsString(
            'g1 -.-&gt;|kontrakt| g2',
            $html,
            'The figure must draw the boundary between Frontend and Rozhrania as a dotted arrow.',
        );
    }

    /**
     * The landing's hero belongs to the site until a module fills the band.
     *
     * The fixture claims `hero` at a priority below any installed section and
     * returns an empty string, so the fallback is asserted without depending
     * on the dev database: an empty answer must leave the site's own band.
     */
    #[Test]
    public function theLandingHeroFallsBackToItsOwn(): void
    {
        try {
            self::installHeroSection('TempSectionHeroSection', "");
            HomepageSectionRegistry::reset();

            $html = $this->page('/');
        } finally {
            self::deleteSectionFixture();
            HomepageSectionRegistry::reset();
        }

        self::assertStringContainsString(
            '<p class="site-hero__text">Staviame weby',
            $html,
            'An empty section answer must leave the site\'s own hero in place.',
        );
        self::assertStringContainsString('Každý fakt má jedného vlastníka', $html);
    }

    /**
     * A broken section is a decoration that failed, not a page that fails.
     * The throw is logged and the site's hero renders; a 500 here would make
     * one module's bug the front door's outage.
     */
    #[Test]
    public function aThrowingSectionDoesNotTakeTheLandingDown(): void
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'homepage-section-');
        // Routing `error_log()` to a probe file is the only way to assert what
        // the section wrote; the previous value is restored in the finally.
        // @mago-expect lint:no-ini-set
        $previous = ini_set('error_log', $log);
        $html = '';

        try {
            // A distinct class name: the fallback test already loaded the
            // empty fixture in this process, and a rewritten file would not
            // replace a class PHP has declared.
            self::installHeroSection('TempSectionThrowingSection', '', throws: true);
            HomepageSectionRegistry::reset();

            $html = $this->page('/');
        } finally {
            // @mago-expect lint:no-ini-set
            ini_set('error_log', (string) $previous);
            self::deleteSectionFixture();
            HomepageSectionRegistry::reset();
        }

        self::assertStringContainsString('Každý fakt má jedného vlastníka', $html, 'The site hero must render when the section throws.');
        self::assertStringContainsString(
            '[site] homepage section skipped',
            (string) file_get_contents($log),
            'A skipped section has to leave a line in the log.',
        );
        @unlink($log);
    }

    /**
     * A fixture section in an installed slice, deleted again by the test. The
     * class name ends in `Section`, the namespace is under `src/Modules`, and
     * the attribute is what makes the registry look at it.
     */
    private static function installHeroSection(string $class, string $html, bool $throws = false): void
    {
        $dir = APP_BASE_PATH . '/src/Modules/TempSection/Interfaces/HTTP';

        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create the hero-section fixture dir: ' . $dir);
        }

        $body = $throws
            ? "        throw new \\RuntimeException('fixture section failed');"
            : '        return ' . var_export($html, true) . ';';

        file_put_contents($dir . '/' . $class . '.php', <<<PHP
            <?php

            declare(strict_types = 1);

            namespace Modules\\TempSection\\Interfaces\\HTTP;

            use Modules\\Core\\Domain\\Contracts\\HomepageSection;
            use Modules\\Core\\Infrastructure\\Attributes\\AsHomepageSection;
            use Modules\\Core\\Interfaces\\HTTP\\PageContext;

            #[AsHomepageSection(name: 'hero', priority: -100)]
            final class {$class} implements HomepageSection
            {
                public function render(PageContext \$context): ?string
                {
            {$body}
                }
            }

            PHP);
    }

    private static function deleteSectionFixture(): void
    {
        $dir = APP_BASE_PATH . '/src/Modules/TempSection';

        if (is_dir($dir)) {
            ModuleInstaller::deleteTree($dir);
        }
    }

    /**
     * The requests a first visit makes, as the markup declares them.
     */
    private static function requestsIn(string $html): int
    {
        $scripts = preg_match_all('#<script[^>]+src="[^"]+"#', $html);
        $preloads = preg_match_all('#<link[^>]+rel="preload"#', $html);
        $icons = preg_match_all('#<link[^>]+rel="icon"#', $html);

        return 1 + $scripts + $preloads + $icons;
    }

    private static function stackLine(string $html, string $title): string
    {
        preg_match(
            '/<(?:span|a) class="site-stack__line-title[^"]*"(?: href="[^"]*")?>' . preg_quote($title, '/') . '<\/(?:span|a)>(.*?)<\/ul><\/li>/s',
            $html,
            $match,
        );

        self::assertArrayHasKey(1, $match, $title . ' must have a line of its own in the stack.');

        return $match[1];
    }

    private static function canonical(string $html): string
    {
        preg_match('/<link rel="canonical" href="([^"]*)">/', $html, $match);

        return $match[1] ?? '';
    }

    /**
     * The landing with the site's own band, whatever a module claims.
     *
     * `HomepageSectionRegistry` lets an installed module fill the `hero` band,
     * and Presentations does when a deck is published. That is the design: the
     * site's hero is the floor under it. A test about the site's own copy has to
     * read that floor, and the fixture at priority -100 answers an empty string,
     * which is the one answer that leaves the floor in place. Without it the
     * suite would read whichever module the local database has a deck for and
     * pass or fail on operator state.
     */
    private function pageWithItsOwnHero(string $path): string
    {
        try {
            self::installHeroSection('TempSectionQuietHeroSection', '');
            HomepageSectionRegistry::reset();

            return $this->page($path);
        } finally {
            self::deleteSectionFixture();
            HomepageSectionRegistry::reset();
        }
    }

    private function page(string $path): string
    {
        $kernel = new Kernel(new Router([APP_BASE_PATH . '/src/Modules']));
        $response = $kernel->handle(Request::create('GET', $path));

        self::assertSame(200, $response->getStatusCode(), $path . ' must render.');

        return $response->getContent();
    }

    /**
     * The theme the page loads, or a skip when that theme has no build.
     *
     * The published request count and the stack diagram describe a built
     * deployment, not every theme the suite can be pointed at: the kernel
     * theme the database jobs seed has neither, and the diagram is a chunk of
     * the bundle. The name is read from the markup, so the test neither spells
     * a theme nor depends on a theme module.
     */
    /**
     * The theme the published numbers were measured on.
     *
     * `config/deploy.php` names the theme this site is deployed with, and the
     * request count and the diagram are facts about THAT page: an operator who
     * selects another theme in `/mark` is running a different landing, whose
     * numbers nobody has published. Skipping names both, so the claim is
     * neither silently falsified nor silently held against a theme it does not
     * describe; a deployment that changes theme re-measures before it changes
     * the sentence.
     */
    private function requireDeploymentTheme(string $html): void
    {
        $profile = require AppPaths::instance()->config('deploy.php');
        $key = ThemeResolver::THEME_SETTING;
        $expected = \is_array($profile) && \is_string($profile[$key] ?? null) ? $profile[$key] : '';
        $active = 1 === preg_match('#/dist/([a-z0-9_-]+)/assets/#i', $html, $match) ? $match[1] : '';

        if ('' !== $expected && $active !== $expected) {
            $this->markTestSkipped(sprintf(
                'The measured landing claims describe the deployment theme `%s` from config/deploy.php; this run renders `%s`.',
                $expected,
                '' === $active ? 'a theme without a bundle' : $active,
            ));
        }
    }

    private function requireBuiltTheme(string $html): void
    {
        $theme = 1 === preg_match('#/dist/([a-z0-9_-]+)/assets/#i', $html, $match) ? $match[1] : '';

        if ('' === $theme || !(new AssetManager($theme))->isAvailable()) {
            $this->markTestSkipped(
                'The landing claims describe a built deployment; this run renders '
                . ('' === $theme ? 'a theme without a bundle' : 'an unbuilt ' . $theme) . '.',
            );
        }
    }
}
