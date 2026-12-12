<?php

declare(strict_types = 1);

namespace Modules\Presentations\Tests;

use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Core\Interfaces\HTTP\Kernel;
use Modules\Core\Interfaces\HTTP\Router;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Presentations\Application\Services\PresentationService;
use Modules\Presentations\Domain\SlideLayout;
use Modules\Presentations\Domain\SlideSectionKind;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SqliteDatabase;

/**
 * PresentationGridTest — a slide's cells, in the store, the deck and the sheet.
 *
 * The grid is three facts that have to agree: a layout's track counts, a
 * section's coordinates, and the markup the deck renders. The tests below pin
 * each of them, and the empty grid, because the fallback is what keeps a
 * layout from blanking a slide.
 *
 * `DB_PRESENTATIONS` points at a throwaway file: the rows the grid tests
 * write are theirs, and deleting them still moves the install's id counters.
 */
final class PresentationGridTest extends TestCase
{
    use SqliteDatabase;

    /** @var list<int> */
    private array $ids = [];

    private ?string $database = null;

    protected function setUp(): void
    {
        if (!class_exists(PresentationService::class)) {
            $this->markTestSkipped('Presentations is not installed — the grid lives in this module.');
        }

        $this->pinSqliteDatabase();

        $file = tempnam(sys_get_temp_dir(), 'pr-grid-');

        self::assertIsString($file, 'the grid needs a presentations database of its own.');

        $this->database = $file;
        putenv('DB_PRESENTATIONS=' . $file);
        DatabaseConnectionManager::resetInstance();
    }

    protected function tearDown(): void
    {
        if (class_exists(PresentationService::class)) {
            $service = new PresentationService();

            foreach ($this->ids as $id) {
                $service->delete($id);
            }
        }

        $this->ids = [];

        putenv('DB_PRESENTATIONS');
        DatabaseConnectionManager::resetInstance();

        if (null !== $this->database && is_file($this->database)) {
            unlink($this->database);
        }

        $this->database = null;

        $this->restoreDatabaseEnvironment();
    }

    #[Test]
    public function theLayoutsAndKindsAreTheClosedSets(): void
    {
        self::assertSame(
            ['auto', '2x1', '1x2', '2x2', '3x3', '4x4'],
            array_map(static fn (SlideLayout $layout): string => $layout->value, SlideLayout::cases()),
        );
        self::assertFalse(SlideLayout::Auto->isGrid(), 'Auto is the slide it always was.');
        self::assertSame(0, SlideLayout::Auto->columns());
        self::assertSame(0, SlideLayout::Auto->rows());
        self::assertTrue(SlideLayout::Grid2x2->coversArea(1, 1, 2, 2), 'A 2 x 2 covers its whole grid.');
        self::assertTrue(SlideLayout::Grid2x2->coversArea(1, 2, 2, 1), 'A span may fill the last column.');
        self::assertFalse(SlideLayout::Grid2x2->coversArea(1, 2, 1, 2), 'A span cannot leave the last column.');
        self::assertFalse(SlideLayout::Grid2x2->coversArea(2, 1, 2, 1), 'A span cannot leave the last row.');
        self::assertFalse(SlideLayout::Grid2x2->coversArea(1, 1, 0, 1), 'A span is at least one cell.');
        self::assertFalse(SlideLayout::Auto->coversArea(1, 1, 1, 1), 'Auto has no grid to cover.');

        foreach (SlideLayout::cases() as $layout) {
            if (!$layout->isGrid()) {
                continue;
            }

            self::assertGreaterThan(0, $layout->columns());
            self::assertGreaterThan(0, $layout->rows());
            self::assertTrue($layout->covers(1, 1), $layout->value . ' covers its first cell.');
            self::assertFalse($layout->covers(0, 1), $layout->value . ' has no row zero.');
            self::assertFalse($layout->covers(1, 0), $layout->value . ' has no column zero.');
            self::assertFalse($layout->covers($layout->rows() + 1, 1), $layout->value . ' stops at its last row.');
            self::assertFalse($layout->covers(1, $layout->columns() + 1), $layout->value . ' stops at its last column.');
        }

        self::assertSame(
            ['heading', 'text', 'quote', 'media'],
            array_map(static fn (SlideSectionKind $kind): string => $kind->value, SlideSectionKind::cases()),
        );
    }

    #[Test]
    public function theSectionsAreWrittenForTheCellsTheyName(): void
    {
        [$id] = $this->deck();
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);

        $dropped = $service->replaceSections($slideId, [
            $this->cell(2, 1, SlideSectionKind::Media, media: 'https://example.test/a.jpg', mediaAlt: 'A hall'),
            $this->cell(1, 1, SlideSectionKind::Heading, body: 'Three claims'),
            $this->cell(1, 2, SlideSectionKind::Text, body: 'One *sentence*.'),
        ]);

        self::assertSame(0, $dropped, 'An empty grid has nothing to drop.');

        $stored = $service->sections($slideId);

        self::assertSame(
            [[1, 1], [1, 2], [2, 1]],
            array_map(static fn (array $section): array => [$section['grid_row'], $section['grid_column']], $stored),
            'The cells are read row major.',
        );
        self::assertSame('heading', $stored[0]['kind']);
        self::assertSame('A hall', $stored[2]['media_alt']);
        self::assertSame(SlideLayout::Grid2x2->value, $service->findSlide($slideId)['layout']);
    }

    #[Test]
    public function aSectionsCellIsWrittenOnceAndReplaced(): void
    {
        [$id] = $this->deck();
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];
        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);

        $service->replaceSections($slideId, [
            $this->cell(1, 1, SlideSectionKind::Heading, body: 'First'),
            $this->cell(2, 2, SlideSectionKind::Quote, body: 'A line.'),
        ]);
        $service->replaceSections($slideId, [
            $this->cell(1, 1, SlideSectionKind::Text, body: 'Second'),
        ]);

        $stored = $service->sections($slideId);

        self::assertCount(1, $stored, 'The second save replaces the whole list.');
        self::assertSame('Second', $stored[0]['body']);
        self::assertSame('text', $stored[0]['kind']);
    }

    #[Test]
    public function aSectionOutsideTheNewLayoutIsDroppedAndCounted(): void
    {
        [$id] = $this->deck();
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $this->setLayout($service, $slideId, SlideLayout::Grid3x3);
        $service->replaceSections($slideId, [
            $this->cell(1, 1, SlideSectionKind::Heading, body: 'Kept'),
            $this->cell(3, 3, SlideSectionKind::Text, body: 'Outside the smaller grid'),
        ]);

        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);

        $dropped = $service->replaceSections($slideId, [
            $this->cell(1, 1, SlideSectionKind::Heading, body: 'Kept'),
        ]);

        self::assertSame(1, $dropped, 'The 3,3 cell is the one the 2 x 2 no longer covers.');
        self::assertSame(
            [[1, 1]],
            array_map(static fn (array $section): array => [$section['grid_row'], $section['grid_column']], $service->sections($slideId)),
        );
    }

    #[Test]
    public function deletingASlideTakesItsCells(): void
    {
        [$id] = $this->deck();
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);
        $service->replaceSections($slideId, [
            $this->cell(1, 1, SlideSectionKind::Text, body: 'Gone with the slide'),
        ]);

        $service->deleteSlide($slideId);

        $statement = DatabaseConnectionManager::instance()->connection('presentations')->prepare(
            'SELECT COUNT(*) FROM presentation_slide_sections WHERE slide_id = :id',
        );
        $statement->execute([':id' => $slideId]);

        self::assertSame(0, (int) $statement->fetchColumn(), 'A deleted slide leaves no cell behind.');
    }

    #[Test]
    public function theDeckRendersTheGridAndItsCells(): void
    {
        [$id, $slug] = $this->deck();
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);
        $service->replaceSections($slideId, [
            $this->cell(1, 1, SlideSectionKind::Heading, body: 'Three claims'),
            $this->cell(2, 1, SlideSectionKind::Media, media: 'https://example.test/a.jpg', mediaAlt: 'A hall'),
        ]);

        $html = $this->html('/prezentacie/' . $slug);

        self::assertStringContainsString('pr-slide--grid', $html, 'A grid slide names its arrangement.');
        self::assertStringContainsString('pr-grid--2x2', $html, 'The layout sets the tracks.');
        self::assertStringContainsString(
            'class="pr-slide__section pr-section--heading pr-cell-r1 pr-cell-c1"',
            $html,
            'A section sits in the cell it names.',
        );
        self::assertStringContainsString(
            'class="pr-slide__section pr-section--media pr-cell-r2 pr-cell-c1"',
            $html,
        );
        self::assertStringContainsString('alt="A hall"', $html, 'A media cell carries its alternative text.');
        self::assertSame(2, substr_count($html, 'data-section '), 'Only the filled cells are emitted.');
        self::assertStringNotContainsString('pr-section--fallback', $html, 'A grid with sections has no fallback cell.');
    }

    #[Test]
    public function aSectionMayCarryABackgroundImage(): void
    {
        [$id, $slug] = $this->deck();
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);
        $service->replaceSections($slideId, [
            $this->cell(1, 1, SlideSectionKind::Heading, body: 'Over a photo', backgroundImage: 'https://example.test/a.jpg'),
            $this->cell(1, 2, SlideSectionKind::Text, body: 'A file that is gone', backgroundImage: '/storage/uploads/missing.jpg'),
        ]);

        $stored = $service->sections($slideId);

        self::assertSame('https://example.test/a.jpg', $stored[0]['background_image']);

        $html = $this->html('/prezentacie/' . $slug);

        self::assertStringContainsString(
            'style="background-image:url(&quot;https://example.test/a.jpg&quot;);background-size:cover;background-position:center"',
            $html,
            'The cell wears the picture it stores.',
        );
        self::assertStringContainsString('pr-slide__section--image', $html);
        self::assertStringContainsString('pr-section--ink-light', $html, 'A picture alone keeps the sheet ink.');
        self::assertSame(1, substr_count($html, 'background-image:'), 'A file that is not there draws no picture.');
    }

    #[Test]
    public function aSectionMayCarryABackgroundColour(): void
    {
        [$id, $slug] = $this->deck();
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);
        $service->replaceSections($slideId, [
            $this->cell(1, 1, SlideSectionKind::Heading, body: 'Pastel', background: '#F4D03F'),
            $this->cell(1, 2, SlideSectionKind::Text, body: 'Night', background: '#101218'),
        ]);

        $stored = $service->sections($slideId);

        self::assertSame('#f4d03f', $stored[0]['background'], 'A colour is stored lower case.');
        self::assertSame('#101218', $stored[1]['background']);

        $html = $this->html('/prezentacie/' . $slug);

        self::assertStringContainsString('style="background-color:#f4d03f"', $html, 'The cell wears the colour it stores.');
        self::assertStringContainsString('pr-section--ink-dark', $html, 'A light cell prints dark ink.');
        self::assertStringContainsString('pr-section--ink-light', $html, 'A dark cell keeps the sheet ink.');
    }

    #[Test]
    public function aBackgroundThatIsNotAColourIsRefused(): void
    {
        [$id] = $this->deck();
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];
        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);

        try {
            $service->replaceSections($slideId, [
                $this->cell(1, 1, SlideSectionKind::Text, body: 'Red', background: 'red'),
            ]);
            self::fail('A background that is not #rrggbb has to be refused.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('#rrggbb', $exception->getMessage());
        }

        self::assertSame([], $service->sections($slideId), 'A refused list writes nothing.');
    }

    #[Test]
    public function aSectionMayCoverSeveralCells(): void
    {
        [$id, $slug] = $this->deck();
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);
        $service->replaceSections($slideId, [
            $this->cell(1, 1, SlideSectionKind::Heading, body: 'Across both columns', columnSpan: 2),
            $this->cell(2, 1, SlideSectionKind::Quote, body: 'Under it'),
        ]);

        $stored = $service->sections($slideId);

        self::assertSame(1, $stored[0]['row_span']);
        self::assertSame(2, $stored[0]['column_span']);
        self::assertSame(1, $stored[1]['column_span'], 'A section that does not span keeps one cell.');

        $html = $this->html('/prezentacie/' . $slug);

        self::assertStringContainsString(
            'class="pr-slide__section pr-section--heading pr-cell-r1 pr-cell-c1 pr-span-c2"',
            $html,
            'The heading starts in 1,1 and ends after the second column.',
        );
        self::assertSame(2, substr_count($html, 'data-section '), 'A span is one element, not one per cell.');
    }

    #[Test]
    public function aSpanPastTheLayoutIsRefusedAndWritesNothing(): void
    {
        [$id] = $this->deck();
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];
        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);

        try {
            $service->replaceSections($slideId, [
                $this->cell(1, 2, SlideSectionKind::Text, body: 'Two columns from the last one', columnSpan: 2),
            ]);
            self::fail('A span that leaves the grid has to be refused.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('spans past', $exception->getMessage());
        }

        self::assertSame([], $service->sections($slideId), 'A refused list writes nothing.');
    }

    #[Test]
    public function twoSectionsMayNotCoverOneCell(): void
    {
        [$id] = $this->deck();
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];
        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);

        try {
            $service->replaceSections($slideId, [
                $this->cell(1, 1, SlideSectionKind::Text, body: 'Two rows', rowSpan: 2),
                $this->cell(2, 1, SlideSectionKind::Quote, body: 'Shared cell'),
            ]);
            self::fail('Two rectangles over one cell have to be refused.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('row 2, column 1', $exception->getMessage());
        }

        self::assertSame([], $service->sections($slideId), 'A refused list writes nothing.');
    }

    #[Test]
    public function aSpanTheNewLayoutNoLongerCoversIsDropped(): void
    {
        [$id] = $this->deck();
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $this->setLayout($service, $slideId, SlideLayout::Grid3x3);
        $service->replaceSections($slideId, [
            $this->cell(1, 1, SlideSectionKind::Text, body: 'Three rows', rowSpan: 3),
        ]);

        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);

        $dropped = $service->replaceSections($slideId, [
            $this->cell(1, 1, SlideSectionKind::Text, body: 'Kept'),
        ]);

        self::assertSame(1, $dropped, 'The tall section is the one the 2 x 2 no longer covers.');
        self::assertCount(1, $service->sections($slideId));
    }

    #[Test]
    public function anEmptyGridKeepsTheSlidesOwnWords(): void
    {
        [$id, $slug] = $this->deck();
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $this->setLayout($service, $slideId, SlideLayout::Grid4x4);

        $html = $this->html('/prezentacie/' . $slug);

        self::assertStringContainsString('pr-grid--4x4', $html);
        self::assertStringContainsString(
            'class="pr-slide__section pr-section--fallback pr-cell-r1 pr-cell-c1"',
            $html,
            'The first cell is where a grid with nothing else puts the slide.',
        );
        self::assertStringContainsString('Slide one', $html);
        self::assertStringContainsString('One sentence.', $html);
        self::assertSame(1, substr_count($html, 'data-section'), 'An empty grid emits one cell, not sixteen.');
    }

    #[Test]
    public function aMediaSectionDropsAPathOutsideTheUploadsRoot(): void
    {
        [$id, $slug] = $this->deck();
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);
        $service->replaceSections($slideId, [
            $this->cell(1, 1, SlideSectionKind::Media, media: '/tmp/outside.png', mediaAlt: 'Outside'),
        ]);

        $html = $this->html('/prezentacie/' . $slug);

        self::assertStringNotContainsString('pr-section--media', $html, 'A path the uploads root refuses is not rendered.');
        self::assertStringNotContainsString('outside.png', $html);
        self::assertStringContainsString('pr-section--fallback', $html, 'The slide still says something.');
    }

    #[Test]
    public function theGridStacksOnANarrowPageAndInPrint(): void
    {
        $sheet = (string) file_get_contents(
            AppPaths::instance()->src('Modules/Presentations/Interfaces/HTTP/assets/styles/deck.css'),
        );

        self::assertStringContainsString('.pr-slide__grid {', $sheet);
        self::assertStringContainsString('.pr-grid--4x4 {', $sheet);
        self::assertStringContainsString('.pr-cell-r2 { grid-row: 2; }', $sheet);
        self::assertStringContainsString('.pr-cell-c3 { grid-column: 3; }', $sheet);
        self::assertStringContainsString('repeat(4, minmax(0, 1fr))', $sheet, 'The rows cannot grow the slide they are clipped to.');

        $narrow = self::block($sheet, '@media (max-width: 900px)', '@media (max-width: 640px)');

        self::assertStringContainsString('.pr-slide__grid', $narrow);
        self::assertStringContainsString('grid-row: auto;', $narrow);
        self::assertStringContainsString('grid-column: auto;', $narrow);

        $print = self::block($sheet, '@media print', '@media (prefers-reduced-motion');

        self::assertStringContainsString('.pr-slide__grid', $print);
        self::assertStringContainsString('grid-row: auto;', $print);
        self::assertStringContainsString('grid-column: auto;', $print);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function deck(): array
    {
        $slug = 'test-grid-' . bin2hex(random_bytes(5));
        $service = new PresentationService();
        $id = $service->create([
            'locale' => 'sk_SK',
            'slug' => $slug,
            'title' => 'Grid deck ' . $slug,
            'eyebrow' => 'Prezentácia',
            'summary' => 'A deck for the grid suite.',
            'cta_label' => 'Otvoriť prezentáciu',
            'hero_media' => '',
            'status' => 'published',
        ]);
        $this->ids[] = $id;

        foreach (['Slide one', 'Slide two'] as $title) {
            $service->addSlide($id, [
                'eyebrow' => '01',
                'title' => $title,
                'body' => 'One sentence.',
                'media' => '',
                'media_alt' => '',
                'tone' => 'dark',
                'notes' => '',
            ]);
        }

        return [$id, $slug];
    }

    private function setLayout(PresentationService $service, int $slideId, SlideLayout $layout): void
    {
        $service->updateSlide($slideId, [
            'eyebrow' => '01',
            'title' => 'Slide one',
            'body' => 'One sentence.',
            'media' => '',
            'media_alt' => '',
            'tone' => 'dark',
            'notes' => '',
            'layout' => $layout->value,
        ]);
    }

    /**
     * @return array{grid_row: int, grid_column: int, row_span: int, column_span: int, kind: string, body: string, media: string, media_alt: string, background: string, background_image: string}
     */
    private function cell(
        int $row,
        int $column,
        SlideSectionKind $kind,
        string $body = '',
        string $media = '',
        string $mediaAlt = '',
        int $rowSpan = 1,
        int $columnSpan = 1,
        string $background = '',
        string $backgroundImage = '',
    ): array {
        return [
            'grid_row' => $row,
            'grid_column' => $column,
            'row_span' => $rowSpan,
            'column_span' => $columnSpan,
            'kind' => $kind->value,
            'body' => $body,
            'media' => $media,
            'media_alt' => $mediaAlt,
            'background' => $background,
            'background_image' => $backgroundImage,
        ];
    }

    private function block(string $sheet, string $start, string $end): string
    {
        $from = strpos($sheet, $start);
        self::assertIsInt($from, $start . ' is in the sheet.');

        $to = strpos($sheet, $end, $from);
        self::assertIsInt($to, $end . ' follows ' . $start . '.');

        return substr($sheet, $from, $to - $from);
    }

    private function response(string $path): Response
    {
        $kernel = new Kernel(new Router([APP_BASE_PATH . '/src/Modules']));

        return $kernel->handle(Request::create('GET', $path));
    }

    private function html(string $path): string
    {
        $response = $this->response($path);

        self::assertSame(200, $response->getStatusCode(), $path . ' must render.');

        return $response->getContent();
    }
}
