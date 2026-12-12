<?php

declare(strict_types = 1);

namespace Modules\Glossary\Application\Services;

use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Glossary\Domain\Term;

/**
 * TermLinker — the first mention of a term in an article becomes its link.
 *
 * An article explains a term once and then keeps using the word; the first
 * mention is where a reader stops and asks. Linking every mention would turn
 * the prose into a minefield, so each term is linked at most ONCE per article.
 *
 * The rule is applied to the RENDERED html, not to the markdown, and it never
 * touches a tag or anything inside `a`, `code`, `pre`, `script`, `style` and
 * the heading levels: a link inside a heading breaks the anchor, a link inside
 * code is not a link a reader can follow, and a link inside an existing one
 * nests anchors. Longest term first, so `rozhranie jadra` wins over
 * `rozhranie`.
 *
 * The linker is optional for the Blog. `BlogArticleAction` asks
 * `class_exists()` before calling it, the same pattern `Pages` uses for its
 * questions block: a tree without this module renders articles exactly as it
 * did before.
 */
final readonly class TermLinker
{
    public function __construct(private GlossaryCatalog $catalog = new GlossaryCatalog())
    {
    }

    /**
     * Link the first mention of every term in one article.
     */
    public function link(string $html, string $locale): string
    {
        $terms = $this->catalog->all($locale);

        if ([] === $terms || '' === trim($html)) {
            return $html;
        }

        $language = ContentLocaleServices::mapper()->languageCode($locale);
        $candidates = $this->candidates($terms, $language);

        if ([] === $candidates) {
            return $html;
        }

        [$texts, $spans] = $this->textRegions($html);

        if ([] === $texts) {
            return $html;
        }

        /** @var list<array{int, int, int, string}> $edits text index, offset, length, link */
        $edits = [];
        $linked = [];

        foreach ($candidates as $candidate) {
            if (isset($linked[$candidate['slug']])) {
                continue;
            }

            $found = $this->firstFreeMatch($texts, $candidate['text'], $edits);

            if (null === $found) {
                continue;
            }

            [$index, $offset, $length] = $found;
            $edits[] = [$index, $offset, $length, $candidate['href']];
            $linked[$candidate['slug']] = true;
        }

        if ([] === $edits) {
            return $html;
        }

        return $this->apply($html, $texts, $spans, $edits);
    }

    /**
     * Every spelling that links a term, longest first. A term's aliases are
     * spellings of the same definition, so they share one link budget.
     *
     * @param list<Term> $terms
     *
     * @return list<array{text: string, slug: string, href: string}>
     */
    private function candidates(array $terms, string $language): array
    {
        $candidates = [];

        foreach ($terms as $term) {
            $href = GlossaryUrl::term($language, $term->slug);

            foreach ([$term->term, ...$term->aliases] as $text) {
                $text = trim($text);

                if ('' !== $text) {
                    $candidates[] = ['text' => $text, 'slug' => $term->slug, 'href' => $href];
                }
            }
        }

        usort(
            $candidates,
            static fn (array $left, array $right): int => mb_strlen($right['text']) <=> mb_strlen($left['text']),
        );

        return $candidates;
    }

    /**
     * Split the html into tag-free text regions and remember where each one
     * sat, so the edits can go back into the original string.
     *
     * @return array{list<string>, list<array{int, int}>}
     */
    private function textRegions(string $html): array
    {
        $texts = [];
        $spans = [];
        $skipDepth = 0;
        $offset = 0;
        $length = \strlen($html);

        while ($offset < $length) {
            $next = strpos($html, '<', $offset);

            if (false === $next) {
                if (0 === $skipDepth && $offset < $length) {
                    $spans[] = [$offset, $length - $offset];
                    $texts[] = substr($html, $offset);
                }

                break;
            }

            if ($next > $offset && 0 === $skipDepth) {
                $spans[] = [$offset, $next - $offset];
                $texts[] = substr($html, $offset, $next - $offset);
            }

            $close = strpos($html, '>', $next);

            if (false === $close) {
                break;
            }

            $tag = substr($html, $next, $close - $next + 1);

            if (1 === preg_match('~^<\s*(/?)\s*([a-zA-Z0-9]+)~', $tag, $match)) {
                $name = strtolower($match[2]);

                // Tags whose content is not prose, plus the ones a link may not
                // nest in.
                if (in_array($name, ['a', 'code', 'pre', 'script', 'style', 'textarea', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
                    $skipDepth = '/' === $match[1]
                        ? max(0, $skipDepth - 1)
                        : $skipDepth + 1;
                }
            }

            $offset = $close + 1;
        }

        return [$texts, $spans];
    }

    /**
     * @param list<string>                          $texts
     * @param list<array{int, int, int, string}>     $edits
     *
     * @return array{int, int, int}|null
     */
    private function firstFreeMatch(array $texts, string $text, array $edits): ?array
    {
        $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($text, '/') . '(?![\p{L}\p{N}])/iu';

        foreach ($texts as $index => $haystack) {
            if (0 === preg_match_all($pattern, $haystack, $matches, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($matches[0] as $match) {
                $offset = (int) $match[1];
                $length = \strlen((string) $match[0]);

                if (!$this->overlaps($index, $offset, $length, $edits)) {
                    return [$index, $offset, $length];
                }
            }
        }

        return null;
    }

    /**
     * @param list<array{int, int, int, string}> $edits
     */
    private function overlaps(int $index, int $offset, int $length, array $edits): bool
    {
        foreach ($edits as [$editIndex, $editOffset, $editLength]) {
            if ($editIndex === $index
                && $offset < $editOffset + $editLength
                && $editOffset < $offset + $length
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string>                      $texts
     * @param list<array{int, int}>             $spans
     * @param list<array{int, int, int, string}> $edits
     */
    private function apply(string $html, array $texts, array $spans, array $edits): string
    {
        $byText = [];

        foreach ($edits as $edit) {
            $byText[$edit[0]][] = $edit;
        }

        // Back to front, so an edit never moves the offsets of the one before.
        $positions = array_keys($spans);
        rsort($positions);

        foreach ($positions as $index) {
            if (!isset($byText[$index])) {
                continue;
            }

            $text = $texts[$index];
            $editsHere = $byText[$index];
            usort($editsHere, static fn (array $left, array $right): int => $right[1] <=> $left[1]);

            foreach ($editsHere as [, $offset, $length, $href]) {
                $text = substr($text, 0, $offset)
                    . '<a class="glossary-term" href="' . $href . '">' . substr($text, $offset, $length) . '</a>'
                    . substr($text, $offset + $length);
            }

            [$start, $spanLength] = $spans[$index];
            $html = substr($html, 0, $start) . $text . substr($html, $start + $spanLength);
        }

        return $html;
    }
}
