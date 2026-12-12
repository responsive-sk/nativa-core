<?php

declare(strict_types = 1);

namespace Modules\Markdown\Application\Services;

use Modules\Core\Domain\Slug;
use Modules\Markdown\Interfaces\HTTP\Markdown\MarkdownBlockContext;
use Modules\Markdown\Interfaces\HTTP\Markdown\MarkdownBlockRegistry;

/**
 * MarkdownRenderer — zero-dependency Markdown renderer for blog articles.
 *
 * Covers the starter-kit article subset on purpose (no full CommonMark):
 * YAML front matter, headings, paragraphs, fenced code blocks, blockquotes,
 * horizontal rules, unordered/ordered lists, pipe tables, bold/italic, code
 * spans, links and images. All text is HTML-escaped first and markup is applied
 * on top, so article content can never inject raw HTML.
 */
final class MarkdownRenderer
{
    /**
     * Slugify a human string (tag, category, heading) into a URL-safe slug
     * with the diacritics folding the heading anchors use — č→c, š→s,
     * ž→z, … so Slovak values yield clean ASCII slugs.
     *
     * The folding table is the kernel's (`Modules\Core\Domain\Slug`): the
     * themes and the site homepage build the same tag URLs and may not import
     * this module, so a second copy of the map here is how the two encodings
     * drifted apart in the first place.
     */
    public static function slugify(string $text): string
    {
        return Slug::of($text);
    }

    /**
     * Render Markdown to HTML.
     */
    public function render(string $markdown, ?MarkdownBlockContext $context = null): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $markdown));
        $html = '';
        $count = count($lines);
        $i = 0;

        while ($i < $count) {
            $block = $this->renderBlock($lines, $count, $i);
            $html .= $block['html'];
            $i = $block['next'];
        }

        // Feature placeholders (`{{form:slug}}` and friends) are expanded here,
        // after the HTML exists: a block works on rendered markup, and the
        // registry is what keeps this renderer free of any module import.
        return MarkdownBlockRegistry::expand($html, $context);
    }

    /**
     * Render one block starting at line $i. Always consumes at least one line.
     *
     * @param list<string> $lines
     *
     * @return array{html: string, next: int}
     */
    private function renderBlock(array $lines, int $count, int $i): array
    {
        $line = $lines[$i];

        // Blank line — separator only.
        if ('' === trim($line)) {
            return ['html' => '', 'next' => $i + 1];
        }

        // Fenced code block ``` / ~~~
        if (1 === preg_match('/^\s*(```|~~~)/', $line, $fenceMatch)) {
            return $this->renderFence($lines, $count, $i, $fenceMatch[1]);
        }

        // Heading ###### → #.
        if (1 === preg_match('/^(#{1,6})\s+(.*)$/', $line, $headingMatch)) {
            return $this->renderHeading($headingMatch, $i);
        }

        // Horizontal rule.
        if (1 === preg_match('/^\s*(?:-{3,}|\*{3,}|_{3,})\s*$/', $line)) {
            return ['html' => "<hr>\n", 'next' => $i + 1];
        }

        // Blockquote — consecutive > lines merge into one paragraph.
        if (1 === preg_match('/^\s*>/', $line)) {
            return $this->renderBlockquote($lines, $count, $i);
        }

        // Pipe table — a | line followed by a |---| separator row.
        if (1 === preg_match('/^\s*\|/', $line)
            && isset($lines[$i + 1])
            && 1 === preg_match('/^\s*\|?\s*:?-{2,}:?\s*(?:\|\s*:?-{2,}:?\s*)*\|?\s*$/', $lines[$i + 1])) {
            return $this->renderTable($lines, $count, $i);
        }

        // Unordered or ordered list, at any depth.
        if (null !== self::listMarker($line)) {
            return $this->renderListItems($lines, $count, $i);
        }

        // Paragraph — accumulate until a blank line or a new block starts.
        return $this->renderParagraph($lines, $count, $i);
    }

    /**
     * @param list<string> $lines
     *
     * @return array{html: string, next: int}
     */
    private function renderFence(array $lines, int $count, int $i, string $fence): array
    {
        // Extract language from info string: ```php → 'php'
        $lang = '';
        if (1 === preg_match('/^\s*`{3,}\s*(\S+)/', $lines[$i], $langMatch)) {
            $lang = htmlspecialchars(strtolower($langMatch[1]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        $i++;
        $code = [];

        while ($i < $count && 0 === preg_match('/^\s*' . preg_quote($fence, '/') . '/', $lines[$i])) {
            $code[] = $lines[$i];
            $i++;
        }
        $i++; // skip the closing fence

        $langAttr = '' !== $lang ? ' class="language-' . $lang . '"' : '';
        $dataLang = '' !== $lang ? ' data-lang="' . $lang . '"' : '';

        return [
            'html' => '<pre' . $dataLang . '><code' . $langAttr . '>' . htmlspecialchars(implode("\n", $code), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code></pre>' . "\n",
            'next' => $i,
        ];
    }

    /**
     * @param array<int, string> $match
     *
     * @return array{html: string, next: int}
     */
    private function renderHeading(array $match, int $i): array
    {
        $level = strlen($match[1]);
        $text = $this->inline($match[2]);
        // Decode entities AFTER stripping tags — inline() escapes first, so
        // the anchor and TOC text must see "A & B", not "A &amp; B" (which
        // would slug to "a-amp-b" and double-escape on output).
        $anchor = $this->headingAnchor(
            html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $level,
        );
        $id = '' !== $anchor ? ' id="' . $anchor . '"' : '';

        // A level-2 heading of the `Časť I > Title` shape is a section label,
        // not a sentence: split it so a theme can set the numbering quietly
        // instead of repeating it at display size on every section. The split
        // runs on the RAW heading text, before inline(), so a title carrying
        // `code` still splits; each part is inlined on its own, and the
        // separator span echoes the character that was written instead of
        // inserting one (no em dash comes out of this renderer).
        if (2 === $level) {
            $parts = preg_split('/\s+([>—–])\s+/u', $match[2], 2, PREG_SPLIT_DELIM_CAPTURE);

            if (is_array($parts) && 3 === count($parts)
                && '' !== trim($parts[0]) && '' !== trim($parts[2])
                && mb_strlen(trim($parts[0]), 'UTF-8') <= 24) {
                $text = '<span data-heading-prefix>' . $this->inline(trim($parts[0])) . '</span>'
                    . '<span data-heading-dash> ' . $this->inline(trim($parts[1])) . ' </span>'
                    . '<span data-heading-title>' . $this->inline(trim($parts[2])) . '</span>';
            }
        }

        return [
            'html' => '<h' . $level . $id . '>' . $text . '</h' . $level . '>' . "\n",
            'next' => $i + 1,
        ];
    }

    /**
     * Extract the "On this page" heading list (h2/h3 with a non-empty id)
     * from rendered article HTML — the same HTML the browser sees, so TOC
     * anchors always match the heading ids actually present.
     *
     * @return list<array{level: int, text: string, anchor: string}>
     */
    public function extractHeadings(string $html): array
    {
        if (false === preg_match_all('/<h([23])\s+id="([^"]+)"[^>]*>(.*?)<\/h\1>/is', $html, $matches, PREG_SET_ORDER)) {
            return [];
        }

        $headings = [];

        foreach ($matches as $match) {
            $headings[] = [
                'level'  => (int) $match[1],
                // inline() escapes first — decode so the TOC text is the
                // visible "A & B" and not re-escaped on output.
                'text'   => trim(html_entity_decode(strip_tags($match[3]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')),
                'anchor' => $match[2],
            ];
        }

        return $headings;
    }

    /**
     * Slugified anchor for a heading — h2/h3 only (TOC levels), diacritics
     * folded (č→c, š→s, ž→z, …) so Slovak headings yield clean ASCII slugs
     * (same convention as the FTS search diacritics folding). Empty string
     * when the heading is only punctuation/symbols (no usable id).
     */
    private function headingAnchor(string $text, int $level): string
    {
        if (2 !== $level && 3 !== $level) {
            return '';
        }

        // Fold diacritics FIRST (strtolower is not multibyte-safe), then
        // lowercase the now-ASCII slug.
        $slug = Slug::fold($text);
        $slug = (string) (preg_replace('/[^a-z0-9\s-]/', '', $slug) ?? '');
        $slug = (string) (preg_replace('/[\s-]+/', '-', $slug) ?? '');

        return trim($slug, '-');
    }

    /**
     * @param list<string> $lines
     *
     * @return array{html: string, next: int}
     */
    private function renderBlockquote(array $lines, int $count, int $i): array
    {
        $quote = [];

        while ($i < $count && 1 === preg_match('/^\s*>/', $lines[$i])) {
            $quote[] = (string) preg_replace('/^\s*>\s?/', '', $lines[$i]);
            $i++;
        }

        return [
            'html' => '<blockquote><p>' . $this->inline(implode(' ', $quote)) . '</p></blockquote>' . "\n",
            'next' => $i,
        ];
    }

    /**
     * @param list<string> $lines
     *
     * @return array{html: string, next: int}
     */
    private function renderTable(array $lines, int $count, int $i): array
    {
        $rows = [];

        while ($i < $count && 1 === preg_match('/^\s*\|/', $lines[$i]) && '' !== trim($lines[$i])) {
            if (0 === preg_match('/^\s*\|?\s*:?-{2,}:?\s*(?:\|\s*:?-{2,}:?\s*)*\|?\s*$/', $lines[$i])) {
                $rows[] = array_map(trim(...), explode('|', trim($lines[$i], "| \t")));
            }
            $i++;
        }

        if ([] === $rows) {
            return ['html' => '', 'next' => $i];
        }

        $html = '<table><thead><tr>';
        foreach ($rows[0] as $cell) {
            $html .= '<th>' . $this->inline($cell) . '</th>';
        }
        $html .= '</tr></thead><tbody>';

        for ($r = 1, $rowCount = count($rows); $r < $rowCount; $r++) {
            $html .= '<tr>';
            foreach ($rows[$r] as $cell) {
                $html .= '<td>' . $this->inline($cell) . '</td>';
            }
            $html .= '</tr>';
        }

        $html .= '</tbody></table>' . "\n";

        return ['html' => $html, 'next' => $i];
    }

    /**
     * Render one list, and every list nested under its items.
     *
     * A marker opens an item at its own indentation, and a marker indented
     * deeper opens a list inside the item above it, so nesting survives the
     * render. A blank line between two markers of the same shape does not end
     * the list: a loose list is still one list, which is what keeps an ordered
     * list counting instead of starting a second `<ol>` at 1.
     *
     * @param list<string> $lines
     *
     * @return array{html: string, next: int}
     */
    private function renderListItems(array $lines, int $count, int $i): array
    {
        $marker = self::listMarker($lines[$i]);
        $base = $marker['indent'] ?? 0;
        $shape = $marker['type'] ?? 'ul';
        $items = [];
        $item = ['lines' => [], 'blocks' => []];

        while ($i < $count) {
            $line = $lines[$i];

            // A blank line ends the list, unless the next content line is
            // another item of this one: a loose list carries on.
            if ('' === trim($line)) {
                $next = self::nextContentLine($lines, $count, $i + 1);

                if ($next >= $count) {
                    break;
                }

                $after = self::listMarker($lines[$next]);

                if (null === $after || $after['indent'] !== $base || $after['type'] !== $shape) {
                    break;
                }

                $i = $next;

                continue;
            }

            $current = self::listMarker($line);

            if (null !== $current) {
                // A marker at this list's own indentation starts the next item.
                if ($current['indent'] === $base && $current['type'] === $shape) {
                    if ([] !== $item['lines'] || [] !== $item['blocks']) {
                        $items[] = $item;
                    }

                    $item = ['lines' => [$current['text']], 'blocks' => []];
                    $i++;

                    continue;
                }

                // A deeper marker opens a list inside the item above it.
                if ($current['indent'] > $base) {
                    $nested = $this->renderListItems($lines, $count, $i);
                    $item['blocks'][] = rtrim($nested['html'], "\n");
                    $i = $nested['next'];

                    continue;
                }

                // A shallower marker belongs to the list this one came from.
                break;
            }

            if ([] === $item['lines'] && [] === $item['blocks']) {
                break;
            }

            // Anything that opens another block ends the list; the outer loop
            // renders it. Without this, a heading or a fence written under the
            // last item would be swallowed as its text.
            if (self::opensBlock($line)) {
                break;
            }

            // A line under the item is its text. An indented line is the
            // wrapped prose an item carries, and a line that lost its indent
            // while the item is still mid-sentence is that same wrap. An
            // unindented line after a finished sentence is a paragraph, and a
            // paragraph ends the list.
            $midSentence = [] !== $item['lines']
                && !self::endsLine($item['lines'][count($item['lines']) - 1]);

            if (self::isIndented($line) || $midSentence) {
                $item['lines'][] = trim($line);
                $i++;

                continue;
            }

            break;
        }

        if ([] !== $item['lines'] || [] !== $item['blocks']) {
            $items[] = $item;
        }

        return [
            'html' => ('ul' === $shape ? '<ul>' : '<ol>') . implode('', array_map(
                fn (array $one): string => '<li>' . $this->renderTextRun($one['lines'])
                    . implode('', $one['blocks']) . '</li>',
                $items,
            )) . ('ul' === $shape ? '</ul>' : '</ol>') . "\n",
            'next' => $i,
        ];
    }

    /**
     * Read the marker a list line opens with: the indentation it sits at, the
     * shape it belongs to (`ul` for `-`, `*`, `+`; `ol` for `1.`) and the
     * item's text. One regex owns the marker for the whole renderer.
     *
     * @return array{indent: int, type: string, text: string}|null
     */
    private static function listMarker(string $line): ?array
    {
        if (1 !== preg_match('/^(\s*)([-*+]|\d+\.)\s+(.*)$/', $line, $match)) {
            return null;
        }

        return [
            'indent' => strlen($match[1]),
            'type'   => str_contains($match[2], '.') ? 'ol' : 'ul',
            'text'   => $match[3],
        ];
    }

    /**
     * The index of the first non-blank line at or after $i, or $count when the
     * rest of the block is blank.
     *
     * @param list<string> $lines
     */
    private static function nextContentLine(array $lines, int $count, int $i): int
    {
        while ($i < $count && '' === trim($lines[$i])) {
            $i++;
        }

        return $i;
    }

    /**
     * Join the source lines of one text run — a paragraph or a list item — into
     * HTML. A source line ends where the reader should see a line end, in two
     * shapes: a sentence that is finished, because the rule is one sentence per
     * line and joining them would undo the rhythm, and a colon, which
     * introduces what the next line says. Any other break is a soft wrap and
     * joins with a space, so emphasis opened on one line closes on the next.
     * The `>` that used to mark a mid-sentence break was retired: the break is
     * a wrap, and a reader does not need to see it.
     *
     * @param list<string> $lines
     */
    private function renderTextRun(array $lines): string
    {
        $runs = [];
        $run = '';

        foreach ($lines as $line) {
            $line = rtrim($line);
            $run = '' === $run ? $line : $run . ' ' . $line;

            if (self::endsLine($line)) {
                $runs[] = $run;
                $run = '';
            }
        }

        if ('' !== $run) {
            $runs[] = $run;
        }

        return implode('<br>', array_map($this->inline(...), $runs));
    }

    /**
     * Does this source line end where the reader should see a line end? A
     * finished sentence does, and so does a colon that introduces what the next
     * line says. Trailing markup and closing punctuation are stripped first, so
     * `**Bold.**` still counts as a finished sentence.
     */
    private static function endsLine(string $line): bool
    {
        return 1 === preg_match('/[.!?…:]$/u', rtrim($line, '*_`„“"\'()]»'));
    }

    /**
     * Does this line open a block of its own? A list item may not swallow a
     * heading, a fence, a quote, a table or a rule. List markers are read by
     * `listMarker()` and never reach this check.
     */
    private static function opensBlock(string $line): bool
    {
        return 1 === preg_match(
            '/^\s*(?:#{1,6}\s|```|~~~|>|\||(?:-{3,}|\*{3,}|_{3,})\s*$)/',
            $line,
        );
    }

    /**
     * Is this line indented under the block it follows? A list item's wrapped
     * prose is indented; a paragraph at the margin is not.
     */
    private static function isIndented(string $line): bool
    {
        return '' !== $line && (' ' === $line[0] || "\t" === $line[0]);
    }

    /**
     * @param list<string> $lines
     *
     * @return array{html: string, next: int}
     */
    private function renderParagraph(array $lines, int $count, int $i): array
    {
        $paragraph = [$lines[$i]];
        $i++;

        while ($i < $count
            && '' !== trim($lines[$i])
            && 0 === preg_match('/^\s*(?:#{1,6})\s/', $lines[$i])
            && 0 === preg_match('/^\s*(?:```|~~~)/', $lines[$i])
            && 0 === preg_match('/^\s*\|/', $lines[$i])
            && 0 === preg_match('/^\s*[-*+]\s/', $lines[$i])
            && 0 === preg_match('/^\s*\d+\.\s/', $lines[$i])
            && 0 === preg_match('/^\s*(?:-{3,}|\*{3,}|_{3,})\s*$/', $lines[$i])
            && 0 === preg_match('/^\s*>/', $lines[$i])) {
            $paragraph[] = $lines[$i];
            $i++;
        }

        // A paragraph that is nothing but a block placeholder is not a
        // paragraph. `{{form:<slug>}}` expands to a `<section>`, so wrapping it
        // in `<p>` shipped `<p><section>` on every page carrying a form —
        // nesting the browser silently closes, one empty paragraph beside each
        // block. The placeholder is left bare and the expansion lands where its
        // own markup expects to. A placeholder INSIDE a sentence keeps its
        // paragraph, because that text is a sentence with a block in it.
        if (1 === \count($paragraph)
            && 1 === preg_match('/^\s*\{\{[a-z0-9_-]+:[^{}]*\}\}\s*$/', $paragraph[0])) {
            return ['html' => trim($paragraph[0]) . "\n", 'next' => $i];
        }

        return [
            'html' => '<p>' . $this->renderTextRun($paragraph) . '</p>' . "\n",
            'next' => $i,
        ];
    }

    /**
     * Split YAML front matter (--- delimited) from the article body.
     *
     * @return array{meta: array<string, mixed>, body: string}
     */
    public function extractFrontMatter(string $markdown): array
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $markdown));
        $meta = [];
        $body = [];

        if ('---' === trim($lines[0])) {
            $i = 1;
            $inMeta = true;
            $count = count($lines);

            while ($i < $count) {
                $line = $lines[$i];

                if ($inMeta && '---' === trim($line)) {
                    $inMeta = false;
                    $i++;

                    continue;
                }

                // Keys may carry hyphens (series-part, author-email, …).
                if ($inMeta && 1 === preg_match('/^([a-zA-Z_][a-zA-Z0-9_-]*):\s*(.*)$/', $line, $match)) {
                    $value = trim($match[2]);

                    if (str_starts_with($value, '[') && str_ends_with($value, ']')) {
                        $meta[$match[1]] = array_values(array_filter(
                            array_map(
                                static fn (string $part): string => trim(stripslashes($part), " \t\"'"),
                                explode(',', substr($value, 1, -1)),
                            ),
                            static fn (string $part): bool => '' !== $part,
                        ));
                    } elseif (in_array(strtolower($value), ['true', 'false'], true)) {
                        $meta[$match[1]] = 'true' === strtolower($value);
                    } else {
                        // Unescape the addslashes() quoting the file writers
                        // apply (BlogCrudService / PageFileStorage serialize) —
                        // without this, every load+save round trip grew
                        // backslashes in front of quotes (\" → \\").
                        $meta[$match[1]] = trim(stripslashes($value), " \t\"'");
                    }
                }

                if (!$inMeta) {
                    $body[] = $line;
                }
                $i++;
            }
        } else {
            $body = $lines;
        }

        return ['meta' => $meta, 'body' => implode("\n", $body)];
    }

    /**
     * Inline formatting for a single escaped text run.
     *
     * Order matters: HTML-escape → code spans → images → bold → italic → links.
     */
    private function inline(string $text): string
    {
        $text = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // Code spans — keep content verbatim (already escaped above).
        $text = (string) (preg_replace_callback(
            '/`([^`]+)`/',
            static fn (array $m): string => '<code>' . $m[1] . '</code>',
            $text,
        ) ?? $text);

        // Images ![alt](url): before links, so the leading `!` is consumed
        // instead of surviving as literal text, and before emphasis, so alt
        // text never carries markup. Only http(s) and root-relative sources
        // are rendered; anything else stays visible as its Markdown source.
        //
        // The image is wrapped in an anchor carrying `data-lightbox-link`, the
        // same contract the gallery block uses: without JavaScript the click
        // opens the full file, and the shared lightbox upgrades it to an
        // overlay. The renderer owns the markup, so no theme repeats the rule.
        $text = (string) (preg_replace_callback(
            '/!\[([^\]]*)\]\(([^)\s]+)\)/',
            function (array $m): string {
                $url = html_entity_decode($m[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

                if (!self::imageUrl($url)) {
                    // Entity brackets keep the failed image from being picked up
                    // by the link pass below; the reader still sees the source.
                    return '!&#91;' . $m[1] . '&#93;(' . $m[2] . ')';
                }

                $src = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

                return '<a data-lightbox-link href="' . $src . '"><img src="' . $src . '" alt="' . $m[1] . '" loading="lazy"></a>';
            },
            $text,
        ) ?? $text);

        // Bold **text** / __text__.
        $text = (string) (preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $text) ?? $text);
        $text = (string) (preg_replace('/__([^_]+)__/', '<strong>$1</strong>', $text) ?? $text);

        // Italic *text* / _text_ — never inside a word.
        $text = (string) (preg_replace(
            '/(^|\s|&gt;|\()\*([^*\s][^*]*)\*(?=\s|$|<|[.,;:!?)])/',
            '$1<em>$2</em>',
            $text,
        ) ?? $text);

        // Links [label](url) — http(s), root-relative and anchor only.
        $text = (string) (preg_replace_callback(
            '/\[([^\]]+)\]\(([^)\s]+)\)/',
            function (array $m): string {
                $url = $m[2];

                if (!preg_match('#^https?://#i', $url) && !str_starts_with($url, '/') && !str_starts_with($url, '#')) {
                    return $m[0];
                }

                return '<a href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . $m[1] . '</a>';
            },
            $text,
        ) ?? $text);

        return $text;
    }

    /**
     * An image source is an absolute http(s) URL or a root-relative path.
     *
     * A protocol-relative `//host/image` is refused: it inherits the page
     * scheme and points outside this site, which is not an article image.
     * `data:`, `javascript:` and relative files stay literal Markdown.
     */
    private static function imageUrl(string $url): bool
    {
        if (str_starts_with($url, '/')) {
            return !str_starts_with($url, '//');
        }

        return 1 === preg_match('#^https?://#i', $url);
    }
}
