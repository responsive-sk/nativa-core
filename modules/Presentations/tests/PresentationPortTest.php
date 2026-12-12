<?php

declare(strict_types = 1);

namespace Modules\Presentations\Tests;

use InvalidArgumentException;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Presentations\Application\Port\DeckMarkdown;
use Modules\Presentations\Application\Services\PresentationService;
use Modules\Presentations\Domain\SlideLayout;
use Modules\Presentations\Domain\SlideSectionKind;
use Modules\Presentations\Interfaces\CLI\Command\ExportPresentationsCommand;
use Modules\Presentations\Interfaces\CLI\Command\ImportPresentationsCommand;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SqliteDatabase;

/**
 * PresentationPortTest: a deck as one Markdown file, and back.
 *
 * The codec is the whole port: the commands above it only walk a directory.
 * So the tests here are the ones the delta pins: the round trip, the schema
 * the file may use and the values it may carry, plus the service's one new
 * write, which is what makes the import atomic.
 *
 * `DB_PRESENTATIONS` points at a throwaway file, so the developer's
 * `storage/data/presentations.db` is never read or written, and the "empty
 * target" case is true rather than inherited.
 */
final class PresentationPortTest extends TestCase
{
    use SqliteDatabase;

    private ?string $database = null;

    private ?string $root = null;

    /** @var list<string> */
    private array $cache = [];

    protected function setUp(): void
    {
        if (!class_exists(PresentationService::class)) {
            $this->markTestSkipped('Presentations is not installed; the port lives in this module.');
        }

        $this->pinSqliteDatabase();

        $file = tempnam(sys_get_temp_dir(), 'pr-port-');

        self::assertIsString($file, 'the port needs a database file of its own.');

        $this->database = $file;
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pr-port-' . bin2hex(random_bytes(4));
        putenv('DB_PRESENTATIONS=' . $file);
        DatabaseConnectionManager::resetInstance();
    }

    protected function tearDown(): void
    {
        if (!class_exists(PresentationService::class)) {
            return;
        }

        $this->removeTree($this->root);
        $this->root = null;

        foreach ($this->cache as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $this->cache = [];

        putenv('DB_PRESENTATIONS');
        DatabaseConnectionManager::resetInstance();

        if (null !== $this->database && is_file($this->database)) {
            unlink($this->database);
        }

        $this->database = null;

        $this->restoreDatabaseEnvironment();
    }

    #[Test]
    public function aDeckRoundTripsThroughItsFile(): void
    {
        $service = new PresentationService();
        $codec = new DeckMarkdown();
        $slug = 'port-round-' . bin2hex(random_bytes(4));

        $id = $service->writeDeck(null, $this->deckRow($slug, 'Patterny, ktoré držia tento strom', '1', '0'), [
            $this->slide('Tri časti', body: "Prvý odsek.\r\n\r\nDruhý odsek."),
            $this->slide('Mriežka', layout: SlideLayout::Grid2x2->value, sections: [
                $this->cell(1, 1, SlideSectionKind::Heading, body: 'Dve bunky', columnSpan: 2),
                $this->cell(2, 1, SlideSectionKind::Text, body: 'Jedna *veta*.', background: '#EEF2FF'),
            ]),
            $this->slide('Koniec'),
        ]);

        $markdown = $codec->write($this->file($service, $id));

        self::assertStringStartsWith(
            "---\nlocale: \"sk_SK\"\nslug: \"" . $slug . "\"\ntitle: \"Patterny, ktoré držia tento strom\"\n",
            $markdown,
            'The front matter opens with the deck, in the documented key order.',
        );
        self::assertMatchesRegularExpression('/\n---\n$/', $markdown, 'The document closes with --- and an empty body.');
        self::assertStringContainsString(
            "    body: |-\n      Prvý odsek.\n\n      Druhý odsek.\n",
            $markdown,
            'A body is a block scalar, and a posted CRLF is written as LF.',
        );
        self::assertStringNotContainsString("\r", $markdown, 'A Markdown file carries no carriage return.');

        $path = $this->toFile('sk_SK', $slug, $markdown);
        $read = $codec->read($markdown, $path);

        self::assertSame('1', $codec->deck($read)['mono_motion'], 'The file carries a boolean and the service a string.');
        self::assertSame('0', $codec->deck($read)['split']);
        self::assertFalse($codec->hero($read));

        $original = $service->find($id);

        self::assertIsArray($original);

        // A round trip goes into an empty tree, so the source deck leaves
        // before the file arrives: the store holds one deck per locale and
        // slug, and importing over the original is a replace, not a create.
        $service->delete($id);

        $second = $service->writeDeck(null, $codec->deck($read), $codec->slides($read));
        $restored = $service->find($second);

        self::assertIsArray($restored);

        foreach (['locale', 'slug', 'title', 'eyebrow', 'summary', 'cta_label', 'hero_media', 'status', 'transition', 'autoplay'] as $key) {
            self::assertSame($original[$key], $restored[$key], $key . ' survived the trip.');
        }

        $slides = $service->slides($second);

        self::assertSame(['Tri časti', 'Mriežka', 'Koniec'], array_column($slides, 'title'), 'The slides keep their order.');
        self::assertSame("Prvý odsek.\n\nDruhý odsek.", $slides[0]['body'], 'The paragraphs kept their breaks.');
        self::assertSame(SlideLayout::Grid2x2->value, $slides[1]['layout']);

        $cells = $service->sections((int) $slides[1]['id']);

        self::assertCount(2, $cells);
        self::assertSame(2, $cells[0]['column_span'], 'The heading still spans two columns.');
        self::assertSame('heading', $cells[0]['kind']);
        self::assertSame('#eef2ff', $cells[1]['background'], 'A colour comes back in its stored spelling.');
    }

    #[Test]
    public function aFilePathMustAgreeWithItsFrontMatter(): void
    {
        $codec = new DeckMarkdown();
        $markdown = $this->markdown();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('the front matter says "sk_SK" and the directory says "en_US"');

        $codec->read($markdown, $this->path('en_US', 'patterny'));
    }

    #[Test]
    public function writingADeckReplacesItsSlidesInOneTransaction(): void
    {
        $service = new PresentationService();
        $slug = 'port-tx-' . bin2hex(random_bytes(4));

        $id = $service->writeDeck(null, $this->deckRow($slug), [
            $this->slide('Old one', layout: SlideLayout::Grid2x2->value, sections: [
                $this->cell(1, 1, SlideSectionKind::Text, body: 'Stored'),
            ]),
            $this->slide('Old two'),
        ]);

        $oldSlides = $service->slides($id);

        self::assertCount(2, $oldSlides);

        try {
            $service->writeDeck($id, $this->deckRow($slug, 'New title'), [
                $this->slide('New one'),
                $this->slide('New two', layout: SlideLayout::Grid2x2->value, sections: [
                    $this->cell(1, 1, SlideSectionKind::Text, body: 'First'),
                    $this->cell(1, 1, SlideSectionKind::Text, body: 'Second'),
                ]),
            ]);
            self::fail('Two sections in one cell reach the unique key and have to fail the write.');
        } catch (\PDOException) {
            // The store refused the second section in one cell, after the old
            // slides were already deleted inside the transaction. The refusal
            // is the assertion, and the rollback below is what it is for.
            // @mago-expect lint:no-empty-catch-clause
        }

        $deck = $service->find($id);

        self::assertIsArray($deck);
        self::assertSame('Old deck', $deck['title'], 'The deck row is unchanged.');
        self::assertSame(['Old one', 'Old two'], array_column($service->slides($id), 'title'), 'The old slides are back.');
        self::assertCount(1, $service->sections((int) $oldSlides[0]['id']), 'The old cells are back too.');
    }

    #[Test]
    public function anUnknownKeyIsRefused(): void
    {
        $this->refused(
            str_replace("locale: \"sk_SK\"\n", "locale: \"sk_SK\"\nextra: \"x\"\n", $this->markdown()),
            '"extra" is not a key here',
        );
    }

    #[Test]
    public function aWrongScalarTypeIsRefused(): void
    {
        $this->refused(
            str_replace("autoplay: 0\n", "autoplay: \"0\"\n", $this->markdown()),
            '"autoplay" is string, and this file holds int',
        );
    }

    #[Test]
    public function aFlowCollectionIsRefused(): void
    {
        $this->refused(
            str_replace("    sections: []\n", "    sections: [\"a\"]\n", $this->markdown()),
            'a flow collection is not accepted',
        );
    }

    #[Test]
    public function anAnchorIsRefused(): void
    {
        $this->refused(
            str_replace("title: \"Patterny\"\n", "title: &deck \"Patterny\"\n", $this->markdown()),
            'a YAML anchor is not accepted',
        );
    }

    #[Test]
    public function anAliasIsRefused(): void
    {
        $this->refused(
            str_replace("title: \"Patterny\"\n", "title: *deck\n", $this->markdown()),
            'a YAML alias is not accepted',
        );
    }

    #[Test]
    public function aTagIsRefused(): void
    {
        $this->refused(
            str_replace("title: \"Patterny\"\n", "title: !str \"Patterny\"\n", $this->markdown()),
            'a YAML tag is not accepted',
        );
    }

    #[Test]
    public function aSecondDocumentIsRefused(): void
    {
        $this->refused($this->markdown() . "---\n", 'a second --- is not accepted');
    }

    #[Test]
    public function aBodyThatCarriesTextIsRefused(): void
    {
        $this->refused($this->markdown() . "Loose prose.\n", 'the front matter carries every fact, so the body is empty');
    }

    #[Test]
    public function aTabIndentIsRefused(): void
    {
        $this->refused(
            str_replace('  - position: 1', "\t- position: 1", $this->markdown()),
            'a tab cannot indent',
        );
    }

    #[Test]
    public function aBareValueIsRefused(): void
    {
        $this->refused(
            str_replace("title: \"Patterny\"\n", "title: Patterny\n", $this->markdown()),
            'a bare value is not accepted',
        );
    }

    #[Test]
    public function aValueOutsideItsSetNamesTheAcceptedOnes(): void
    {
        $this->refused(
            str_replace("status: \"published\"\n", "status: \"live\"\n", $this->markdown()),
            'the status is one of draft, published, not "live"',
        );
        $this->refused(
            str_replace("layout: \"auto\"\n", "layout: \"5x5\"\n", $this->markdown()),
            'the layout is one of auto, 2x1, 1x2, 2x2, 3x3, 4x4, not "5x5"',
        );
        $this->refused(
            str_replace("transition: \"none\"\n", "transition: \"slide\"\n", $this->markdown()),
            'the transition is one of none, fade, rise, not "slide"',
        );
        $this->refused(
            str_replace("    tone: \"dark\"\n", "    tone: \"muted\"\n", $this->markdown()),
            'the tone is one of dark, light, accent, not "muted"',
        );
        $this->refused(
            str_replace("autoplay: 0\n", "autoplay: 2\n", $this->markdown()),
            'the autoplay interval is 0 (off) or 4 to 30 seconds, not 2',
        );
    }

    #[Test]
    public function positionsMustBeOneToNInFileOrder(): void
    {
        $this->refused(
            str_replace('  - position: 1', '  - position: 2', $this->markdown()),
            'slide positions are 1 to 1 in file order; this one is 2 where 1 belongs',
        );
    }

    #[Test]
    public function aSectionOutsideItsLayoutIsRefused(): void
    {
        $file = $this->document();
        $file['slides'][0]['layout'] = SlideLayout::Grid2x2->value;
        $file['slides'][0]['sections'] = [$this->cell(3, 1, SlideSectionKind::Text, body: 'Outside')];

        $this->refused(
            (new DeckMarkdown())->write($file),
            'row 3, column 1 spanning 1 x 1 leaves the 2x2 layout',
        );
    }

    #[Test]
    public function twoSectionsMayNotCoverOneCell(): void
    {
        $file = $this->document();
        $file['slides'][0]['layout'] = SlideLayout::Grid2x2->value;
        $file['slides'][0]['sections'] = [
            $this->cell(1, 1, SlideSectionKind::Text, body: 'Two rows', rowSpan: 2),
            $this->cell(2, 1, SlideSectionKind::Quote, body: 'Shared cell'),
        ];

        $this->refused(
            (new DeckMarkdown())->write($file),
            'two sections cover row 2, column 1',
        );
    }

    #[Test]
    public function aLocaleTheSiteDoesNotSpeakIsRefused(): void
    {
        $file = $this->document('fr_FR');

        $this->refused(
            (new DeckMarkdown())->write($file),
            'the locale is one of',
        );
    }

    #[Test]
    public function skAndSkSkNameOneDeck(): void
    {
        $codec = new DeckMarkdown();
        $markdown = $codec->write($this->document('sk'));
        $read = $codec->read($markdown, $this->path('sk_SK', 'patterny'));

        self::assertSame('sk_SK', $read['locale'], 'The written language resolves to the code the panel stores.');
        self::assertSame('sk_SK', $codec->deck($read)['locale'], 'The service is handed the canonical code.');
    }

    #[Test]
    public function onlyTheMediaTheDeckCannotDrawIsReported(): void
    {
        $missing = '/storage/uploads/port-missing-' . bin2hex(random_bytes(4)) . '.jpg';
        $file = $this->document();
        $file['hero_media'] = 'https://example.test/hero.jpg';
        $file['slides'][0]['media'] = 'javascript:alert(1)';
        $file['slides'][0]['layout'] = SlideLayout::Grid2x2->value;
        $file['slides'][0]['sections'] = [
            $this->cell(1, 1, SlideSectionKind::Media, media: $missing, mediaAlt: 'A hall'),
            $this->cell(1, 2, SlideSectionKind::Media, media: 'https://example.test/a.jpg'),
        ];

        $codec = new DeckMarkdown();
        $read = $codec->read($codec->write($file), $this->path('sk_SK', 'patterny'));

        self::assertSame(
            ['javascript:alert(1)', $missing],
            $codec->droppedMedia($read),
            'The renderer drops the script scheme and the file that is not there.',
        );
        self::assertSame('javascript:alert(1)', $read['slides'][0]['media'], 'The stored value is kept, not blanked.');
        self::assertSame($missing, $read['slides'][0]['sections'][0]['media']);
        self::assertSame('https://example.test/hero.jpg', $read['hero_media']);
    }

    #[Test]
    public function anExportedDeckIsOneMarkdownFile(): void
    {
        $service = new PresentationService();
        $slug = 'port-export-' . bin2hex(random_bytes(4));

        $service->writeDeck(null, $this->deckRow($slug, 'Export deck'), [
            $this->slide('Prvá'),
            $this->slide('Druhá'),
            $this->slide('Tretia'),
        ]);

        $directory = $this->root . '/export';
        $output = $this->collector();
        $exit = (new ExportPresentationsCommand($service))->run(['presentations:export', $directory], $output);

        self::assertSame(0, $exit, $output->text);

        $path = $directory . '/sk_SK/' . $slug . '.md';

        self::assertFileExists($path, 'One deck is one file, under its locale.');

        $markdown = (string) file_get_contents($path);

        self::assertStringContainsString('title: "Export deck"', $markdown);
        self::assertSame(3, substr_count($markdown, '  - position: '), 'Every slide is in the front matter.');
        self::assertMatchesRegularExpression('/\n---\n$/', $markdown, 'The body is empty.');
        self::assertStringContainsString('Exported 1 deck(s)', $output->text);
    }

    #[Test]
    public function anEmptyDirectoryExitsOne(): void
    {
        $directory = $this->root . '/empty';

        mkdir($directory, 0o775, true);

        $output = $this->collector();
        $exit = (new ImportPresentationsCommand(new PresentationService()))->run(['presentations:import', $directory], $output);

        self::assertSame(1, $exit, 'Importing nothing is a failure the operator cannot see otherwise.');
        self::assertStringContainsString('No Markdown files under ' . $directory, $output->text);
    }

    #[Test]
    public function aBadFileLeavesTheTablesUntouched(): void
    {
        $service = new PresentationService();
        $slug = 'port-bad-' . bin2hex(random_bytes(4));
        $directory = $this->root . '/import';

        $service->writeDeck(null, $this->deckRow($slug, 'Kept'), [$this->slide('One')]);

        (new ExportPresentationsCommand($service))->run(['presentations:export', $directory], $this->collector());

        $bad = $this->document();
        $bad['slug'] = 'patterny';
        $markdown = str_replace("locale: \"sk_SK\"\n", "locale: \"sk_SK\"\nextra: \"x\"\n", (new DeckMarkdown())->write($bad));

        file_put_contents($directory . '/sk_SK/patterny.md', $markdown);

        $before = $this->counts();
        $output = $this->collector();
        $exit = (new ImportPresentationsCommand($service))->run(['presentations:import', $directory], $output);

        self::assertSame(1, $exit);
        self::assertStringContainsString('patterny.md', $output->text, 'The refusal names the file.');
        self::assertStringContainsString('"extra" is not a key here', $output->text);
        self::assertSame($before, $this->counts(), 'A refused directory writes nothing.');
    }

    #[Test]
    public function anExistingDeckNeedsForce(): void
    {
        $service = new PresentationService();
        $slug = 'port-force-' . bin2hex(random_bytes(4));
        $directory = $this->root . '/force';

        $id = $service->writeDeck(null, $this->deckRow($slug, 'Stored title'), [$this->slide('Stored slide')]);

        $file = $this->document();
        $file['slug'] = $slug;
        $file['title'] = 'From file';

        $path = $this->path('sk_SK', $slug);

        file_put_contents($path, (new DeckMarkdown())->write($file));

        $output = $this->collector();
        $exit = (new ImportPresentationsCommand($service))->run(['presentations:import', dirname($path)], $output);

        self::assertSame(1, $exit, 'A skipped deck is a file that did not land.');
        self::assertStringContainsString('--force replaces it', $output->text);
        self::assertSame($id, $service->findBySlug($slug, 'sk_SK', false)['id'] ?? null);
        self::assertSame('Stored title', $service->find($id)['title'] ?? null, 'The stored deck is unchanged.');
        self::assertSame(['Stored slide'], array_column($service->slides($id), 'title'));

        $forced = $this->collector();
        $exit = (new ImportPresentationsCommand($service))->run(
            ['presentations:import', dirname($path), '--force'],
            $forced,
        );

        self::assertSame(0, $exit, $forced->text);
        self::assertSame('From file', $service->find($id)['title'] ?? null, '--force replaces the deck.');
        self::assertSame(['Jedna'], array_column($service->slides($id), 'title'), 'Its slides are the file\'s.');
    }

    #[Test]
    public function aDryRunWritesNothing(): void
    {
        $service = new PresentationService();
        $slug = 'port-dry-' . bin2hex(random_bytes(4));
        $file = $this->document();
        $file['slug'] = $slug;

        $path = $this->path('sk_SK', $slug);

        file_put_contents($path, (new DeckMarkdown())->write($file));

        $before = $this->counts();
        $output = $this->collector();
        $exit = (new ImportPresentationsCommand($service))->run(
            ['presentations:import', dirname($path), '--dry-run'],
            $output,
        );

        self::assertSame(0, $exit, $output->text);
        self::assertStringContainsString('Would write', $output->text);
        self::assertStringContainsString('would create 1 deck(s), replace 0, skip 0', $output->text);
        self::assertSame($before, $this->counts(), 'A dry run adds no row.');
    }

    #[Test]
    public function aHeroImportKeepsOneHero(): void
    {
        $service = new PresentationService();
        $old = 'port-hero-old-' . bin2hex(random_bytes(4));
        $new = 'port-hero-new-' . bin2hex(random_bytes(4));

        $oldId = $service->writeDeck(null, $this->deckRow($old, 'Old hero'), [$this->slide('One')]);

        $service->setHero($oldId, true);

        $file = $this->document();
        $file['slug'] = $new;
        $file['title'] = 'New hero';
        $file['is_hero'] = true;

        $path = $this->path('sk_SK', $new);

        file_put_contents($path, (new DeckMarkdown())->write($file));

        $home = $this->seedCache('/', 'port-home');
        $other = $this->seedCache('/kontakt', 'port-kontakt');

        $output = $this->collector();
        $exit = (new ImportPresentationsCommand($service))->run(
            ['presentations:import', dirname($path), '--force'],
            $output,
        );

        self::assertSame(0, $exit, $output->text);

        $heroes = array_values(array_filter($service->all('sk_SK'), static fn (array $deck): bool => $deck['is_hero']));

        self::assertCount(1, $heroes, 'A locale holds one hero.');
        self::assertSame($new, $heroes[0]['slug'], 'The imported deck is the hero.');
        self::assertFalse($service->find($oldId)['is_hero'] ?? true, 'The old hero is cleared.');
        self::assertFileDoesNotExist($home, 'The landing is invalidated, so the old hero is not served.');
        self::assertFileExists($other, 'A page the deck cannot change stays cached.');
    }

    #[Test]
    public function danglingMediaIsReportedAndKept(): void
    {
        $service = new PresentationService();
        $slug = 'port-media-' . bin2hex(random_bytes(4));
        $missing = '/storage/uploads/port-import-missing-' . bin2hex(random_bytes(4)) . '.jpg';

        $file = $this->document();
        $file['slug'] = $slug;
        $file['slides'][0]['media'] = $missing;

        $path = $this->path('sk_SK', $slug);

        file_put_contents($path, (new DeckMarkdown())->write($file));

        $output = $this->collector();
        $exit = (new ImportPresentationsCommand($service))->run(['presentations:import', dirname($path)], $output);

        self::assertSame(0, $exit, $output->text);
        self::assertStringContainsString('Kept a media path the deck cannot draw: ' . $missing, $output->text);

        $deck = $service->findBySlug($slug, 'sk_SK', false);

        self::assertIsArray($deck);
        self::assertSame($missing, $service->slides((int) $deck['id'])[0]['media'], 'The value is kept, not blanked.');
    }

    /**
     * @param array<string, mixed> $markdown the deck overrides, if any
     */
    private function markdown(array $overrides = []): string
    {
        return (new DeckMarkdown())->write($overrides + $this->document());
    }

    /**
     * @return array<string, mixed>
     */
    private function document(string $locale = 'sk_SK'): array
    {
        return [
            'locale' => $locale,
            'slug' => 'patterny',
            'title' => 'Patterny',
            'eyebrow' => 'Prezentácia',
            'summary' => '',
            'cta_label' => '',
            'hero_media' => '',
            'is_hero' => false,
            'mono_motion' => false,
            'split' => true,
            'transition' => 'none',
            'autoplay' => 0,
            'status' => 'published',
            'slides' => [
                [
                    'position' => 1,
                    'eyebrow' => '',
                    'title' => 'Jedna',
                    'body' => '',
                    'media' => '',
                    'media_alt' => '',
                    'tone' => 'dark',
                    'notes' => '',
                    'layout' => SlideLayout::Auto->value,
                    'sections' => [],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function deckRow(string $slug, string $title = 'Old deck', string $monoMotion = '0', string $split = '1'): array
    {
        return [
            'locale' => 'sk_SK',
            'slug' => $slug,
            'title' => $title,
            'eyebrow' => 'Prezentácia',
            'summary' => '',
            'cta_label' => '',
            'hero_media' => '',
            'status' => 'published',
            'mono_motion' => $monoMotion,
            'split' => $split,
            'transition' => 'none',
            'autoplay' => '0',
        ];
    }

    /**
     * @param list<array<string, mixed>> $sections
     *
     * @return array<string, mixed>
     */
    private function slide(string $title, string $layout = 'auto', array $sections = [], string $body = ''): array
    {
        return [
            'eyebrow' => '',
            'title' => $title,
            'body' => $body,
            'media' => '',
            'media_alt' => '',
            'tone' => 'dark',
            'notes' => '',
            'layout' => $layout,
            'sections' => $sections,
        ];
    }

    /**
     * @return array<string, mixed>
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

    /**
     * The deck as the writer takes it: the row it stores, its slides and their
     * cells, the shape an export assembles.
     *
     * @return array<string, mixed>
     */
    private function file(PresentationService $service, int $id): array
    {
        $deck = $service->find($id);

        self::assertIsArray($deck, 'the deck has to exist before it can leave.');

        $sections = $service->sectionsOf($id);
        $slides = [];

        foreach ($service->slides($id) as $slide) {
            $slide['sections'] = $sections[$slide['id']] ?? [];
            $slides[] = $slide;
        }

        return $deck + ['slides' => $slides];
    }

    private function collector(): CliOutput
    {
        return new class () implements CliOutput {
            public string $text = '';

            public function writeln(string $message): void
            {
                $this->text .= $message . "\n";
            }
        };
    }

    /**
     * Every row of the three tables, so a refused run can be compared with what
     * the store held before it.
     *
     * @return array<string, int>
     */
    private function counts(): array
    {
        $pdo = DatabaseConnectionManager::instance()->connection('presentations');
        $counts = [];

        foreach (['presentations', 'presentation_slides', 'presentation_slide_sections'] as $table) {
            $statement = $pdo->query('SELECT COUNT(*) FROM ' . $table);
            $counts[$table] = false === $statement ? 0 : (int) $statement->fetchColumn();
        }

        return $counts;
    }

    /**
     * One cached page, in the shape the invalidator reads: the file carries
     * the request path, so a write to the landing can drop it and leave the
     * rest of the cache alone.
     */
    private function seedCache(string $requestPath, string $name): string
    {
        $directory = AppPaths::instance()->storage('cache/pages');

        if (!is_dir($directory)) {
            mkdir($directory, 0o775, true);
        }

        $file = $directory . '/' . $name . '-' . bin2hex(random_bytes(4)) . '.json';

        file_put_contents($file, (string) json_encode([
            'content' => '<html></html>',
            'statusCode' => 200,
            'headers' => [],
            'path' => $requestPath,
            'cachedAt' => time(),
            'ttl' => 60,
        ]));

        $this->cache[] = $file;

        return $file;
    }

    private function path(string $locale, string $slug): string
    {
        self::assertIsString($this->root, 'the port needs a directory of its own.');

        $directory = $this->root . DIRECTORY_SEPARATOR . $locale;

        if (!is_dir($directory)) {
            mkdir($directory, 0o775, true);
        }

        return $directory . DIRECTORY_SEPARATOR . $slug . '.md';
    }

    private function toFile(string $locale, string $slug, string $markdown): string
    {
        $path = $this->path($locale, $slug);

        file_put_contents($path, $markdown);

        return $path;
    }

    private function removeTree(?string $path): void
    {
        if (null === $path || !is_dir($path)) {
            return;
        }

        $items = scandir($path);

        if (false === $items) {
            return;
        }

        foreach ($items as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }

            $child = $path . DIRECTORY_SEPARATOR . $item;

            if (is_dir($child)) {
                $this->removeTree($child);
            } else {
                unlink($child);
            }
        }

        rmdir($path);
    }

    private function refused(string $markdown, string $expected): void
    {
        try {
            (new DeckMarkdown())->read($markdown, $this->path('sk_SK', 'patterny'));
            self::fail('The file was accepted; it had to be refused with: ' . $expected);
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString($expected, $exception->getMessage());
            self::assertStringContainsString('patterny.md', $exception->getMessage(), 'A refusal names the file.');
        }
    }
}
