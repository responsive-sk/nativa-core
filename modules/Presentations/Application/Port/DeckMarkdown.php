<?php

declare(strict_types = 1);

namespace Modules\Presentations\Application\Port;

use InvalidArgumentException;
use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Presentations\Application\Services\DeckRenderer;
use Modules\Presentations\Domain\DeckSettings;
use Modules\Presentations\Domain\DeckStatus;
use Modules\Presentations\Domain\DeckTransition;
use Modules\Presentations\Domain\SlideLayout;
use Modules\Presentations\Domain\SlideSectionBackground;
use Modules\Presentations\Domain\SlideSectionKind;
use Modules\Presentations\Domain\SlideTone;

/**
 * DeckMarkdown: one deck as one Markdown file, and back.
 *
 * The file is `<dir>/<locale>/<slug>.md`: front matter carrying the deck, its
 * slides in order and each slide's grid sections, and an empty body. Every
 * fact is in the front matter, because a split between front matter and body
 * would give a slide's text two owners and two ways to lose it.
 *
 * The reader accepts a bounded subset, not YAML: one document, mappings of
 * scalars, `slides` and `sections` as block sequences, strings as double
 * quoted JSON strings, integers, `true` / `false`, and `|` or `|-` block
 * scalars for `body` and `notes`. Anything else is refused with the file and
 * the line rather than guessed, so a hand edit outside the subset stops the
 * import instead of importing something else.
 *
 * A body that ends with a newline is written with `|` and one that does not
 * with `|-`, so the trailing break survives the trip. Two or more trailing
 * breaks are normalised to one: a body is prose, and the store never holds the
 * blank tail the writer would have to count.
 *
 * The codec is a pure translation. It touches no SQL and judges no media path:
 * `DeckRenderer::mediaPath()` owns what can be drawn, and `droppedMedia()`
 * reports what it would drop while the value stays as it was written.
 *
 * @phpstan-type DeckFile array{locale: string, slug: string, title: string, eyebrow: string, summary: string, cta_label: string, hero_media: string, is_hero: bool, mono_motion: bool, split: bool, transition: string, autoplay: int, status: string, slides: list<SlideFile>}
 * @phpstan-type SlideFile array{position: int, eyebrow: string, title: string, body: string, media: string, media_alt: string, tone: string, notes: string, layout: string, sections: list<SectionFile>}
 * @phpstan-type SectionFile array{grid_row: int, grid_column: int, row_span: int, column_span: int, kind: string, body: string, media: string, media_alt: string, background: string, background_image: string}
 * @phpstan-type DeckInput array{locale: string, slug: string, title: string, eyebrow: string, summary: string, cta_label: string, hero_media: string, status: string, mono_motion: string, split: string, transition: string, autoplay: string}
 * @phpstan-type SlideInput array{eyebrow: string, title: string, body: string, media: string, media_alt: string, tone: string, notes: string, layout: string, sections: list<SectionFile>}
 */
final class DeckMarkdown
{
    /**
     * The keys a deck's front matter carries, and the type each one holds.
     *
     * @return array<string, string>
     */
    private static function deckShape(): array
    {
        return [
            'locale' => 'string',
            'slug' => 'string',
            'title' => 'string',
            'eyebrow' => 'string',
            'summary' => 'string',
            'cta_label' => 'string',
            'hero_media' => 'string',
            'is_hero' => 'bool',
            'mono_motion' => 'bool',
            'split' => 'bool',
            'transition' => 'string',
            'autoplay' => 'int',
            'status' => 'string',
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function slideShape(): array
    {
        return [
            'position' => 'int',
            'eyebrow' => 'string',
            'title' => 'string',
            'body' => 'string',
            'media' => 'string',
            'media_alt' => 'string',
            'tone' => 'string',
            'notes' => 'string',
            'layout' => 'string',
            'sections' => 'list',
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function sectionShape(): array
    {
        return [
            'grid_row' => 'int',
            'grid_column' => 'int',
            'row_span' => 'int',
            'column_span' => 'int',
            'kind' => 'string',
            'body' => 'string',
            'media' => 'string',
            'media_alt' => 'string',
            'background' => 'string',
            'background_image' => 'string',
        ];
    }

    /**
     * The bytes of one deck, in the documented key order.
     *
     * @param array<string, mixed> $deck a deck row with `slides`, each slide
     *                                   carrying its `sections`
     */
    public function write(array $deck): string
    {
        $lines = ['---'];
        $lines[] = 'locale: ' . self::string((string) ($deck['locale'] ?? ''));
        $lines[] = 'slug: ' . self::string((string) ($deck['slug'] ?? ''));
        $lines[] = 'title: ' . self::string((string) ($deck['title'] ?? ''));
        $lines[] = 'eyebrow: ' . self::string((string) ($deck['eyebrow'] ?? ''));
        $lines[] = 'summary: ' . self::string((string) ($deck['summary'] ?? ''));
        $lines[] = 'cta_label: ' . self::string((string) ($deck['cta_label'] ?? ''));
        $lines[] = 'hero_media: ' . self::string((string) ($deck['hero_media'] ?? ''));
        $lines[] = 'is_hero: ' . self::boolean((bool) ($deck['is_hero'] ?? false));
        $lines[] = 'mono_motion: ' . self::boolean((bool) ($deck['mono_motion'] ?? false));
        $lines[] = 'split: ' . self::boolean((bool) ($deck['split'] ?? true));
        $lines[] = 'transition: ' . self::string((string) ($deck['transition'] ?? DeckTransition::None->value));
        $lines[] = 'autoplay: ' . (int) ($deck['autoplay'] ?? 0);
        $lines[] = 'status: ' . self::string((string) ($deck['status'] ?? DeckStatus::Draft->value));

        $slides = is_array($deck['slides'] ?? null) ? $deck['slides'] : [];
        $lines[] = [] === $slides ? 'slides: []' : 'slides:';

        foreach ($slides as $slide) {
            if (!is_array($slide)) {
                continue;
            }

            $lines[] = '  - position: ' . (int) ($slide['position'] ?? 0);
            $lines[] = '    eyebrow: ' . self::string((string) ($slide['eyebrow'] ?? ''));
            $lines[] = '    title: ' . self::string((string) ($slide['title'] ?? ''));
            $lines = [...$lines, ...$this->prose(4, 'body', (string) ($slide['body'] ?? ''))];
            $lines[] = '    media: ' . self::string((string) ($slide['media'] ?? ''));
            $lines[] = '    media_alt: ' . self::string((string) ($slide['media_alt'] ?? ''));
            $lines[] = '    tone: ' . self::string((string) ($slide['tone'] ?? SlideTone::Dark->value));
            $lines = [...$lines, ...$this->prose(4, 'notes', (string) ($slide['notes'] ?? ''))];
            $lines[] = '    layout: ' . self::string((string) ($slide['layout'] ?? SlideLayout::Auto->value));

            $sections = is_array($slide['sections'] ?? null) ? $slide['sections'] : [];
            $lines[] = [] === $sections ? '    sections: []' : '    sections:';

            foreach ($sections as $section) {
                if (!is_array($section)) {
                    continue;
                }

                $lines[] = '      - grid_row: ' . (int) ($section['grid_row'] ?? 1);
                $lines[] = '        grid_column: ' . (int) ($section['grid_column'] ?? 1);
                $lines[] = '        row_span: ' . max(1, (int) ($section['row_span'] ?? 1));
                $lines[] = '        column_span: ' . max(1, (int) ($section['column_span'] ?? 1));
                $lines[] = '        kind: ' . self::string((string) ($section['kind'] ?? SlideSectionKind::Text->value));
                $lines = [...$lines, ...$this->prose(8, 'body', (string) ($section['body'] ?? ''))];
                $lines[] = '        media: ' . self::string((string) ($section['media'] ?? ''));
                $lines[] = '        media_alt: ' . self::string((string) ($section['media_alt'] ?? ''));
                $lines[] = '        background: ' . self::string((string) ($section['background'] ?? ''));
                $lines[] = '        background_image: ' . self::string((string) ($section['background_image'] ?? ''));
            }
        }

        $lines[] = '---';

        return implode("\n", $lines) . "\n";
    }

    /**
     * One file, validated: shape, values, positions and the layout each cell
     * belongs to.
     *
     * @return DeckFile
     */
    public function read(string $markdown, string $path): array
    {
        return $this->document($markdown, $path, true);
    }

    /**
     * One file a person uploaded, judged without the directory rule.
     *
     * The path rule asks a file to sit in a folder named for its locale and to
     * be named for its slug. A browser upload has neither: it hands over bytes
     * and a filename the sender chose. Every value is still validated, and
     * `$name` names the file in each refusal, so the reader keeps one grammar
     * and the upload is the only caller with one rule fewer.
     *
     * @return DeckFile
     */
    public function readUpload(string $markdown, string $name): array
    {
        return $this->document($markdown, $name, false);
    }

    /**
     * @return DeckFile
     */
    private function document(string $markdown, string $path, bool $checkPath): array
    {
        $split = preg_split("/\r\n|\r|\n/", $markdown);
        $lines = array_values(is_array($split) ? $split : []);

        if ('---' !== rtrim($lines[0] ?? '')) {
            throw self::refuse($path, 1, 'the file opens with a --- front matter line');
        }

        $end = null;

        foreach ($lines as $index => $line) {
            if ($index > 0 && '---' === rtrim($line)) {
                $end = $index;

                break;
            }
        }

        if (null === $end) {
            throw self::refuse($path, 1, 'the front matter is not closed by a --- line');
        }

        foreach (array_slice($lines, $end + 1) as $offset => $line) {
            $number = $end + 2 + $offset;

            if ('' === trim($line)) {
                continue;
            }

            if ('---' === rtrim($line)) {
                throw self::refuse($path, $number, 'the file is one document; a second --- is not accepted');
            }

            throw self::refuse($path, $number, 'the front matter carries every fact, so the body is empty');
        }

        $parsed = $this->parse($lines, 1, $end, $path);

        return $this->build($parsed['deck'], $parsed['slides'], $parsed['meta'], $path, $checkPath);
    }

    /**
     * The deck in the shape `PresentationService::create()` and `update()` take.
     *
     * `mono_motion` and `split` are the strings the service reads, not the
     * booleans the file carries, because the panel writes the same two strings.
     *
     * @param DeckFile $file
     *
     * @return DeckInput
     */
    public function deck(array $file): array
    {
        return [
            'locale' => $file['locale'],
            'slug' => $file['slug'],
            'title' => $file['title'],
            'eyebrow' => $file['eyebrow'],
            'summary' => $file['summary'],
            'cta_label' => $file['cta_label'],
            'hero_media' => $file['hero_media'],
            'status' => $file['status'],
            'mono_motion' => $file['mono_motion'] ? '1' : '0',
            'split' => $file['split'] ? '1' : '0',
            'transition' => $file['transition'],
            'autoplay' => (string) $file['autoplay'],
        ];
    }

    /**
     * The slides in the order they were written, for `writeDeck()`.
     *
     * `position` is checked on the way in and dropped here: the service numbers
     * the list it is given, so a second numbering would be a second rule.
     *
     * @param DeckFile $file
     *
     * @return list<SlideInput>
     */
    public function slides(array $file): array
    {
        $slides = [];

        foreach ($file['slides'] as $slide) {
            $slides[] = [
                'eyebrow' => $slide['eyebrow'],
                'title' => $slide['title'],
                'body' => $slide['body'],
                'media' => $slide['media'],
                'media_alt' => $slide['media_alt'],
                'tone' => $slide['tone'],
                'notes' => $slide['notes'],
                'layout' => $slide['layout'],
                'sections' => $slide['sections'],
            ];
        }

        return $slides;
    }

    /**
     * The hero flag, which `create()` and `update()` do not accept: the
     * service's `setHero()` owns the locale's one hero and its transaction.
     *
     * @param DeckFile $file
     */
    public function hero(array $file): bool
    {
        return $file['is_hero'];
    }

    /**
     * The media values `DeckRenderer::mediaPath()` would drop, kept in the file
     * and reported rather than blanked: what a deck draws is the renderer's
     * judgement, and removing an operator's path is a content decision.
     *
     * @param DeckFile $file
     *
     * @return list<string>
     */
    public function droppedMedia(array $file): array
    {
        $paths = [$file['hero_media']];

        foreach ($file['slides'] as $slide) {
            $paths[] = $slide['media'];

            foreach ($slide['sections'] as $section) {
                $paths[] = $section['media'];
                $paths[] = $section['background_image'];
            }
        }

        $dropped = [];

        foreach ($paths as $path) {
            if ('' !== $path && '' === DeckRenderer::mediaPath($path)) {
                $dropped[] = $path;
            }
        }

        return array_values(array_unique($dropped));
    }

    /**
     * @param array<string, mixed>       $deck
     * @param list<array<string, mixed>> $slides
     * @param array<string, int>         $meta
     *
     * @return DeckFile
     */
    private function build(array $deck, array $slides, array $meta, string $path, bool $checkPath = true): array
    {
        $locale = $this->canonicalLocale((string) $deck['locale'], $path, $meta['locale'] ?? 2);
        $slug = (string) $deck['slug'];

        if (1 !== preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $slug)) {
            throw self::refuse($path, $meta['slug'] ?? 2, 'the slug uses letters, digits, dashes and underscores, and starts with a letter or a digit');
        }

        if ($checkPath) {
            $this->assertPath($path, $locale, $slug, $meta);
        }

        $status = DeckStatus::tryFrom((string) $deck['status']);

        if (null === $status) {
            throw self::refuse($path, $meta['status'] ?? 2, sprintf(
                'the status is one of %s, not "%s"',
                self::values(DeckStatus::cases()),
                (string) $deck['status'],
            ));
        }

        $transition = DeckTransition::tryFrom((string) $deck['transition']);

        if (null === $transition) {
            throw self::refuse($path, $meta['transition'] ?? 2, sprintf(
                'the transition is one of %s, not "%s"',
                self::values(DeckTransition::cases()),
                (string) $deck['transition'],
            ));
        }

        $autoplay = (int) $deck['autoplay'];

        if (!DeckSettings::isAutoplay($autoplay)) {
            throw self::refuse($path, $meta['autoplay'] ?? 2, sprintf(
                'the autoplay interval is %s, not %d',
                DeckSettings::autoplayRule(),
                $autoplay,
            ));
        }

        $file = [
            'locale' => $locale,
            'slug' => $slug,
            'title' => (string) $deck['title'],
            'eyebrow' => (string) $deck['eyebrow'],
            'summary' => (string) $deck['summary'],
            'cta_label' => (string) $deck['cta_label'],
            'hero_media' => (string) $deck['hero_media'],
            'is_hero' => (bool) $deck['is_hero'],
            'mono_motion' => (bool) $deck['mono_motion'],
            'split' => (bool) $deck['split'],
            'transition' => $transition->value,
            'autoplay' => $autoplay,
            'status' => $status->value,
            'slides' => [],
        ];

        foreach ($slides as $index => $slide) {
            $prefix = 'slides.' . $index;
            $expected = $index + 1;

            if ((int) $slide['position'] !== $expected) {
                throw self::refuse($path, $meta[$prefix . '.position'] ?? 2, sprintf(
                    'slide positions are 1 to %d in file order; this one is %d where %d belongs',
                    count($slides),
                    (int) $slide['position'],
                    $expected,
                ));
            }

            $tone = SlideTone::tryFrom((string) $slide['tone']);

            if (null === $tone) {
                throw self::refuse($path, $meta[$prefix . '.tone'] ?? 2, sprintf(
                    'the tone is one of %s, not "%s"',
                    self::values(SlideTone::cases()),
                    (string) $slide['tone'],
                ));
            }

            $layoutValue = (string) $slide['layout'];
            $layout = SlideLayout::tryFrom($layoutValue);

            if (null === $layout) {
                throw self::refuse($path, $meta[$prefix . '.layout'] ?? 2, sprintf(
                    'the layout is one of %s, not "%s"',
                    self::values(SlideLayout::cases()),
                    $layoutValue,
                ));
            }

            $sections = is_array($slide['sections'] ?? null) ? $slide['sections'] : [];

            $file['slides'][] = [
                'position' => $expected,
                'eyebrow' => (string) $slide['eyebrow'],
                'title' => (string) $slide['title'],
                'body' => (string) $slide['body'],
                'media' => (string) $slide['media'],
                'media_alt' => (string) $slide['media_alt'],
                'tone' => $tone->value,
                'notes' => (string) $slide['notes'],
                'layout' => $layout->value,
                'sections' => $this->cells($sections, $layout, $path, $prefix, $meta),
            ];
        }

        return $file;
    }

    /**
     * The cells of one slide, checked against the layout that holds them.
     *
     * Two checks, not one: the layout owns which rectangle exists, and the
     * unique start cell is the placement rule the store keeps. A section over
     * another one is refused here so the whole directory is judged before the
     * first write.
     *
     * @param list<array<string, mixed>> $sections
     * @param array<string, int>         $meta
     *
     * @return list<SectionFile>
     */
    private function cells(array $sections, SlideLayout $layout, string $path, string $prefix, array $meta): array
    {
        $cells = [];
        $placed = [];

        foreach ($sections as $index => $section) {
            $key = $prefix . '.sections.' . $index . '.';
            $kindValue = (string) $section['kind'];
            $kind = SlideSectionKind::tryFrom($kindValue);

            if (null === $kind) {
                throw self::refuse($path, $meta[$key . 'kind'] ?? 2, sprintf(
                    'the kind is one of %s, not "%s"',
                    self::values(SlideSectionKind::cases()),
                    $kindValue,
                ));
            }

            $background = SlideSectionBackground::normalize((string) $section['background']);

            if (null === $background) {
                throw self::refuse($path, $meta[$key . 'background'] ?? 2, 'a section background is a #rrggbb colour or empty');
            }

            $row = (int) $section['grid_row'];
            $column = (int) $section['grid_column'];
            $rowSpan = (int) $section['row_span'];
            $columnSpan = (int) $section['column_span'];

            if ($rowSpan < 1 || $columnSpan < 1) {
                throw self::refuse($path, $meta[$key . 'row_span'] ?? 2, 'a section covers at least one row and one column');
            }

            if (!$layout->coversArea($row, $column, $rowSpan, $columnSpan)) {
                throw self::refuse($path, $meta[$key . 'grid_row'] ?? 2, sprintf(
                    'row %d, column %d spanning %d x %d leaves the %s layout',
                    $row,
                    $column,
                    $rowSpan,
                    $columnSpan,
                    $layout->value,
                ));
            }

            $cell = $row . ':' . $column;

            foreach ($placed as $other) {
                if ($cell === $other['cell']) {
                    throw self::refuse($path, $meta[$key . 'grid_row'] ?? 2, sprintf('row %d, column %d holds two sections', $row, $column));
                }

                if ($row < $other['row'] + $other['row_span']
                    && $row + $rowSpan > $other['row']
                    && $column < $other['column'] + $other['column_span']
                    && $column + $columnSpan > $other['column']
                ) {
                    throw self::refuse($path, $meta[$key . 'grid_row'] ?? 2, sprintf(
                        'two sections cover row %d, column %d',
                        max($row, $other['row']),
                        max($column, $other['column']),
                    ));
                }
            }

            $placed[] = [
                'cell' => $cell,
                'row' => $row,
                'column' => $column,
                'row_span' => $rowSpan,
                'column_span' => $columnSpan,
            ];
            $cells[] = [
                'grid_row' => $row,
                'grid_column' => $column,
                'row_span' => $rowSpan,
                'column_span' => $columnSpan,
                'kind' => $kind->value,
                'body' => (string) $section['body'],
                'media' => (string) $section['media'],
                'media_alt' => (string) $section['media_alt'],
                'background' => $background,
                'background_image' => (string) $section['background_image'],
            ];
        }

        return $cells;
    }

    /**
     * The canonical code of a locale, and a refusal for one the site does not
     * speak: `ContentLocaleMapper::code()` answers the default for an unknown
     * value, so a typo would otherwise import under the wrong language.
     */
    private function canonicalLocale(string $raw, string $path, int $line): string
    {
        $mapper = ContentLocaleServices::mapper();
        $code = $mapper->code($raw);

        if ($raw !== $code && $raw !== $mapper->languageCode($code)) {
            throw self::refuse($path, $line, sprintf(
                'the locale is one of %s, not "%s"',
                implode(', ', $mapper->locales()),
                $raw,
            ));
        }

        return $code;
    }

    /**
     * The file's place must agree with what it says: the path is the deck's
     * identity, so a mismatch is refused rather than resolved in favour of
     * either side.
     *
     * @param array<string, int> $meta
     */
    private function assertPath(string $path, string $locale, string $slug, array $meta): void
    {
        $name = basename($path);

        if (!str_ends_with($name, '.md') || substr($name, 0, -3) !== $slug) {
            throw self::refuse($path, $meta['slug'] ?? 2, sprintf(
                'the front matter says "%s" and the file is named "%s"; a deck is <dir>/<locale>/<slug>.md',
                $slug,
                $name,
            ));
        }

        $directory = basename(dirname($path));

        if (ContentLocaleServices::mapper()->code($directory) !== $locale) {
            throw self::refuse($path, $meta['locale'] ?? 2, sprintf(
                'the front matter says "%s" and the directory says "%s"',
                $locale,
                $directory,
            ));
        }
    }

    /**
     * The front matter, parsed but not yet judged by value.
     *
     * @param list<string> $lines
     *
     * @return array{deck: array<string, mixed>, slides: list<array<string, mixed>>, meta: array<string, int>}
     */
    private function parse(array $lines, int $start, int $end, string $path): array
    {
        $deck = [];
        $slides = [];
        $meta = [];
        $slide = null;
        $sections = [];
        $section = null;
        $inSections = false;
        $hasSlides = false;
        $slideIndex = 0;

        for ($i = $start; $i < $end; $i++) {
            $line = $lines[$i];
            $number = $i + 1;

            if ('' === trim($line)) {
                continue;
            }

            $indent = self::indentOf($line, $path, $number);
            $text = rtrim(substr($line, $indent));

            if (0 === $indent) {
                if ('slides:' === $text || 'slides: []' === $text) {
                    if ($hasSlides) {
                        throw self::refuse($path, $number, '"slides" is written twice');
                    }

                    $hasSlides = true;
                    $meta['slides'] = $number;

                    continue;
                }

                [$key, $value] = $this->entry($lines, $i, $end, 0, 2, $path);
                $this->claim($deck, $key, self::deckShape(), $path, $number);
                $deck[$key] = $this->typed($value, self::deckShape()[$key], $key, $path, $number);
                $meta[$key] = $number;

                continue;
            }

            if (2 === $indent) {
                if (!str_starts_with(substr($line, 2), '- ')) {
                    throw self::refuse($path, $number, 'a slide starts with "  - key: value"');
                }

                if (null !== $slide) {
                    $slides[] = $this->closeSlide($slide, $sections, $section, $path, $slideIndex, $meta);
                }

                $slideIndex = count($slides);
                $slide = [];
                $sections = [];
                $section = null;
                $inSections = false;
                [$key, $value] = $this->entry($lines, $i, $end, 4, 6, $path);
                $this->claim($slide, $key, self::slideShape(), $path, $number);
                $slide[$key] = $this->typed($value, self::slideShape()[$key], $key, $path, $number);
                $meta['slides.' . $slideIndex . '.line'] = $number;
                $meta['slides.' . $slideIndex . '.' . $key] = $number;

                continue;
            }

            if (4 === $indent) {
                if (null === $slide) {
                    throw self::refuse($path, $number, 'a slide key belongs under "slides:"');
                }

                if ('sections:' === $text || 'sections: []' === $text) {
                    $this->claim($slide, 'sections', self::slideShape(), $path, $number);
                    $slide['sections'] = [];
                    $inSections = true;
                    $meta['slides.' . $slideIndex . '.sections'] = $number;

                    continue;
                }

                [$key, $value] = $this->entry($lines, $i, $end, 4, 6, $path);
                $this->claim($slide, $key, self::slideShape(), $path, $number);
                $slide[$key] = $this->typed($value, self::slideShape()[$key], $key, $path, $number);
                $meta['slides.' . $slideIndex . '.' . $key] = $number;

                continue;
            }

            if (6 === $indent) {
                if (null === $slide || !$inSections) {
                    throw self::refuse($path, $number, 'a section belongs under a slide\'s "sections:"');
                }

                if (!str_starts_with(substr($line, 6), '- ')) {
                    throw self::refuse($path, $number, 'a section starts with "      - grid_row: 1"');
                }

                if (null !== $section) {
                    $sections[] = $this->closeSection($section, $path, $meta, $slideIndex, count($sections));
                }

                $section = [];
                [$key, $value] = $this->entry($lines, $i, $end, 8, 10, $path);
                $this->claim($section, $key, self::sectionShape(), $path, $number);
                $section[$key] = $this->typed($value, self::sectionShape()[$key], $key, $path, $number);
                $meta['slides.' . $slideIndex . '.sections.' . count($sections) . '.' . $key] = $number;

                continue;
            }

            if (8 === $indent) {
                if (null === $section) {
                    throw self::refuse($path, $number, 'a section key belongs under a section');
                }

                [$key, $value] = $this->entry($lines, $i, $end, 8, 10, $path);
                $this->claim($section, $key, self::sectionShape(), $path, $number);
                $section[$key] = $this->typed($value, self::sectionShape()[$key], $key, $path, $number);
                $meta['slides.' . $slideIndex . '.sections.' . count($sections) . '.' . $key] = $number;

                continue;
            }

            throw self::refuse($path, $number, 'indentation is 0, 2, 4, 6 or 8 spaces');
        }

        if (null !== $slide) {
            $slides[] = $this->closeSlide($slide, $sections, $section, $path, $slideIndex, $meta);
        }

        if (!$hasSlides) {
            throw self::refuse($path, $start + 1, 'the front matter is missing "slides"');
        }

        foreach (array_keys(self::deckShape()) as $key) {
            if (!array_key_exists($key, $deck)) {
                throw self::refuse($path, $start + 1, 'the front matter is missing ' . $key);
            }
        }

        return ['deck' => $deck, 'slides' => $slides, 'meta' => $meta];
    }

    /**
     * @param array<string, mixed>       $slide
     * @param list<array<string, mixed>> $sections
     * @param array<string, mixed>|null  $section
     * @param array<string, int>         $meta
     *
     * @return array<string, mixed>
     */
    private function closeSlide(array $slide, array $sections, ?array $section, string $path, int $index, array $meta): array
    {
        if (null !== $section) {
            $sections[] = $this->closeSection($section, $path, $meta, $index, count($sections));
        }

        if (array_key_exists('sections', $slide)) {
            $slide['sections'] = $sections;
        }

        $this->requireKeys($slide, self::slideShape(), $path, $meta['slides.' . $index . '.line'] ?? 2);

        return $slide;
    }

    /**
     * @param array<string, mixed> $section
     * @param array<string, int>   $meta
     *
     * @return array<string, mixed>
     */
    private function closeSection(array $section, string $path, array $meta, int $slideIndex, int $index): array
    {
        $this->requireKeys(
            $section,
            self::sectionShape(),
            $path,
            $meta['slides.' . $slideIndex . '.sections.' . $index . '.grid_row'] ?? 2,
        );

        return $section;
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $shape
     */
    private function requireKeys(array $row, array $shape, string $path, int $line): void
    {
        foreach (array_keys($shape) as $key) {
            if (!array_key_exists($key, $row)) {
                throw self::refuse($path, $line, 'the record is missing ' . $key);
            }
        }
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $shape
     */
    private function claim(array &$row, string $key, array $shape, string $path, int $line): void
    {
        if (!array_key_exists($key, $shape)) {
            throw self::refuse($path, $line, sprintf(
                '"%s" is not a key here; the keys are %s',
                $key,
                implode(', ', array_keys($shape)),
            ));
        }

        if (array_key_exists($key, $row)) {
            throw self::refuse($path, $line, sprintf('"%s" is written twice', $key));
        }
    }

    private function typed(mixed $value, string $type, string $key, string $path, int $line): mixed
    {
        $actual = match (true) {
            is_string($value) => 'string',
            is_int($value) => 'int',
            is_bool($value) => 'bool',
            default => 'value',
        };

        if ($actual !== $type) {
            throw self::refuse($path, $line, sprintf('"%s" is %s, and this file holds %s', $key, $actual, $type));
        }

        return $value;
    }

    /**
     * Read one `key: value` line, consuming a block scalar beneath it.
     *
     * @param list<string> $lines
     *
     * @return array{0: string, 1: string|int|bool}
     */
    private function entry(array $lines, int &$i, int $end, int $strip, int $content, string $path): array
    {
        $text = substr($lines[$i], $strip);
        $colon = strpos($text, ':');
        $number = $i + 1;

        if (false === $colon || 0 === $colon) {
            throw self::refuse($path, $number, 'a line is a "key: value" pair');
        }

        $key = rtrim(substr($text, 0, $colon));
        $rest = trim(substr($text, $colon + 1));

        if ('|' !== $rest && '|-' !== $rest) {
            return [$key, self::scalar($rest, $path, $number)];
        }

        if (!in_array($key, ['body', 'notes'], true)) {
            throw self::refuse($path, $number, 'a block scalar is only body and notes');
        }

        $value = [];
        $j = $i + 1;

        while ($j < $end) {
            $next = $lines[$j];

            if ('' === trim($next)) {
                $value[] = '';
                $j++;

                continue;
            }

            if (self::indentOf($next, $path, $j + 1) < $content) {
                break;
            }

            $value[] = substr($next, $content);
            $j++;
        }

        while ([] !== $value && '' === $value[count($value) - 1]) {
            array_pop($value);
        }

        $i = $j - 1;

        return [$key, [] === $value ? '' : implode("\n", $value) . ('|' === $rest ? "\n" : '')];
    }

    /**
     * A scalar the writer could have written: a double quoted JSON string, an
     * integer, or true / false.
     */
    private function scalar(string $text, string $path, int $line): string|int|bool
    {
        if ('' === $text) {
            throw self::refuse($path, $line, 'a value is always written, "" for an empty string');
        }

        $first = $text[0];

        if ('&' === $first) {
            throw self::refuse($path, $line, 'a YAML anchor is not accepted');
        }

        if ('*' === $first) {
            throw self::refuse($path, $line, 'a YAML alias is not accepted');
        }

        if ('!' === $first) {
            throw self::refuse($path, $line, 'a YAML tag is not accepted');
        }

        if ('[' === $first || '{' === $first) {
            throw self::refuse($path, $line, 'a flow collection is not accepted; write a block sequence');
        }

        if ('>' === $first || '|' === $first) {
            throw self::refuse($path, $line, 'a block scalar is only body and notes');
        }

        if ('true' === $text) {
            return true;
        }

        if ('false' === $text) {
            return false;
        }

        if (1 === preg_match('/^-?[0-9]+$/', $text)) {
            return (int) $text;
        }

        if ('"' === $first) {
            $decoded = json_decode($text);

            if (!is_string($decoded)) {
                throw self::refuse($path, $line, 'the double quoted string is not valid JSON');
            }

            return $decoded;
        }

        throw self::refuse($path, $line, 'a bare value is not accepted; quote a string, or write an integer, true or false');
    }

    /**
     * The count of leading spaces, with a tab and an odd count refused: the
     * writer indents in twos, and a tab is the one indent a reader cannot
     * agree with an author about.
     */
    private static function indentOf(string $line, string $path, int $number): int
    {
        $lead = strspn($line, ' ');

        if (isset($line[$lead]) && "\t" === $line[$lead]) {
            throw self::refuse($path, $number, 'a tab cannot indent; use spaces');
        }

        if (0 !== $lead % 2) {
            throw self::refuse($path, $number, 'indentation is an even number of spaces');
        }

        return $lead;
    }

    /**
     * @return list<string>
     */
    private function prose(int $indent, string $name, string $value): array
    {
        // A Markdown file is LF. The panel stores what a browser posted, and a
        // textarea on Windows posts CRLF, so a body written verbatim would put
        // a carriage return inside a line and read back as something else.
        $value = str_replace(["\r\n", "\r"], "\n", $value);

        if ('' === $value) {
            return [str_repeat(' ', $indent) . $name . ': ""'];
        }

        $final = str_ends_with($value, "\n");
        $lines = [str_repeat(' ', $indent) . $name . ': ' . ($final ? '|' : '|-')];
        $block = $final ? substr($value, 0, -1) : $value;

        foreach (explode("\n", $block) as $line) {
            $lines[] = '' === $line ? '' : str_repeat(' ', $indent + 2) . $line;
        }

        return $lines;
    }

    /**
     * The accepted values of a closed set, in the order the enum declares
     * them, for a refusal that names what would have been read.
     *
     * @param list<\BackedEnum> $cases
     */
    private static function values(array $cases): string
    {
        return implode(', ', array_map(static fn (\BackedEnum $case): string => (string) $case->value, $cases));
    }

    private static function string(string $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded : '""';
    }

    private static function boolean(bool $value): string
    {
        return $value ? 'true' : 'false';
    }

    private static function refuse(string $path, int $line, string $message): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf('%s:%d: %s', $path, $line, $message));
    }
}
