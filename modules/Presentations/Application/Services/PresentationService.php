<?php

declare(strict_types = 1);

namespace Modules\Presentations\Application\Services;

use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Presentations\Domain\SlideLayout;
use Modules\Presentations\Domain\SlideSectionBackground;
use Modules\Presentations\Domain\SlideSectionKind;
use Modules\Presentations\Infrastructure\Persistence\PresentationsSchema;

/**
 * PresentationService — decks and slides, one row and one ordered list.
 *
 * A deck is a row per locale and slug; its slides are rows with a position.
 * The service is the only writer, so the deck renderer, the hero band and the
 * browser all read the same order. Slides are Markdown (the renderer asks the
 * Markdown module) and media is a validated local `/storage/uploads/…` path or
 * an absolute `https://` URL.
 *
 * @phpstan-type Presentation array{id: int, locale: string, slug: string, title: string, eyebrow: string, summary: string, cta_label: string, hero_media: string, is_hero: bool, mono_motion: bool, split: bool, transition: string, autoplay: int, status: string, slide_count: int}
 * @phpstan-type Slide array{id: int, presentation_id: int, position: int, eyebrow: string, title: string, body: string, media: string, media_alt: string, tone: string, notes: string, layout: string}
 * @phpstan-type Section array{id: int, slide_id: int, grid_row: int, grid_column: int, row_span: int, column_span: int, kind: string, body: string, media: string, media_alt: string, background: string, background_image: string}
 * @phpstan-type SectionInput array{grid_row: int, grid_column: int, row_span: int, column_span: int, kind: string, body: string, media: string, media_alt: string, background: string, background_image: string}
 * @phpstan-type DeckInput array{locale: string, slug: string, title: string, eyebrow: string, summary: string, cta_label: string, hero_media: string, status: string, mono_motion?: string, split?: string, transition?: string, autoplay?: string}
 * @phpstan-type SlideWrite array{eyebrow: string, title: string, body: string, media: string, media_alt: string, tone: string, notes: string, layout?: string, sections?: list<SectionInput>}
 */
final class PresentationService
{
    private \PDO $pdo;

    public function __construct(?\PDO $pdo = null)
    {
        $this->pdo = $pdo ?? DatabaseConnectionManager::instance()->connection('presentations');
        PresentationsSchema::install($this->pdo);
    }

    /**
     * @return list<Presentation>
     */
    public function published(string $locale): array
    {
        $statement = $this->pdo->prepare(
            'SELECT p.*, (SELECT COUNT(*) FROM presentation_slides AS s WHERE s.presentation_id = p.id) AS slide_count
             FROM presentations AS p
             WHERE p.locale = :locale AND p.status = :status
             ORDER BY p.updated_at DESC, p.id DESC',
        );

        $statement->execute([':locale' => $locale, ':status' => 'published']);

        return self::presentations($statement);
    }

    /**
     * Every deck, or only the decks of one locale.
     *
     * The unfiltered listing is its own statement rather than a
     * `:locale IS NULL OR p.locale = :locale` predicate, because PostgreSQL
     * cannot type a parameter that is only ever compared with NULL: measured
     * as `SQLSTATE[42P08] could not determine data type of parameter $1`
     * (SQLite accepts it). The branch that leaves the predicate out is also
     * the cheaper query, since it needs no parameter at all.
     *
     * @return list<Presentation>
     */
    public function all(?string $locale = null): array
    {
        $select = 'SELECT p.*, (SELECT COUNT(*) FROM presentation_slides AS s WHERE s.presentation_id = p.id) AS slide_count
                    FROM presentations AS p';
        $order = ' ORDER BY p.locale, p.updated_at DESC, p.id DESC';

        if (null === $locale) {
            $statement = $this->pdo->prepare($select . $order);
            $statement->execute();
        } else {
            $statement = $this->pdo->prepare($select . ' WHERE p.locale = :locale' . $order);
            $statement->execute([':locale' => $locale]);
        }

        return self::presentations($statement);
    }

    /**
     * @return Presentation|null
     */
    public function find(int $id): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT p.*, (SELECT COUNT(*) FROM presentation_slides AS s WHERE s.presentation_id = p.id) AS slide_count
             FROM presentations AS p WHERE p.id = :id',
        );

        $statement->execute([':id' => $id]);

        return self::first($statement);
    }

    /**
     * @return Presentation|null
     */
    public function findBySlug(string $slug, string $locale, bool $publishedOnly = true): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT p.*, (SELECT COUNT(*) FROM presentation_slides AS s WHERE s.presentation_id = p.id) AS slide_count
             FROM presentations AS p
             WHERE p.slug = :slug AND p.locale = :locale
             ORDER BY CASE WHEN p.status = :published THEN 0 ELSE 1 END, p.id DESC
             LIMIT 1',
        );

        $statement->execute([':slug' => $slug, ':locale' => $locale, ':published' => 'published']);

        $row = self::first($statement);

        if (null === $row) {
            return null;
        }

        if ($publishedOnly && 'published' !== $row['status']) {
            return null;
        }

        return $row;
    }

    /**
     * The landing's hero: the one published deck flagged in this locale, with
     * its first slide. Null means the site's own hero renders.
     *
     * @return array{presentation: Presentation, slide: Slide}|null
     */
    public function hero(string $locale): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT p.*, (SELECT COUNT(*) FROM presentation_slides AS s WHERE s.presentation_id = p.id) AS slide_count
             FROM presentations AS p
             WHERE p.locale = :locale AND p.status = :status AND p.is_hero = 1
             ORDER BY p.id DESC LIMIT 1',
        );

        $statement->execute([':locale' => $locale, ':status' => 'published']);

        $row = self::first($statement);

        if (null === $row) {
            return null;
        }

        $slide = $this->firstSlide($row['id']);

        if (null === $slide) {
            return null;
        }

        return ['presentation' => $row, 'slide' => $slide];
    }

    /**
     * @return list<Slide>
     */
    public function slides(int $presentationId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM presentation_slides WHERE presentation_id = :id ORDER BY position, id',
        );

        $statement->execute([':id' => $presentationId]);

        $slides = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $slides[] = self::slideRow($row);
            }
        }

        return $slides;
    }

    /**
     * The sections of one cell list, in reading order.
     *
     * @return list<Section>
     */
    public function sections(int $slideId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM presentation_slide_sections WHERE slide_id = :id ORDER BY grid_row, grid_column',
        );

        $statement->execute([':id' => $slideId]);

        $sections = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $sections[] = self::sectionRow($row);
            }
        }

        return $sections;
    }

    /**
     * Every section of a deck, keyed by slide id, in one statement.
     *
     * The deck page renders every slide, so the alternative is one query per
     * slide or a renderer that owns a database. The map is the whole deck and
     * a slide without a grid is simply absent from it.
     *
     * @return array<int, list<Section>>
     */
    public function sectionsOf(int $presentationId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT s.* FROM presentation_slide_sections AS s
             INNER JOIN presentation_slides AS p ON p.id = s.slide_id
             WHERE p.presentation_id = :id
             ORDER BY s.slide_id, s.grid_row, s.grid_column',
        );

        $statement->execute([':id' => $presentationId]);

        $map = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }

            $section = self::sectionRow($row);
            $map[$section['slide_id']][] = $section;
        }

        return $map;
    }

    /**
     * The deck in the shape the codec takes: its row, its slides in order and
     * each slide's cells.
     *
     * The export command and the panel's download both hand a deck to
     * `DeckMarkdown::write()`, and this is the one place that assembles it, so
     * a field added to the format is added here rather than in two callers.
     *
     * @param Presentation $deck
     *
     * @return array<string, mixed>
     */
    public function portable(array $deck): array
    {
        $id = (int) $deck['id'];
        $sections = $this->sectionsOf($id);
        $slides = [];

        foreach ($this->slides($id) as $slide) {
            $slide['sections'] = $sections[$slide['id']] ?? [];
            $slides[] = $slide;
        }

        return $deck + ['slides' => $slides];
    }

    /**
     * @return Slide|null
     */
    public function firstSlide(int $presentationId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM presentation_slides WHERE presentation_id = :id ORDER BY position, id LIMIT 1',
        );

        $statement->execute([':id' => $presentationId]);

        $row = $statement->fetch();

        if (!is_array($row)) {
            return null;
        }

        /** @var array<string, mixed> $row */
        return self::slideRow($row);
    }

    /**
     * @return Slide|null
     */
    public function findSlide(int $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM presentation_slides WHERE id = :id');
        $statement->execute([':id' => $id]);

        $row = $statement->fetch();

        if (!is_array($row)) {
            return null;
        }

        /** @var array<string, mixed> $row */
        return self::slideRow($row);
    }

    public function localeOf(int $id): ?string
    {
        $statement = $this->pdo->prepare('SELECT locale FROM presentations WHERE id = :id');
        $statement->execute([':id' => $id]);

        $locale = $statement->fetchColumn();

        return is_string($locale) ? $locale : null;
    }

    public function existsSlug(string $slug, string $locale, ?int $exceptId = null): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM presentations WHERE slug = :slug AND locale = :locale AND id <> :except',
        );

        $statement->execute([':slug' => $slug, ':locale' => $locale, ':except' => $exceptId ?? 0]);

        return false !== $statement->fetchColumn();
    }

    /**
     * @param DeckInput $data
     */
    public function create(array $data): int
    {
        return $this->insertDeck($data);
    }

    /**
     * @param DeckInput $data
     */
    public function update(int $id, array $data): void
    {
        $this->updateDeck($id, $data);
    }

    /**
     * Write a deck, its slides and their sections as one transaction.
     *
     * The port cannot compose the existing writers: `create()` and `update()`
     * do not move slides, `addSlide()` appends, and `replaceSections()` opens
     * its own transaction, which PDO cannot nest. A null `$id` creates a deck;
     * an id replaces that deck's row and every slide under it, in the order
     * given. A failure anywhere rolls the whole write back, so a refused file
     * leaves the previous deck and its slides as they were.
     *
     * `is_hero` is not written here: `setHero()` owns the locale's one hero and
     * its own transaction, because the flag is cleared for the whole locale
     * rather than for this row.
     *
     * @param DeckInput        $deck
     * @param list<SlideWrite> $slides
     */
    public function writeDeck(?int $id, array $deck, array $slides): int
    {
        $this->pdo->beginTransaction();

        try {
            if (null === $id) {
                $id = $this->insertDeck($deck);
            } else {
                $this->updateDeck($id, $deck);
                $this->pdo->prepare(
                    'DELETE FROM presentation_slide_sections WHERE slide_id IN (SELECT id FROM presentation_slides WHERE presentation_id = :id)',
                )->execute([':id' => $id]);
                $this->pdo->prepare('DELETE FROM presentation_slides WHERE presentation_id = :id')
                    ->execute([':id' => $id]);
            }

            foreach (array_values($slides) as $index => $slide) {
                $slideId = $this->insertSlide($id, $index + 1, $slide);

                foreach ($slide['sections'] ?? [] as $section) {
                    $this->insertSection($slideId, $section);
                }
            }

            $this->touch($id);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }

        return $id;
    }

    /**
     * Delete a deck and its slides inside one transaction.
     */
    public function delete(int $id): void
    {
        $this->pdo->beginTransaction();

        try {
            $this->pdo->prepare('DELETE FROM presentation_slides WHERE presentation_id = :id')
                ->execute([':id' => $id]);
            $this->pdo->prepare('DELETE FROM presentations WHERE id = :id')
                ->execute([':id' => $id]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }
    }

    /**
     * Flag a deck as the locale's landing hero.
     *
     * Clearing the previous hero and setting this one is one transaction, so the
     * locale never holds zero heroes or two: the partial unique index is the
     * backstop and the transaction is the rule.
     */
    public function setHero(int $id, bool $hero): void
    {
        $locale = $this->localeOf($id);

        if (null === $locale) {
            return;
        }

        $this->pdo->beginTransaction();

        try {
            $this->pdo->prepare('UPDATE presentations SET is_hero = 0 WHERE locale = :locale')
                ->execute([':locale' => $locale]);
            $this->pdo->prepare(
                'UPDATE presentations SET is_hero = :hero, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            )->execute([':hero' => $hero ? 1 : 0, ':id' => $id]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }
    }

    /**
     * @param array{eyebrow: string, title: string, body: string, media: string, media_alt: string, tone: string, notes: string, layout?: string} $data
     */
    public function addSlide(int $presentationId, array $data): int
    {
        $id = $this->insertSlide($presentationId, $this->nextPosition($presentationId), $data);

        $this->touch($presentationId);

        return $id;
    }

    /**
     * @param array{eyebrow: string, title: string, body: string, media: string, media_alt: string, tone: string, notes: string, layout?: string} $data
     */
    public function updateSlide(int $id, array $data): void
    {
        $slide = $this->findSlide($id);

        if (null === $slide) {
            return;
        }

        $statement = $this->pdo->prepare(
            'UPDATE presentation_slides
             SET eyebrow = :eyebrow, title = :title, body = :body, media = :media,
                 media_alt = :media_alt, tone = :tone, notes = :notes, layout = :layout
             WHERE id = :id',
        );

        $statement->execute([
            ':eyebrow' => $data['eyebrow'],
            ':title' => $data['title'],
            ':body' => $data['body'],
            ':media' => $data['media'],
            ':media_alt' => $data['media_alt'],
            ':tone' => $data['tone'],
            ':notes' => $data['notes'],
            ':layout' => $data['layout'] ?? SlideLayout::Auto->value,
            ':id' => $id,
        ]);

        $this->touch($slide['presentation_id']);
    }

    /**
     * Delete a slide and renumber the rest, so the deck never renders a hole.
     *
     * The delete commits before the renumber because PDO has no nested
     * transactions; a crash in between leaves a gap that the next move repairs,
     * and the renderer skips nothing in the meantime (it renders the order it
     * reads, not the numbers).
     */
    public function deleteSlide(int $id): void
    {
        $slide = $this->findSlide($id);

        if (null === $slide) {
            return;
        }

        // The cells go before the slide for the same reason the slides go
        // before a deck: `ON DELETE CASCADE` is a pragma on SQLite and a rule
        // on the other two drivers, so the service is what guarantees it.
        $this->pdo->prepare('DELETE FROM presentation_slide_sections WHERE slide_id = :id')->execute([':id' => $id]);
        $this->pdo->prepare('DELETE FROM presentation_slides WHERE id = :id')->execute([':id' => $id]);

        $this->renumber($slide['presentation_id']);
        $this->touch($slide['presentation_id']);
    }

    /**
     * Move a slide up (-1) or down (1).
     */
    public function moveSlide(int $id, int $delta): void
    {
        $slide = $this->findSlide($id);

        if (null === $slide || 0 === $delta) {
            return;
        }

        $ids = $this->slideIds($slide['presentation_id']);
        $index = array_search($id, $ids, true);

        if (!is_int($index)) {
            return;
        }

        $target = $index + $delta;

        if ($target < 0 || $target >= count($ids)) {
            return;
        }

        $ids[$index] = $ids[$target];
        $ids[$target] = $id;

        $this->renumber($slide['presentation_id'], $ids);
        $this->touch($slide['presentation_id']);
    }

    /**
     * Write a whole slide list in the order the panel posted.
     *
     * The list is checked against the deck's own ids before anything is
     * written: a missing id, a repeated one, a different length or another
     * deck's slide answers `false` and changes nothing. A match is written
     * through `renumber()`, so the unique position rule and the one
     * transaction stay in the method that already owns them.
     *
     * @param list<int> $orderedIds
     */
    public function reorderSlides(int $presentationId, array $orderedIds): bool
    {
        $stored = $this->slideIds($presentationId);
        $posted = $orderedIds;

        sort($posted);
        sort($stored);

        if ($posted !== $stored) {
            return false;
        }

        $this->renumber($presentationId, $orderedIds);
        $this->touch($presentationId);

        return true;
    }

    /**
     * Replace a slide's cells with the list the panel posted.
     *
     * The slide's own layout decides which stored cells the new arrangement
     * still covers, and the count of the ones it does not is returned before
     * the delete, because after it the information is gone. A repeated start
     * cell, a span outside the layout and two rectangles over one cell are
     * refused before any write: the unique key sees only the start coordinate,
     * so a caller's bug would otherwise reach a database exception mid
     * transaction or a renderer that has to choose. A background that is not
     * a `#rrggbb` colour is refused for the same reason: the renderer writes
     * it into a style attribute, so the store holds only a value it can draw.
     *
     * The method does not touch the deck row. `updateSlide()` already owns
     * that timestamp, and a panel save writes both.
     *
     * @param list<SectionInput> $sections
     */
    public function replaceSections(int $slideId, array $sections): int
    {
        $slide = $this->findSlide($slideId);

        if (null === $slide) {
            return 0;
        }

        $layout = SlideLayout::tryFrom($slide['layout']) ?? SlideLayout::Auto;
        $dropped = 0;

        foreach ($this->sections($slideId) as $section) {
            if (!$layout->coversArea(
                $section['grid_row'],
                $section['grid_column'],
                $section['row_span'],
                $section['column_span'],
            )) {
                $dropped++;
            }
        }

        $seen = [];
        $placed = [];
        $normalized = [];

        foreach ($sections as $section) {
            $cell = $section['grid_row'] . ':' . $section['grid_column'];

            if (isset($seen[$cell])) {
                throw new \InvalidArgumentException('A section list names one cell twice: ' . $cell);
            }

            $seen[$cell] = true;

            $rowSpan = (int) ($section['row_span'] ?? 1);
            $columnSpan = (int) ($section['column_span'] ?? 1);

            if ($rowSpan < 1 || $columnSpan < 1) {
                throw new \InvalidArgumentException('A section covers at least one row and one column.');
            }

            if ($layout->isGrid() && !$layout->coversArea(
                $section['grid_row'],
                $section['grid_column'],
                $rowSpan,
                $columnSpan,
            )) {
                throw new \InvalidArgumentException(sprintf(
                    'A section at row %d, column %d spans past the %s layout.',
                    $section['grid_row'],
                    $section['grid_column'],
                    $layout->value,
                ));
            }

            $background = SlideSectionBackground::normalize((string) ($section['background'] ?? ''));

            if (null === $background) {
                throw new \InvalidArgumentException('A section background is a #rrggbb colour or empty.');
            }

            // The image path is stored as posted. `DeckRenderer::mediaPath()`
            // owns what can be drawn, and it drops a local file that is gone
            // with the section's log line, so the store is not a second judge.
            $backgroundImage = trim((string) ($section['background_image'] ?? ''));

            foreach ($placed as $other) {
                if ($section['grid_row'] < $other['row'] + $other['row_span']
                    && $section['grid_row'] + $rowSpan > $other['row']
                    && $section['grid_column'] < $other['column'] + $other['column_span']
                    && $section['grid_column'] + $columnSpan > $other['column']
                ) {
                    throw new \InvalidArgumentException(sprintf(
                        'Two sections cover row %d, column %d.',
                        max($section['grid_row'], $other['row']),
                        max($section['grid_column'], $other['column']),
                    ));
                }
            }

            $placed[] = [
                'row' => $section['grid_row'],
                'column' => $section['grid_column'],
                'row_span' => $rowSpan,
                'column_span' => $columnSpan,
            ];
            $normalized[] = [
                'grid_row' => $section['grid_row'],
                'grid_column' => $section['grid_column'],
                'row_span' => $rowSpan,
                'column_span' => $columnSpan,
                'kind' => $section['kind'],
                'body' => $section['body'],
                'media' => $section['media'],
                'media_alt' => $section['media_alt'],
                'background' => $background,
                'background_image' => $backgroundImage,
            ];
        }

        $this->pdo->beginTransaction();

        try {
            $this->pdo->prepare('DELETE FROM presentation_slide_sections WHERE slide_id = :id')
                ->execute([':id' => $slideId]);

            foreach ($normalized as $section) {
                $this->insertSection($slideId, $section);
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }

        return $dropped;
    }

    /**
     * @param DeckInput $deck
     */
    private function insertDeck(array $deck): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO presentations (locale, slug, title, eyebrow, summary, cta_label, hero_media, mono_motion, split, transition, autoplay, status)
             VALUES (:locale, :slug, :title, :eyebrow, :summary, :cta_label, :hero_media, :mono_motion, :split, :transition, :autoplay, :status)',
        );

        $statement->execute([
            ':locale' => $deck['locale'],
            ':slug' => $deck['slug'],
            ':title' => $deck['title'],
            ':eyebrow' => $deck['eyebrow'],
            ':summary' => $deck['summary'],
            ':cta_label' => $deck['cta_label'],
            ':hero_media' => $deck['hero_media'],
            ':mono_motion' => '1' === ($deck['mono_motion'] ?? '0') ? 1 : 0,
            ':split' => '0' === ($deck['split'] ?? '1') ? 0 : 1,
            ':transition' => $deck['transition'] ?? 'none',
            ':autoplay' => (int) ($deck['autoplay'] ?? 0),
            ':status' => $deck['status'],
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param DeckInput $deck
     */
    private function updateDeck(int $id, array $deck): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE presentations
             SET locale = :locale, slug = :slug, title = :title, eyebrow = :eyebrow, summary = :summary,
                 cta_label = :cta_label, hero_media = :hero_media, mono_motion = :mono_motion,
                 split = :split, transition = :transition, autoplay = :autoplay,
                 status = :status, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id',
        );

        $statement->execute([
            ':locale' => $deck['locale'],
            ':slug' => $deck['slug'],
            ':title' => $deck['title'],
            ':eyebrow' => $deck['eyebrow'],
            ':summary' => $deck['summary'],
            ':cta_label' => $deck['cta_label'],
            ':hero_media' => $deck['hero_media'],
            ':mono_motion' => '1' === ($deck['mono_motion'] ?? '0') ? 1 : 0,
            ':split' => '0' === ($deck['split'] ?? '1') ? 0 : 1,
            ':transition' => $deck['transition'] ?? 'none',
            ':autoplay' => (int) ($deck['autoplay'] ?? 0),
            ':status' => $deck['status'],
            ':id' => $id,
        ]);
    }

    /**
     * @param SlideWrite $slide
     */
    private function insertSlide(int $presentationId, int $position, array $slide): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO presentation_slides
             (presentation_id, position, eyebrow, title, body, media, media_alt, tone, notes, layout)
             VALUES (:presentation_id, :position, :eyebrow, :title, :body, :media, :media_alt, :tone, :notes, :layout)',
        );

        $statement->execute([
            ':presentation_id' => $presentationId,
            ':position' => $position,
            ':eyebrow' => $slide['eyebrow'],
            ':title' => $slide['title'],
            ':body' => $slide['body'],
            ':media' => $slide['media'],
            ':media_alt' => $slide['media_alt'],
            ':tone' => $slide['tone'],
            ':notes' => $slide['notes'],
            ':layout' => $slide['layout'] ?? SlideLayout::Auto->value,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param SectionInput $section
     */
    private function insertSection(int $slideId, array $section): void
    {
        $this->pdo->prepare(
            'INSERT INTO presentation_slide_sections
             (slide_id, grid_row, grid_column, row_span, column_span, kind, body, media, media_alt, background, background_image)
             VALUES (:slide_id, :grid_row, :grid_column, :row_span, :column_span, :kind, :body, :media, :media_alt, :background, :background_image)',
        )->execute([
            ':slide_id' => $slideId,
            ':grid_row' => $section['grid_row'],
            ':grid_column' => $section['grid_column'],
            ':row_span' => $section['row_span'],
            ':column_span' => $section['column_span'],
            ':kind' => $section['kind'],
            ':body' => $section['body'],
            ':media' => $section['media'],
            ':media_alt' => $section['media_alt'],
            ':background' => $section['background'],
            ':background_image' => $section['background_image'],
        ]);
    }

    private function nextPosition(int $presentationId): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COALESCE(MAX(position), 0) + 1 FROM presentation_slides WHERE presentation_id = :id',
        );

        $statement->execute([':id' => $presentationId]);

        return (int) $statement->fetchColumn();
    }

    /**
     * @param list<int>|null $orderedIds
     */
    private function renumber(int $presentationId, ?array $orderedIds = null): void
    {
        $ids = $orderedIds ?? $this->slideIds($presentationId);

        $this->pdo->beginTransaction();

        try {
            // Move every row out of the unique range first, or two updates
            // would collide on (presentation_id, position) mid-flight.
            $this->pdo->prepare(
                'UPDATE presentation_slides SET position = position + 100000 WHERE presentation_id = :id',
            )->execute([':id' => $presentationId]);

            $update = $this->pdo->prepare('UPDATE presentation_slides SET position = :position WHERE id = :id');

            foreach ($ids as $index => $slideId) {
                $update->execute([':position' => $index + 1, ':id' => $slideId]);
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }
    }

    /**
     * @return list<int>
     */
    private function slideIds(int $presentationId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id FROM presentation_slides WHERE presentation_id = :id ORDER BY position, id',
        );

        $statement->execute([':id' => $presentationId]);

        return array_map(
            static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
            $statement->fetchAll(\PDO::FETCH_COLUMN),
        );
    }

    private function touch(int $presentationId): void
    {
        $this->pdo->prepare('UPDATE presentations SET updated_at = CURRENT_TIMESTAMP WHERE id = :id')
            ->execute([':id' => $presentationId]);
    }

    /**
     * @return list<Presentation>
     */
    private static function presentations(\PDOStatement $statement): array
    {
        $rows = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[] = self::presentationRow($row);
            }
        }

        return $rows;
    }

    /**
     * @return Presentation|null
     */
    private static function first(\PDOStatement $statement): ?array
    {
        $row = $statement->fetch();

        if (!is_array($row)) {
            return null;
        }

        return self::presentationRow($row);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return Presentation
     */
    private static function presentationRow(array $row): array
    {
        return [
            'id' => (int) ($row['id'] ?? 0),
            'locale' => (string) ($row['locale'] ?? ''),
            'slug' => (string) ($row['slug'] ?? ''),
            'title' => (string) ($row['title'] ?? ''),
            'eyebrow' => (string) ($row['eyebrow'] ?? ''),
            'summary' => (string) ($row['summary'] ?? ''),
            'cta_label' => (string) ($row['cta_label'] ?? ''),
            'hero_media' => (string) ($row['hero_media'] ?? ''),
            'is_hero' => 1 === (int) ($row['is_hero'] ?? 0),
            'mono_motion' => 1 === (int) ($row['mono_motion'] ?? 0),
            'split' => 1 === (int) ($row['split'] ?? 1),
            'transition' => (string) ($row['transition'] ?? 'none'),
            'autoplay' => (int) ($row['autoplay'] ?? 0),
            'status' => (string) ($row['status'] ?? 'draft'),
            'slide_count' => (int) ($row['slide_count'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return Slide
     */
    private static function slideRow(array $row): array
    {
        return [
            'id' => (int) ($row['id'] ?? 0),
            'presentation_id' => (int) ($row['presentation_id'] ?? 0),
            'position' => (int) ($row['position'] ?? 0),
            'eyebrow' => (string) ($row['eyebrow'] ?? ''),
            'title' => (string) ($row['title'] ?? ''),
            'body' => (string) ($row['body'] ?? ''),
            'media' => (string) ($row['media'] ?? ''),
            'media_alt' => (string) ($row['media_alt'] ?? ''),
            'tone' => (string) ($row['tone'] ?? 'dark'),
            'notes' => (string) ($row['notes'] ?? ''),
            'layout' => (string) ($row['layout'] ?? SlideLayout::Auto->value),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return Section
     */
    private static function sectionRow(array $row): array
    {
        return [
            'id' => (int) ($row['id'] ?? 0),
            'slide_id' => (int) ($row['slide_id'] ?? 0),
            'grid_row' => (int) ($row['grid_row'] ?? 0),
            'grid_column' => (int) ($row['grid_column'] ?? 0),
            'row_span' => max(1, (int) ($row['row_span'] ?? 1)),
            'column_span' => max(1, (int) ($row['column_span'] ?? 1)),
            'kind' => (string) ($row['kind'] ?? SlideSectionKind::Text->value),
            'body' => (string) ($row['body'] ?? ''),
            'media' => (string) ($row['media'] ?? ''),
            'media_alt' => (string) ($row['media_alt'] ?? ''),
            'background' => (string) ($row['background'] ?? ''),
            'background_image' => (string) ($row['background_image'] ?? ''),
        ];
    }
}
