<?php

declare(strict_types = 1);

namespace Modules\Markdown\Tests;

use Modules\Markdown\Application\Services\MarkdownRenderer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * MarkdownListTest, where a wrapped list item meets the block that follows it.
 *
 * The renderer read one `<li>` per marker line, so a hard-wrapped item lost
 * everything after its first line: the rest shipped as a paragraph beside the
 * list, opening mid-sentence and starting at the left margin. The corpus
 * carries 380 such items, and the article about the Nativella endpoint showed
 * four of them in a row.
 *
 * The rule is the one the paragraph path already follows: a source line ends
 * where the reader should see a line end, and any other break is a wrap.
 */
final class MarkdownListTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(MarkdownRenderer::class)) {
            $this->markTestSkipped('Markdown is not installed: the renderer ships with this module.');
        }
    }

    #[Test]
    public function aWrappedItemKeepsItsContinuationInsideTheListItem(): void
    {
        $html = (new MarkdownRenderer())->render(
            "1. Nainštaluj modul: `php bin/nativa module:add Nativella`.\n"
            . "2. Nechaj marker na runtime. Hlavičku nepridávaj,\n"
            . "   cestu by otvorili pre stránku.\n",
        );

        $this->assertSame(
            '<ol><li>Nainštaluj modul: <code>php bin/nativa module:add Nativella</code>.</li>'
            . '<li>Nechaj marker na runtime. Hlavičku nepridávaj, cestu by otvorili pre stránku.</li></ol>' . "\n",
            $html,
            'A wrapped item is one <li>, not a first line with a paragraph beside it.',
        );
    }

    #[Test]
    public function aFinishedSentenceInsideAnItemStartsItsOwnLine(): void
    {
        $html = (new MarkdownRenderer())->render(
            "- **Nie je to meranie rýchlosti.**\n"
            . "  Zmerané sú počty súborov a bajty.\n"
            . "  Menší dokument je predpoklad.\n",
        );

        $this->assertSame(
            '<ul><li><strong>Nie je to meranie rýchlosti.</strong>'
            . '<br>Zmerané sú počty súborov a bajty.'
            . '<br>Menší dokument je predpoklad.</li></ul>' . "\n",
            $html,
            'A sentence that ended keeps its line end, the same way it does in a paragraph.',
        );
    }

    #[Test]
    public function emphasisOpenedOnOneLineClosesOnTheNext(): void
    {
        $html = (new MarkdownRenderer())->render(
            "- Obal je *„čo by bolo\n"
            . "  bez neho ťažšie?“*, a nič viac.\n",
        );

        $this->assertStringContainsString(
            '<li>Obal je <em>„čo by bolo bez neho ťažšie?“</em>, a nič viac.</li>',
            $html,
            'A wrap inside emphasis joins before the markup is read, or the asterisks ship.',
        );
    }

    #[Test]
    public function aWrapThatLostItsIndentStillBelongsToItsItem(): void
    {
        $html = (new MarkdownRenderer())->render(
            "- `?` ... nápoveda Vďaka tomu môžeš z jedného súboru (povedzme\n"
            . "bugfix + refactoring) spraviť dva commity.\n",
        );

        $this->assertSame(
            '<ul><li><code>?</code> ... nápoveda Vďaka tomu môžeš z jedného súboru'
            . ' (povedzme bugfix + refactoring) spraviť dva commity.</li></ul>' . "\n",
            $html,
            'A wrap that lost its indent is still a wrap while the item is mid-sentence.',
        );
    }

    #[Test]
    public function anUnindentedSentenceAfterAFinishedItemStaysAParagraph(): void
    {
        $html = (new MarkdownRenderer())->render(
            "- Prvý bod.\n"
            . "Druhá veta stojí mimo zoznamu.\n",
        );

        $this->assertSame(
            '<ul><li>Prvý bod.</li></ul>' . "\n" . '<p>Druhá veta stojí mimo zoznamu.</p>' . "\n",
            $html,
            'A finished item does not swallow the paragraph that follows it.',
        );
    }

    #[Test]
    public function aHeadingUnderAnItemIsNotSwallowed(): void
    {
        $html = (new MarkdownRenderer())->render(
            "- Bod bez bodky\n"
            . "## Nadpis\n",
        );

        $this->assertSame(
            '<ul><li>Bod bez bodky</li></ul>' . "\n" . '<h2 id="nadpis">Nadpis</h2>' . "\n",
            $html,
            'A block that opens under the last item ends the list, mid-sentence or not.',
        );
    }

    #[Test]
    public function aBlankLineBetweenItemsKeepsTheListCounting(): void
    {
        $html = (new MarkdownRenderer())->render(
            "1. Prvý krok.\n"
            . "\n"
            . "2. Druhý krok.\n"
            . "\n"
            . "3. Tretí krok.\n",
        );

        $this->assertSame(
            '<ol><li>Prvý krok.</li><li>Druhý krok.</li><li>Tretí krok.</li></ol>' . "\n",
            $html,
            'A loose list is one <ol>: the item after the gap is the second, not a new first.',
        );
    }

    #[Test]
    public function aBlankLineStillEndsTheListBeforeAParagraph(): void
    {
        $html = (new MarkdownRenderer())->render(
            "- Prvý bod.\n"
            . "\n"
            . "Odsek za zoznamom.\n",
        );

        $this->assertSame(
            '<ul><li>Prvý bod.</li></ul>' . "\n" . '<p>Odsek za zoznamom.</p>' . "\n",
            $html,
            'Only another item of the same shape continues the list across the gap.',
        );
    }

    #[Test]
    public function anIndentedListNestsInsideItsParentItem(): void
    {
        $html = (new MarkdownRenderer())->render(
            "- Prvý bod\n"
            . "  - Podbod\n"
            . "  - Druhý podbod\n"
            . "- Druhý bod\n",
        );

        $this->assertSame(
            '<ul><li>Prvý bod<ul><li>Podbod</li><li>Druhý podbod</li></ul></li>'
            . '<li>Druhý bod</li></ul>' . "\n",
            $html,
            'A deeper marker is a list inside the item above it, not a flat sibling.',
        );
    }

    #[Test]
    public function anOrderedListNestsInsideAnUnorderedItem(): void
    {
        $html = (new MarkdownRenderer())->render(
            "- Postup:\n"
            . "  1. Prvý krok.\n"
            . "  2. Druhý krok.\n"
            . "- Koniec.\n",
        );

        $this->assertSame(
            '<ul><li>Postup:<ol><li>Prvý krok.</li><li>Druhý krok.</li></ol></li>'
            . '<li>Koniec.</li></ul>' . "\n",
            $html,
            'The shape of the nested list comes from its own markers.',
        );
    }

    #[Test]
    public function aSiblingAfterANestedListStaysAtTheParentLevel(): void
    {
        $html = (new MarkdownRenderer())->render(
            "1. Prvý krok.\n"
            . "   - Podbod\n"
            . "2. Druhý krok.\n"
            . "3. Tretí krok.\n",
        );

        $this->assertSame(
            '<ol><li>Prvý krok.<ul><li>Podbod</li></ul></li><li>Druhý krok.</li>'
            . '<li>Tretí krok.</li></ol>' . "\n",
            $html,
            'The nested list returns to its parent, which keeps counting.',
        );
    }
}
