<?php

declare(strict_types = 1);

namespace Modules\Presentations\Interfaces\HTTP;

use Modules\Cardboard\Application\Services\CardboardLocale;
use Modules\Cardboard\Interfaces\HTTP\CardboardLayout;
use Modules\Cardboard\Interfaces\HTTP\MarkTabs;
use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Core\Application\Services\View\InlineJs;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Kernel\Contracts\RouterInterface;
use Modules\Media\Interfaces\HTTP\MediaEditorHelper;
use Modules\Presentations\Application\Services\PresentationService;
use Modules\Presentations\Domain\DeckSettings;
use Modules\Presentations\Domain\DeckStatus;
use Modules\Presentations\Domain\DeckTransition;
use Modules\Presentations\Domain\SlideLayout;
use Modules\Presentations\Domain\SlideSectionBackground;
use Modules\Presentations\Domain\SlideSectionKind;
use Modules\Presentations\Domain\SlideTone;

/**
 * PresentationMarkUi — the panel's deck and slide screens, one owner.
 *
 * The actions are thin on purpose: the validation, the fields and the tables
 * live here, so the create and the edit screen cannot disagree about what a
 * deck needs. Every value is escaped, and every POST form carries the panel's
 * CSRF field.
 *
 * @phpstan-import-type Presentation from PresentationService
 * @phpstan-import-type Slide from PresentationService
 * @phpstan-import-type Section from PresentationService
 * @phpstan-import-type SectionInput from PresentationService
 */
final class PresentationMarkUi
{
    /**
     * @return array{data: array<string, string>, errors: list<string>}
     */
    public static function deckRequest(Request $request): array
    {
        $data = [
            'locale' => CardboardLocale::canonical($request->bodyString('locale', 'sk')),
            'slug' => $request->bodyString('slug'),
            'title' => $request->bodyString('title'),
            'eyebrow' => $request->bodyString('eyebrow'),
            'summary' => $request->bodyString('summary'),
            'cta_label' => $request->bodyString('cta_label'),
            'hero_media' => $request->bodyString('hero_media'),
            'mono_motion' => '1' === $request->bodyString('mono_motion') ? '1' : '0',
            'split' => '0' === $request->bodyString('split', '1') ? '0' : '1',
            'transition' => $request->bodyString('transition', DeckTransition::None->value),
            'autoplay' => $request->bodyString('autoplay', '0'),
            'status' => $request->bodyString('status', DeckStatus::Draft->value),
        ];
        $locales = ContentLocaleServices::mapper()->locales();
        $errors = [];

        if (!in_array($data['locale'], $locales, true)) {
            $errors[] = 'Choose one of the site languages.';
        }

        if ('' === trim($data['title'])) {
            $errors[] = 'The deck needs a title.';
        }

        // `summary` is optional: the hero band reads the slide body, and the
        // index line and the meta description render it only when it is set.

        if ('' !== $data['slug'] && 1 !== preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $data['slug'])) {
            $errors[] = 'The slug may use letters, digits, dashes and underscores only.';
        }

        if (null === DeckStatus::tryFrom($data['status'])) {
            $errors[] = 'The status is draft or published.';
        }

        // A value outside either list is refused rather than coerced: a typo
        // that became `none` would be a deck that silently stopped moving.
        if (null === DeckTransition::tryFrom($data['transition'])) {
            $errors[] = 'The slide transition is none, fade or rise.';
        }

        $autoplay = (int) $data['autoplay'];

        if (1 !== preg_match('/^[0-9]{1,2}$/', $data['autoplay']) || !DeckSettings::isAutoplay($autoplay)) {
            $errors[] = 'The autoplay interval is ' . DeckSettings::autoplayRule() . '.';
        }

        return ['data' => $data, 'errors' => $errors];
    }

    /**
     * The refusal also names the stage it belongs to, so the re-rendered form
     * can open the tab that holds the refused field.
     *
     * @return array{data: array<string, string>, errors: list<string>, sections: list<SectionInput>, stage: string|null}
     */
    public static function slideRequest(Request $request): array
    {
        $data = [
            'eyebrow' => $request->bodyString('eyebrow'),
            'title' => $request->bodyString('title'),
            'body' => $request->bodyString('body'),
            'media' => $request->bodyString('media'),
            'media_alt' => $request->bodyString('media_alt'),
            'tone' => $request->bodyString('tone', SlideTone::Dark->value),
            'notes' => $request->bodyString('notes'),
            'layout' => $request->bodyString('layout', SlideLayout::Auto->value),
        ];
        $errors = [];
        $stage = null;

        if ('' === trim($data['title'])) {
            $errors[] = 'The slide needs a title.';
            $stage ??= 'slide';
        }

        if (null === SlideTone::tryFrom($data['tone'])) {
            $errors[] = 'The tone is dark, light or accent.';
            $stage ??= 'slide';
        }

        if ('' !== $data['media'] && '' === trim($data['media_alt'])) {
            $errors[] = 'A slide with an image needs alternative text.';
            $stage ??= 'media';
        }

        $layout = SlideLayout::tryFrom($data['layout']);

        if (null === $layout) {
            $errors[] = 'The slide layout is auto, 2 columns, 2 rows, 2 x 2, 3 x 3 or 4 x 4.';
            $stage ??= 'layout';
        }

        ['sections' => $sections, 'errors' => $sectionErrors] = self::slideSections($request, $layout);

        if ([] !== $sectionErrors) {
            $stage ??= 'cells';
        }

        return [
            'data' => $data,
            'errors' => array_merge($errors, $sectionErrors),
            'sections' => $sections,
            'stage' => $stage,
        ];
    }

    /**
     * The cells of a posted grid, read against the posted layout's bounds.
     *
     * The coordinates are the field names, so a client cannot move a section
     * by renaming one: a coordinate outside the layout is skipped, and an
     * unknown kind is refused. A section also carries the rectangle it covers,
     * so a span past the edge or two sections over one cell are refused here
     * rather than thrown by the store mid save. A cell may also name a move
     * target; the section is re-anchored before the bounds and overlap checks,
     * so a move is the same placement rule as a first write and carries the
     * section's content and span with it. A blank cell is not an error,
     * because leaving a cell empty is the normal case.
     *
     * @return array{sections: list<SectionInput>, errors: list<string>}
     */
    private static function slideSections(Request $request, ?SlideLayout $layout): array
    {
        $cells = $request->body('cells');

        if (!is_array($cells) || null === $layout || !$layout->isGrid()) {
            return ['sections' => [], 'errors' => []];
        }

        $sections = [];
        $errors = [];
        $placed = [];

        foreach ($cells as $row => $columns) {
            if (!is_array($columns)) {
                continue;
            }

            foreach ($columns as $column => $fields) {
                if (!is_array($fields)) {
                    continue;
                }

                $gridRow = (int) $row;
                $gridColumn = (int) $column;

                if (!$layout->covers($gridRow, $gridColumn)) {
                    continue;
                }

                $kind = is_string($fields['kind'] ?? null) ? $fields['kind'] : '';
                $body = is_string($fields['body'] ?? null) ? $fields['body'] : '';
                $media = is_string($fields['media'] ?? null) ? $fields['media'] : '';
                $mediaAlt = is_string($fields['media_alt'] ?? null) ? $fields['media_alt'] : '';
                $background = SlideSectionBackground::normalize(
                    is_string($fields['background'] ?? null) ? $fields['background'] : '',
                );
                $backgroundImage = is_string($fields['background_image'] ?? null) ? trim($fields['background_image']) : '';
                $sectionKind = '' === $kind ? null : SlideSectionKind::tryFrom($kind);

                if (null === $background) {
                    $errors[] = 'A section background is a #rrggbb colour or empty.';

                    continue;
                }

                if (null === $sectionKind) {
                    if ('' === trim($body) && '' === trim($media) && '' === trim($mediaAlt)) {
                        continue;
                    }

                    $errors[] = 'A section with text or media needs a kind.';

                    continue;
                }

                if (SlideSectionKind::Media === $sectionKind) {
                    if ('' === trim($media)) {
                        $errors[] = 'A media section needs an image or a clip.';

                        continue;
                    }

                    if ('' === trim($mediaAlt)) {
                        $errors[] = 'A section with an image needs alternative text.';

                        continue;
                    }
                } elseif ('' === trim($body)) {
                    continue;
                }

                $rowSpan = is_numeric($fields['row_span'] ?? null) ? (int) $fields['row_span'] : 1;
                $columnSpan = is_numeric($fields['column_span'] ?? null) ? (int) $fields['column_span'] : 1;

                if ($rowSpan < 1 || $columnSpan < 1) {
                    $errors[] = 'A section covers at least one row and one column.';

                    continue;
                }

                if (!$layout->coversArea($gridRow, $gridColumn, $rowSpan, $columnSpan)) {
                    $errors[] = 'A section cannot span past the edge of the layout.';

                    continue;
                }

                $move = is_string($fields['move'] ?? null) ? trim($fields['move']) : '';

                if ('' !== $move) {
                    if (1 !== preg_match('/^([1-9][0-9]*):([1-9][0-9]*)$/', $move, $target)) {
                        $errors[] = 'A section can move only to a cell of the layout.';

                        continue;
                    }

                    $gridRow = (int) $target[1];
                    $gridColumn = (int) $target[2];

                    if (!$layout->covers($gridRow, $gridColumn)) {
                        $errors[] = 'A section cannot move outside the layout.';

                        continue;
                    }

                    if (!$layout->coversArea($gridRow, $gridColumn, $rowSpan, $columnSpan)) {
                        $errors[] = 'A section cannot span past the edge of the layout.';

                        continue;
                    }
                }

                $overlap = null;

                foreach ($placed as $other) {
                    if ($gridRow < $other['row'] + $other['row_span']
                        && $gridRow + $rowSpan > $other['row']
                        && $gridColumn < $other['column'] + $other['column_span']
                        && $gridColumn + $columnSpan > $other['column']
                    ) {
                        $overlap = sprintf(
                            'Two sections cover row %d, column %d.',
                            max($gridRow, $other['row']),
                            max($gridColumn, $other['column']),
                        );

                        break;
                    }
                }

                if (null !== $overlap) {
                    $errors[] = $overlap;

                    continue;
                }

                $placed[] = [
                    'row' => $gridRow,
                    'column' => $gridColumn,
                    'row_span' => $rowSpan,
                    'column_span' => $columnSpan,
                ];
                $sections[] = [
                    'grid_row' => $gridRow,
                    'grid_column' => $gridColumn,
                    'row_span' => $rowSpan,
                    'column_span' => $columnSpan,
                    'kind' => $sectionKind->value,
                    'body' => $body,
                    'media' => SlideSectionKind::Media === $sectionKind ? $media : '',
                    'media_alt' => SlideSectionKind::Media === $sectionKind ? $mediaAlt : '',
                    'background' => $background,
                    'background_image' => $backgroundImage,
                ];
            }
        }

        return ['sections' => $sections, 'errors' => $errors];
    }

    public static function requestLocale(Request $request): string
    {
        return CardboardLocale::canonical($request->queryString('locale', 'sk'));
    }

    /**
     * @param array<string, string> $data
     * @param list<string>          $errors
     */
    public static function deckForm(
        ?array $deck,
        array $data,
        array $errors,
        string $locale,
        RouterInterface $router,
    ): string {
        $action = null === $deck
            ? $router->url('presentations.admin.create')
            : $router->url('presentations.admin.edit', ['id' => $deck['id']]);
        $back = $router->url('presentations.admin.index') . '?locale=' . self::language($locale);
        $locales = ContentLocaleServices::mapper()->locales();
        $options = '';

        foreach ($locales as $code) {
            $selected = CardboardLocale::canonical($data['locale'] ?? $locale) === $code ? ' selected' : '';
            $options .= '<option value="' . self::e($code) . '"' . $selected . '>' . self::e($code) . '</option>';
        }

        $status = $data['status'] ?? DeckStatus::Draft->value;
        $content = '<form method="POST" action="' . self::e($action) . '" class="pra-form">'
            . CardboardLayout::csrfField()
            . CardboardLayout::messages($errors, 'err')
            . '<div class="pra-form__grid">'
            . self::select('locale', 'Language', $options)
            . self::field('title', 'Title', $data['title'] ?? '')
            . self::field('slug', 'Slug', $data['slug'] ?? '')
            . self::field('eyebrow', 'Eyebrow', $data['eyebrow'] ?? '')
            . self::field('cta_label', 'Call label', $data['cta_label'] ?? '')
            . self::select('status', 'Status', self::statusOptions($status))
            . self::field('hero_media', 'Hero image path', $data['hero_media'] ?? '', '/storage/uploads/... or https://...')
            . self::checkbox('mono_motion', 'Mono motion', '1' === ($data['mono_motion'] ?? '0'))
            . self::checkbox('split', 'Split layout', '1' === ($data['split'] ?? '1'))
            . '<p class="m-hint">Off stacks the title over the body.</p>'
            . self::select('transition', 'Slide transition', self::transitionOptions($data['transition'] ?? DeckTransition::None->value))
            . self::number(
                'autoplay',
                'Autoplay (seconds)',
                $data['autoplay'] ?? '0',
                '0 turns the clock off. 4 to 30 seconds advances the deck by itself.',
            )
            . self::field('summary', 'Summary (optional)', $data['summary'] ?? '')
            . '</div>'
            . '<div class="m-filter-bar">'
            . '<button class="m-btn m-btn-primary" type="submit">Save deck</button>'
            . '<a class="m-btn m-btn-ghost" href="' . self::e($back) . '">Cancel</a>'
            . '</div>'
            . '</form>';

        return CardboardLayout::render(
            null === $deck ? 'New presentation' : 'Edit presentation',
            $content,
            'presentations',
            router: $router,
        );
    }

    /**
     * @param list<Presentation> $decks
     * @param list<string>       $errors a refused upload, shown above the list
     */
    public static function index(
        array $decks,
        string $locale,
        RouterInterface $router,
        string $toast = '',
        array $errors = [],
    ): string {
        $rows = '';

        foreach ($decks as $deck) {
            $slidesHref = $router->url('presentations.admin.slides', ['id' => $deck['id']])
                . '?locale=' . self::language($locale);
            $editHref = $router->url('presentations.admin.edit', ['id' => $deck['id']])
                . '?locale=' . self::language($locale);
            $heroHref = $router->url('presentations.admin.hero', ['id' => $deck['id']]);
            $deleteHref = $router->url('presentations.admin.delete', ['id' => $deck['id']]);
            $downloadHref = $router->url('presentations.admin.download', ['id' => $deck['id']]);

            // The flag is set and cleared from this cell, so a deck that is
            // already the hero still carries a button rather than a badge only.
            $hero = ($deck['is_hero']
                ? '<span class="m-badge m-badge-ok">hero</span>'
                    . '<form method="POST" action="' . self::e($heroHref) . '" class="pra-inline">'
                    . '<input type="hidden" name="hero" value="0">'
                : '<form method="POST" action="' . self::e($heroHref) . '" class="pra-inline">')
                . CardboardLayout::csrfField()
                . '<input type="hidden" name="locale" value="' . self::e($locale) . '">'
                . '<button class="m-btn m-btn-ghost m-btn-sm" type="submit">'
                . ($deck['is_hero'] ? 'Turn off hero' : 'Use as hero') . '</button></form>';

            $heroBadge = $deck['is_hero'] ? '<span class="m-badge m-badge-ok">hero</span>' : '';
            $heroForm = '<form method="POST" action="' . self::e($heroHref) . '" class="pra-inline">'
                . CardboardLayout::csrfField()
                . '<input type="hidden" name="locale" value="' . self::e($locale) . '">'
                . ($deck['is_hero'] ? '<input type="hidden" name="hero" value="0">' : '')
                . '<button class="m-btn m-btn-ghost m-btn-sm" type="submit">'
                . ($deck['is_hero'] ? 'Turn off hero' : 'Use as hero') . '</button></form>';
            $deleteForm = '<form method="POST" action="' . self::e($deleteHref) . '" class="pra-inline">'
                . CardboardLayout::csrfField()
                . '<input type="hidden" name="locale" value="' . self::e($locale) . '">'
                . '<button class="m-btn m-btn-ghost m-btn-sm" type="submit" aria-label="Delete">' . CardboardLayout::iconDelete() . '</button>'
                . '</form>';

            // A read, not a write: the file leaves the panel the way the
            // export would write it, and nothing in the tree changes.
            $downloadLink = '<a class="m-btn m-btn-ghost m-btn-sm" href="' . self::e($downloadHref) . '">Download .md</a>';

            $rows .= '<tr data-deck-id="' . $deck['id'] . '">'
                . '<td><strong>' . self::e($deck['title']) . '</strong><br><span class="m-text-muted">/prezentacie/' . self::e($deck['slug']) . '</span></td>'
                . '<td><span class="m-badge">' . self::e($deck['status']) . '</span>'
                . '<br><span class="m-text-muted">' . $deck['slide_count'] . ' slides</span>'
                . ('' === $heroBadge ? '' : ' ' . $heroBadge)
                . '</td>'
                . '<td><a class="m-btn m-btn-ghost m-btn-sm" href="' . self::e($slidesHref) . '">Slides</a> '
                . '<a class="m-btn m-btn-ghost m-btn-sm" href="' . self::e($editHref) . '">' . CardboardLayout::iconEdit() . '</a>'
                . '<details class="pra-actions" data-deck-actions style="display:inline-block;vertical-align:top">'
                . '<summary class="m-btn m-btn-ghost m-btn-sm" style="cursor:pointer">More</summary>'
                . '<div style="padding:6px 0">' . $downloadLink . $heroForm . $deleteForm . '</div>'
                . '</details></td></tr>';
        }

        $mapper = ContentLocaleServices::mapper();
        $current = $mapper->code($locale);
        $codes = $mapper->locales();
        $next = $codes[0] === $current ? ($codes[1] ?? $codes[0]) : $codes[0];
        $create = $router->url('presentations.admin.create') . '?locale=' . self::language($locale);
        $toggle = $router->url('presentations.admin.index') . '?locale=' . self::language($next);
        // One file, because a browser hands over one file: the directory form
        // of the import is the CLI's, and it validates a whole tree first.
        $upload = '<form method="POST" action="' . self::e($router->url('presentations.admin.import')) . '"'
            . ' enctype="multipart/form-data" class="pra-inline">'
            . CardboardLayout::csrfField()
            . '<input type="file" name="deck" accept=".md,text/markdown" aria-label="Deck file">'
            . '<label class="m-text-muted"><input type="checkbox" name="replace" value="1"> Replace an existing deck</label>'
            . '<button class="m-btn m-btn-ghost" type="submit">Import .md</button>'
            . '</form>';
        $content = ('' === $toast ? '' : CardboardLayout::toast($toast))
            . CardboardLayout::messages($errors, 'err')
            . '<div class="m-filter-bar">'
            . '<a class="m-btn m-btn-primary" href="' . self::e($create) . '">New presentation</a>'
            . '<a class="m-btn m-btn-ghost" href="' . self::e($toggle) . '">' . self::e($mapper->isDefault($current) ? 'English' : 'Slovak') . '</a>'
            . $upload
            . '</div>'
            . ('' === $rows
                ? CardboardLayout::emptyState('No presentation yet', 'Create the first deck.')
                : '<div class="m-table-scroll"><table class="m-table"><thead><tr><th>Deck</th><th>Status</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div>');

        return CardboardLayout::render('Presentations', $content, 'presentations', router: $router);
    }

    /**
     * The deck's slides, in stored order, with the order route it posts to.
     *
     * The table and the rows carry the ids and the route; the handle and its
     * `draggable` attribute are the script's, so a page whose script did not
     * run offers the buttons and nothing it cannot honour. The status region
     * is where the script prints a refusal, because this screen has no other
     * place for a message that arrives without a reload.
     *
     * @param Presentation $presentation
     * @param list<Slide>  $slides
     * @param list<string> $errors
     */
    public static function slides(
        array $presentation,
        array $slides,
        string $locale,
        RouterInterface $router,
        array $errors = [],
    ): string {
        $rows = '';
        $total = count($slides);
        $orderHref = $router->url('presentations.admin.slide.order', ['id' => $presentation['id']]);

        foreach ($slides as $index => $slide) {
            $editHref = $router->url('presentations.admin.slide.edit', ['id' => $presentation['id'], 'slideId' => $slide['id']])
                . '?locale=' . self::language($locale);
            $moveHref = $router->url('presentations.admin.slide.move', ['id' => $presentation['id'], 'slideId' => $slide['id']]);
            $deleteHref = $router->url('presentations.admin.slide.delete', ['id' => $presentation['id'], 'slideId' => $slide['id']]);

            $layout = SlideLayout::tryFrom($slide['layout']) ?? SlideLayout::Auto;

            $rows .= '<tr data-slide-id="' . $slide['id'] . '"'
                . ' data-slide-title="' . self::e($slide['title']) . '">'
                . '<td><strong>' . $slide['position'] . '.</strong> <strong>' . self::e($slide['title']) . '</strong>'
                . '<br><span class="m-text-muted">' . self::e($slide['tone']) . '</span></td>'
                . '<td><span class="m-badge" data-slide-layout="' . self::e($layout->value) . '">' . self::e($layout->label()) . '</span></td>'
                . '<td><a class="m-btn m-btn-ghost m-btn-sm" href="' . self::e($editHref) . '">' . CardboardLayout::iconEdit() . '</a>'
                . '<details class="pra-actions" data-slide-actions style="display:inline-block;vertical-align:top">'
                . '<summary class="m-btn m-btn-ghost m-btn-sm" style="cursor:pointer">Move</summary>'
                . '<div style="padding:6px 0">'
                . '<form method="POST" action="' . self::e($moveHref) . '" class="pra-inline">'
                . CardboardLayout::csrfField()
                . '<input type="hidden" name="direction" value="up">'
                . '<button class="m-btn m-btn-ghost m-btn-sm" type="submit"' . (0 === $index ? ' disabled' : '') . ' aria-label="Move up">&uarr;</button></form>'
                . '<form method="POST" action="' . self::e($moveHref) . '" class="pra-inline">'
                . CardboardLayout::csrfField()
                . '<input type="hidden" name="direction" value="down">'
                . '<button class="m-btn m-btn-ghost m-btn-sm" type="submit"' . ($index + 1 === $total ? ' disabled' : '') . ' aria-label="Move down">&darr;</button></form>'
                . '<form method="POST" action="' . self::e($deleteHref) . '" class="pra-inline">'
                . CardboardLayout::csrfField()
                . '<button class="m-btn m-btn-ghost m-btn-sm" type="submit" aria-label="Delete">' . CardboardLayout::iconDelete() . '</button>'
                . '</form></div></details>'
                . '</td></tr>';
        }

        $create = $router->url('presentations.admin.slide.create', ['id' => $presentation['id']])
            . '?locale=' . self::language($locale);
        $back = $router->url('presentations.admin.index') . '?locale=' . self::language($locale);
        $content = '<p class="m-text-muted">' . self::e($presentation['title']) . '</p>'
            . CardboardLayout::messages($errors, 'err')
            . '<div class="m-filter-bar">'
            . '<a class="m-btn m-btn-primary" href="' . self::e($create) . '">New slide</a>'
            . '<a class="m-btn m-btn-ghost" href="' . self::e($back) . '">Back to decks</a>'
            . '</div>'
            . '<div data-slide-order-status role="status" aria-live="polite" class="m-text-muted"></div>'
            . ('' === $rows
                ? CardboardLayout::emptyState('No slide yet', 'A deck without slides has no hero.')
                : '<div class="m-table-scroll"><table class="m-table" data-slide-order data-order-url="' . self::e($orderHref) . '"><thead><tr><th>Slide</th><th>Layout</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div>')
            . CardboardLayout::script(InlineJs::file('Modules/Presentations/Interfaces/HTTP/assets/scripts/slide-order.js'));

        return CardboardLayout::render('Slides', $content, 'presentations', router: $router);
    }

    /**
     * @param Presentation               $presentation
     * @param array<string, string>      $data
     * @param list<string>               $errors
     * @param list<array<string, mixed>> $sections
     * @param string|null                $refusedStage the stage the refusal names, if any
     */
    public static function slideForm(
        array $presentation,
        ?array $slide,
        array $data,
        array $errors,
        string $locale,
        RouterInterface $router,
        array $sections = [],
        ?string $refusedStage = null,
    ): string {
        $action = null === $slide
            ? $router->url('presentations.admin.slide.create', ['id' => $presentation['id']])
            : $router->url('presentations.admin.slide.edit', ['id' => $presentation['id'], 'slideId' => $slide['id']]);
        $back = $router->url('presentations.admin.slides', ['id' => $presentation['id']])
            . '?locale=' . self::language($locale);
        $tone = $data['tone'] ?? SlideTone::Dark->value;
        $options = '';

        foreach (SlideTone::cases() as $case) {
            $options .= '<option value="' . $case->value . '"' . ($tone === $case->value ? ' selected' : '') . '>' . self::e($case->label()) . '</option>';
        }

        $layout = SlideLayout::tryFrom(
            (string) ($data['layout'] ?? ($slide['layout'] ?? SlideLayout::Auto->value)),
        ) ?? SlideLayout::Auto;
        $open = [] !== $errors;
        $cellsTitle = 'Cells · ' . count($sections) . ' of '
            . ($layout->rows() * $layout->columns()) . ' filled';
        $sectionFields = $layout->isGrid() ? self::sectionFields($layout, $sections, $open) : '';
        $tabs = [
            [
                'key' => 'slide',
                'title' => 'Slide',
                'class' => 'pra-stage',
                'body' => '<div class="pra-form__grid">'
                    . self::field('title', 'Title', $data['title'] ?? '')
                    . self::field('eyebrow', 'Eyebrow', $data['eyebrow'] ?? '')
                    . self::select('tone', 'Tone', $options)
                    . self::textarea('body', 'Body (Markdown)', $data['body'] ?? '')
                    . self::textarea('notes', 'Speaker notes', $data['notes'] ?? '')
                    . '</div>',
            ],
            [
                'key' => 'media',
                'title' => 'Media',
                'class' => 'pra-stage',
                'body' => '<div class="pra-form__grid">'
                    . self::field('media', 'Image or video path', $data['media'] ?? '', '/storage/uploads/... or https://...')
                    . '<button type="button" class="m-btn m-btn-ghost" data-action="open-media-picker" data-target="media" style="white-space:nowrap;font-size:12px;">Pick from Media</button>'
                    . self::field('media_alt', 'Image alternative', $data['media_alt'] ?? '')
                    . '</div>',
            ],
            [
                'key' => 'layout',
                'title' => 'Layout',
                'class' => 'pra-stage',
                'body' => '<div class="pra-form__grid">'
                    . self::select('layout', 'Layout', self::layoutOptions($layout))
                    . '<div class="m-field"><span class="m-field-label">Layout preview</span>'
                    . self::layoutVisual($layout) . '</div>'
                    . '</div>'
                    . '<p class="m-hint">Auto keeps the deck\'s split and keeps a grid\'s cells for later.'
                    . ' A grid places a section in a cell, a section may cover several cells,'
                    . ' a section may move to another cell, and the slide\'s title stays its name.</p>',
            ],
        ];

        if ($layout->isGrid()) {
            $tabs[] = [
                'key' => 'cells',
                'title' => $cellsTitle,
                'class' => 'pra-stage',
                'body' => $sectionFields,
            ];
        }

        // A refused save opens the tab that holds the refused field, so the
        // message and the control it names share one view. A tab the form does
        // not render falls back to what the slide says.
        $active = MarkTabs::active($tabs, $refusedStage, 'slide');

        $content = '<form method="POST" action="' . self::e($action) . '" class="pra-form">'
            . CardboardLayout::csrfField()
            . CardboardLayout::messages($errors, 'err')
            . MarkTabs::render($tabs, $active, 'Slide sections')
            . '<div class="m-filter-bar">'
            . '<button class="m-btn m-btn-primary" type="submit">Save slide</button>'
            . '<a class="m-btn m-btn-ghost" href="' . self::e($back) . '">Cancel</a>'
            . '</div>'
            . '</form>'
            . MediaEditorHelper::editorScript($router, null)
            . ($layout->isGrid()
                ? CardboardLayout::script(InlineJs::file('Modules/Presentations/Interfaces/HTTP/assets/scripts/slide-grid.js'))
                : '')
            . MarkTabs::script();

        return CardboardLayout::render(
            null === $slide ? 'New slide' : 'Edit slide',
            $content,
            'presentations',
            router: $router,
        );
    }

    /**
     * One field set per cell of a grid, in reading order.
     *
     * The server renders the cells of the layout the slide already has, so a
     * layout is chosen and saved once before its cells appear. A cell's field
     * names carry its coordinates, which is why the parser reads them from the
     * names instead of trusting a hidden index. Its span selects stop at the
     * edge of the layout, so the form cannot offer a rectangle the store would
     * refuse.
     *
     * @param list<array<string, mixed>> $sections
     */
    private static function sectionFields(SlideLayout $layout, array $sections, bool $open = false): string
    {
        if (!$layout->isGrid()) {
            return '';
        }

        $stored = [];
        $covered = [];

        foreach ($sections as $section) {
            $row = (int) ($section['grid_row'] ?? 0);
            $column = (int) ($section['grid_column'] ?? 0);
            $rowSpan = max(1, (int) ($section['row_span'] ?? 1));
            $columnSpan = max(1, (int) ($section['column_span'] ?? 1));
            $stored[$row . ':' . $column] = $section;

            if (!$layout->coversArea($row, $column, $rowSpan, $columnSpan)) {
                continue;
            }

            for ($coveredRow = $row; $coveredRow < $row + $rowSpan; $coveredRow++) {
                for ($coveredColumn = $column; $coveredColumn < $column + $columnSpan; $coveredColumn++) {
                    if ($coveredRow === $row && $coveredColumn === $column) {
                        continue;
                    }

                    $covered[$coveredRow . ':' . $coveredColumn] = [$row, $column];
                }
            }
        }

        $html = self::spanMap($layout, $sections)
            . '<p class="m-hint">A cell holds a line or two. A section may cover several'
            . ' cells; the cells it covers name the section that holds them.'
            . ' A background is #rrggbb, and the deck prints the ink that reads on it.'
            . ' Drag a box edge to resize, or use the selects in its field set.'
            . ' The slide clips what does not fit.</p>'
            . '<div class="pra-sections">';

        for ($row = 1; $row <= $layout->rows(); $row++) {
            for ($column = 1; $column <= $layout->columns(); $column++) {
                $section = $stored[$row . ':' . $column] ?? null;
                $prefix = 'cells[' . $row . '][' . $column . ']';
                $mediaId = 'cell-' . $row . '-' . $column . '-media';
                $backgroundId = 'cell-' . $row . '-' . $column . '-background';

                if (null === $section && isset($covered[$row . ':' . $column])) {
                    [$coverRow, $coverColumn] = $covered[$row . ':' . $column];
                    $html .= '<p class="m-hint" data-covered-cell="' . $row . ':' . $column . '">'
                        . 'Row ' . $row . ', column ' . $column . ' is covered by the section at row '
                        . $coverRow . ', column ' . $coverColumn . '. Edit that section to free it.</p>';

                    continue;
                }

                $rowSpan = max(1, (int) ($section['row_span'] ?? 1));
                $columnSpan = max(1, (int) ($section['column_span'] ?? 1));
                $html .= '<details class="pra-section"' . ($open ? ' open' : '') . '>'
                    . '<summary>' . self::e(self::cellSummary($row, $column, $section, $rowSpan, $columnSpan)) . '</summary>'
                    . '<div class="pra-form__grid">'
                    . self::select($prefix . '[kind]', 'Kind', self::kindOptions((string) ($section['kind'] ?? '')))
                    . self::select($prefix . '[row_span]', 'Rows covered', self::spanOptions(
                        $layout->rows() - $row + 1,
                        (int) ($section['row_span'] ?? 1),
                    ))
                    . self::select($prefix . '[column_span]', 'Columns covered', self::spanOptions(
                        $layout->columns() - $column + 1,
                        (int) ($section['column_span'] ?? 1),
                    ))
                    . self::backgroundField($prefix, (string) ($section['background'] ?? ''))
                    . '<label class="m-field"><span class="m-field-label">Background image</span>'
                    . '<input class="m-input" type="text" id="' . $backgroundId . '"'
                    . ' name="' . self::e($prefix . '[background_image]') . '"'
                    . ' value="' . self::e((string) ($section['background_image'] ?? '')) . '"'
                    . ' placeholder="/storage/uploads/... or https://..."></label>'
                    . '<button type="button" class="m-btn m-btn-ghost" data-action="open-media-picker"'
                    . ' data-target="' . $backgroundId . '" style="white-space:nowrap;font-size:12px;">Pick from Media</button>'
                    . '<label class="m-btn m-btn-ghost" style="white-space:nowrap;font-size:12px;cursor:pointer;">'
                    . 'Upload image<input type="file" accept="image/jpeg,image/png,image/gif,image/webp"'
                    . ' data-background-upload="' . $backgroundId . '" style="display:none"></label>'
                    . '<span class="m-hint" data-background-upload-status="' . $backgroundId . '"'
                    . ' role="status" aria-live="polite"></span>'
                    . self::select($prefix . '[move]', 'Move to', self::moveOptions($layout, $row, $column))
                    . self::textarea($prefix . '[body]', 'Section text (Markdown)', (string) ($section['body'] ?? ''))
                    . '<label class="m-field"><span class="m-field-label">Image or video path</span>'
                    . '<input class="m-input" type="text" id="' . $mediaId . '"'
                    . ' name="' . $prefix . '[media]" value="' . self::e((string) ($section['media'] ?? '')) . '"'
                    . ' placeholder="/storage/uploads/... or https://..."></label>'
                    . '<button type="button" class="m-btn m-btn-ghost" data-action="open-media-picker"'
                    . ' data-target="' . $mediaId . '" style="white-space:nowrap;font-size:12px;">Pick from Media</button>'
                    . self::field($prefix . '[media_alt]', 'Image alternative', (string) ($section['media_alt'] ?? ''))
                    . '</div></details>';
            }
        }

        return $html . '</div>';
    }

    /**
     * The line a folded cell shows: where it is, what it holds, how far it
     * reaches. An empty cell says so, and a one by one cell names no span.
     *
     * @param array<string, mixed>|null $section
     */
    private static function cellSummary(int $row, int $column, ?array $section, int $rowSpan, int $columnSpan): string
    {
        $kind = null === $section ? null : SlideSectionKind::tryFrom((string) ($section['kind'] ?? ''));
        $parts = ['Row ' . $row . ', column ' . $column, null === $kind ? 'Empty' : $kind->label()];

        if ($rowSpan > 1) {
            $parts[] = $rowSpan . ' rows';
        }

        if ($columnSpan > 1) {
            $parts[] = $columnSpan . ' columns';
        }

        return implode(' · ', $parts);
    }

    /**
     * The board an operator drags a section's edge on.
     *
     * Every stored section is one box placed where the deck places it, with a
     * handle on its right and bottom edge. A handle is a button, so the
     * keyboard reaches it and the arrow keys move it, and the script writes
     * the same two selects the POST already carries. A page whose script did
     * not run keeps the selects and loses only the gesture.
     *
     * The board is a grid of fixed tracks drawn with inline styles, since the
     * panel's sheet is the theme's and a module does not add entries to it.
     * An empty cell is a placeholder, so the operator can see the rectangle a
     * section covers against the layout it covers it in.
     *
     * @param list<array<string, mixed>> $sections
     */
    private static function spanMap(SlideLayout $layout, array $sections): string
    {
        $rows = $layout->rows();
        $columns = $layout->columns();
        $occupied = [];
        $boxes = '';

        foreach ($sections as $section) {
            $row = (int) ($section['grid_row'] ?? 0);
            $column = (int) ($section['grid_column'] ?? 0);
            $rowSpan = max(1, (int) ($section['row_span'] ?? 1));
            $columnSpan = max(1, (int) ($section['column_span'] ?? 1));

            if (isset($occupied[$row . ':' . $column])) {
                // A refused save can post two sections in one cell; the board
                // keeps the first box rather than stacking the second on it.
                continue;
            }

            if (!$layout->coversArea($row, $column, $rowSpan, $columnSpan)) {
                continue;
            }

            for ($coveredRow = $row; $coveredRow < $row + $rowSpan; $coveredRow++) {
                for ($coveredColumn = $column; $coveredColumn < $column + $columnSpan; $coveredColumn++) {
                    $occupied[$coveredRow . ':' . $coveredColumn] = true;
                }
            }

            $kind = SlideSectionKind::tryFrom((string) ($section['kind'] ?? ''));
            $label = null === $kind ? '' : $kind->label();
            $summary = 'Row ' . $row . ', column ' . $column;

            $boxes .= '<div class="pra-map__section" data-span-section'
                . ' data-row="' . $row . '" data-column="' . $column . '"'
                . ' data-row-span="' . $rowSpan . '" data-column-span="' . $columnSpan . '"'
                . ' style="grid-area:' . $row . ' / ' . $column . ' / span ' . $rowSpan
                . ' / span ' . $columnSpan . ';position:relative;padding:8px;'
                . 'border:1px solid #c8c8c8;border-radius:8px;background:#f6f6f6;'
                . 'overflow:hidden;min-width:0;min-height:0">'
                . '<span class="m-text-muted" style="display:block;font-size:11px">' . self::e($summary) . '</span>'
                . ('' === $label ? '' : '<strong style="display:block;font-size:12px">' . self::e($label) . '</strong>')
                . '<button type="button" data-span-handle="column"'
                . ' aria-label="Resize columns of the section at ' . self::e($summary) . '"'
                . ' title="Drag the right edge"'
                . ' style="position:absolute;top:0;right:0;bottom:0;width:10px;border:0;'
                . 'padding:0;background:transparent;cursor:col-resize;touch-action:none"></button>'
                . '<button type="button" data-span-handle="row"'
                . ' aria-label="Resize rows of the section at ' . self::e($summary) . '"'
                . ' title="Drag the bottom edge"'
                . ' style="position:absolute;left:0;right:0;bottom:0;height:10px;border:0;'
                . 'padding:0;background:transparent;cursor:row-resize;touch-action:none"></button>'
                . '</div>';
        }

        if ('' === $boxes) {
            return '';
        }

        $empty = '';

        for ($row = 1; $row <= $rows; $row++) {
            for ($column = 1; $column <= $columns; $column++) {
                if (isset($occupied[$row . ':' . $column])) {
                    continue;
                }

                $empty .= '<div class="pra-map__cell" aria-hidden="true"'
                    . ' style="grid-area:' . $row . ' / ' . $column . ';'
                    . 'border:1px dashed #d0d0d0;border-radius:8px"></div>';
            }
        }

        return '<div class="pra-span-map" data-span-map data-rows="' . $rows . '"'
            . ' data-columns="' . $columns . '"'
            . ' style="display:grid;grid-template-columns:repeat(' . $columns . ',minmax(0,1fr));'
            . 'grid-auto-rows:64px;gap:6px;margin:0 0 8px">' . $empty . $boxes . '</div>'
            . '<div data-span-status role="status" aria-live="polite" class="m-text-muted"></div>';
    }

    /**
     * The cells a section may move to, with the cell it holds now as the
     * first, selected option. The server still refuses a target that leaves
     * the layout or lands on another section, because a select is a
     * convenience and not the rule.
     */
    private static function moveOptions(SlideLayout $layout, int $row, int $column): string
    {
        $options = '<option value="" selected>Keep this cell</option>';

        for ($targetRow = 1; $targetRow <= $layout->rows(); $targetRow++) {
            for ($targetColumn = 1; $targetColumn <= $layout->columns(); $targetColumn++) {
                if ($targetRow === $row && $targetColumn === $column) {
                    continue;
                }

                $value = $targetRow . ':' . $targetColumn;
                $options .= '<option value="' . $value . '">Row ' . $targetRow
                    . ', column ' . $targetColumn . '</option>';
            }
        }

        return $options;
    }

    /**
     * A layout drawn as the cells it offers.
     *
     * The picture repeats the layout's own track counts, and `auto` is one
     * box because it is the slide's split rather than a grid. The tracks are
     * inline: the panel's sheet belongs to the theme, and a module does not
     * add entries to it. The label beside the picture is the name a reader
     * hears, so the drawing itself stays out of the accessibility tree.
     */
    private static function layoutVisual(SlideLayout $layout): string
    {
        $rows = max(1, $layout->rows());
        $columns = max(1, $layout->columns());
        $cells = '';

        for ($row = 1; $row <= $rows; $row++) {
            for ($column = 1; $column <= $columns; $column++) {
                $cells .= '<span data-layout-cell="' . $row . ':' . $column . '"'
                    . ' style="display:block;background:' . ($layout->isGrid() ? '#e6e6e6' : '#f2f2f2')
                    . ';border-radius:2px"></span>';
            }
        }

        return '<span class="pra-layout" data-slide-layout="' . $layout->value . '"'
            . ' style="display:inline-flex;align-items:center;gap:8px;vertical-align:middle">'
            . '<span aria-hidden="true" style="display:inline-grid;'
            . 'grid-template-columns:repeat(' . $columns . ',minmax(0,1fr));'
            . 'grid-auto-rows:' . ($layout->isGrid() ? '6px' : '26px') . ';gap:2px;'
            . 'width:34px;box-sizing:border-box;padding:2px;'
            . 'border:1px solid #c8c8c8;border-radius:4px;background:#fff">'
            . $cells . '</span>'
            . '<span class="m-text-muted" style="font-size:11px;white-space:nowrap">'
            . self::e($layout->label()) . '</span></span>';
    }

    private static function layoutOptions(SlideLayout $current): string
    {
        $options = '';

        foreach (SlideLayout::cases() as $layout) {
            $options .= '<option value="' . $layout->value . '"'
                . ($layout === $current ? ' selected' : '') . '>' . self::e($layout->label()) . '</option>';
        }

        return $options;
    }

    private static function kindOptions(string $current): string
    {
        $options = '<option value="">Empty</option>';

        foreach (SlideSectionKind::cases() as $kind) {
            $options .= '<option value="' . $kind->value . '"'
                . ($current === $kind->value ? ' selected' : '') . '>' . self::e($kind->label()) . '</option>';
        }

        return $options;
    }

    /**
     * The spans a cell may cover, bounded by the layout's remaining rows or
     * columns and by the stored value.
     */
    private static function spanOptions(int $max, int $current): string
    {
        $max = max(1, $max);
        $current = min(max(1, $current), $max);
        $options = '';

        for ($span = 1; $span <= $max; $span++) {
            $options .= '<option value="' . $span . '"'
                . ($span === $current ? ' selected' : '') . '>' . $span . '</option>';
        }

        return $options;
    }

    public static function language(string $locale): string
    {
        return ContentLocaleServices::mapper()->languageCode($locale);
    }

    private static function statusOptions(string $current): string
    {
        $options = '';

        foreach (DeckStatus::cases() as $case) {
            $options .= '<option value="' . $case->value . '"' . ($current === $case->value ? ' selected' : '') . '>' . self::e($case->label()) . '</option>';
        }

        return $options;
    }

    private static function transitionOptions(string $current): string
    {
        $options = '';

        foreach (DeckTransition::cases() as $case) {
            $options .= '<option value="' . $case->value . '"' . ($current === $case->value ? ' selected' : '') . '>' . self::e($case->label()) . '</option>';
        }

        return $options;
    }

    private static function number(string $name, string $label, string $value, string $hint): string
    {
        return '<label class="m-field"><span class="m-field-label">' . self::e($label) . '</span>'
            . '<input class="m-input" type="number" min="0" max="30" step="1" id="' . self::e($name) . '"'
            . ' name="' . self::e($name) . '" value="' . self::e($value) . '">'
            . '<span class="m-hint">' . self::e($hint) . '</span></label>';
    }

    /**
     * A cell's background, as the text the POST carries and a picker beside it.
     *
     * The text field stays the submitted control, so a page whose script did
     * not run keeps the whole feature and the picker is only an enhancement.
     * The picker copies into that field and has no name of its own, so the
     * same colour cannot arrive twice under two spellings.
     */
    private static function backgroundField(string $prefix, string $value): string
    {
        $name = self::e($prefix . '[background]');
        $picked = '' === $value ? '#ffffff' : self::e($value);

        return '<div class="m-field"><label class="m-field-label" for="' . $name . '">Background</label>'
            . '<span style="display:flex;gap:8px;align-items:center">'
            . '<input class="m-input" type="text" id="' . $name . '" name="' . $name . '"'
            . ' value="' . self::e($value) . '" placeholder="#rrggbb or empty">'
            . '<input type="color" value="' . $picked . '" data-background-picker="' . $name . '"'
            . ' aria-label="Pick the cell background"'
            . ' style="width:44px;height:36px;padding:2px;border:1px solid #c8c8c8;'
            . 'border-radius:6px;background:#fff;cursor:pointer;flex:none">'
            . '</span></div>';
    }

    private static function field(string $name, string $label, string $value, string $placeholder = ''): string
    {
        return '<label class="m-field"><span class="m-field-label">' . self::e($label) . '</span>'
            . '<input class="m-input" type="text" id="' . self::e($name) . '" name="' . self::e($name) . '"'
            . ' value="' . self::e($value) . '"'
            . ('' === $placeholder ? '' : ' placeholder="' . self::e($placeholder) . '"')
            . '></label>';
    }

    private static function checkbox(string $name, string $label, bool $checked): string
    {
        return '<div class="m-check">'
            . '<input type="hidden" name="' . self::e($name) . '" value="0">'
            . '<input type="checkbox" id="' . self::e($name) . '" name="' . self::e($name) . '" value="1"'
            . ($checked ? ' checked' : '') . '>'
            . '<label for="' . self::e($name) . '">' . self::e($label) . '</label></div>';
    }

    private static function select(string $name, string $label, string $options): string
    {
        return '<label class="m-field"><span class="m-field-label">' . self::e($label) . '</span>'
            . '<select class="m-input" id="' . self::e($name) . '" name="' . self::e($name) . '">'
            . $options . '</select></label>';
    }

    private static function textarea(string $name, string $label, string $value): string
    {
        return '<label class="m-field"><span class="m-field-label">' . self::e($label) . '</span>'
            . '<textarea class="m-input" id="' . self::e($name) . '" name="' . self::e($name) . '" rows="6">'
            . self::e($value) . '</textarea></label>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
