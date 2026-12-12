<?php

declare(strict_types = 1);

namespace Modules\Presentations\Tests;

use Modules\Cardboard\Interfaces\HTTP\CardboardLayout;
use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Core\Application\Services\View\InlineJs;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Interfaces\HTTP\Kernel;
use Modules\Core\Interfaces\HTTP\Router;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Presentations\Application\Port\DeckMarkdown;
use Modules\Presentations\Application\Services\PresentationPageCache;
use Modules\Presentations\Application\Services\PresentationService;
use Modules\Presentations\Domain\SlideLayout;
use Modules\Presentations\Infrastructure\Persistence\PresentationsSchema;
use Modules\Presentations\Interfaces\HTTP\Actions\MarkPresentationCreateAction;
use Modules\Presentations\Interfaces\HTTP\Actions\MarkPresentationDownloadAction;
use Modules\Presentations\Interfaces\HTTP\Actions\MarkPresentationEditAction;
use Modules\Presentations\Interfaces\HTTP\Actions\MarkPresentationImportAction;
use Modules\Presentations\Interfaces\HTTP\Actions\MarkPresentationsIndexAction;
use Modules\Presentations\Interfaces\HTTP\Actions\MarkSlideCreateAction;
use Modules\Presentations\Interfaces\HTTP\Actions\MarkSlideEditAction;
use Modules\Presentations\Interfaces\HTTP\Actions\MarkSlideOrderAction;
use Modules\Presentations\Interfaces\HTTP\Actions\MarkSlidesAction;
use Modules\Presentations\Interfaces\HTTP\PresentationMarkUi;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SqliteDatabase;

/**
 * PresentationMarkTest — the panel's four screens and the store behind them.
 *
 * The routes are named in the UI and nowhere else, so a rename that only one
 * side knows is caught here: every name the UI builds a URL for has a route,
 * and every URL it prints points at the resource it labels. The rendering
 * itself is checked for the two things a panel cannot survive without, the
 * CSRF field and escaping, because both are one string concatenation away from
 * disappearing.
 *
 * `DB_PRESENTATIONS` points at a throwaway file, so the panel writes no deck
 * and no hero flag into the developer's `storage/data/presentations.db`. The
 * flag is operator state, and a fixture that sets it would otherwise outlive
 * the run that made it.
 */
final class PresentationMarkTest extends TestCase
{
    use SqliteDatabase;

    private Router $router;

    /** @var list<int> */
    private array $ids = [];

    private ?string $database = null;

    /** @var list<string> the staged uploads this test owns */
    private array $uploaded = [];

    /** Null until setUp() starts the buffer: a skipped setUp() has none. */
    private ?int $bufferLevel = null;

    protected function setUp(): void
    {
        if (!class_exists(PresentationService::class)) {
            $this->markTestSkipped('Presentations is not installed — these screens live in this module.');
        }

        // The layout asks the CSRF middleware for a token, which starts a
        // session. In CLI PHPUnit no headers are sent yet, but the buffer keeps
        // a warning from turning a render into a failure.
        $this->bufferLevel = ob_get_level();
        ob_start();
        $_SESSION = [];
        $this->router = new Router([APP_BASE_PATH . '/src/Modules']);

        $this->pinSqliteDatabase();

        $file = tempnam(sys_get_temp_dir(), 'pr-mark-');

        self::assertIsString($file, 'the panel needs a presentations database of its own.');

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

        foreach ($this->uploaded as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $this->uploaded = [];
        $_FILES = [];

        if (null === $this->bufferLevel) {
            return;
        }

        while (ob_get_level() > $this->bufferLevel) {
            ob_end_clean();
        }
    }

    #[Test]
    public function everyAdminNameTheUiUsesHasARoute(): void
    {
        $names = [
            'presentations.admin.index',
            'presentations.admin.create',
            'presentations.admin.edit',
            'presentations.admin.delete',
            'presentations.admin.hero',
            'presentations.admin.slides',
            'presentations.admin.slide.create',
            'presentations.admin.slide.edit',
            'presentations.admin.slide.move',
            'presentations.admin.slide.delete',
            'presentations.admin.slide.order',
            'presentations.admin.download',
            'presentations.admin.import',
        ];

        foreach ($names as $name) {
            self::assertTrue($this->router->hasRouteName($name), 'No route is named ' . $name);
        }

        self::assertSame('/mark/presentations', $this->router->url('presentations.admin.index'));
        self::assertSame('/mark/presentations/7', $this->router->url('presentations.admin.edit', ['id' => 7]));
        self::assertSame('/mark/presentations/7/slides', $this->router->url('presentations.admin.slides', ['id' => 7]));
        self::assertSame('/mark/presentations/7/slides/3', $this->router->url('presentations.admin.slide.edit', ['id' => 7, 'slideId' => 3]));
        self::assertSame('/mark/presentations/7/slides/3/move', $this->router->url('presentations.admin.slide.move', ['id' => 7, 'slideId' => 3]));
        self::assertSame('/mark/presentations/7/order', $this->router->url('presentations.admin.slide.order', ['id' => 7]));
        self::assertSame('/mark/presentations/7/download', $this->router->url('presentations.admin.download', ['id' => 7]));
        self::assertSame('/mark/presentations/import', $this->router->url('presentations.admin.import'));
    }

    #[Test]
    public function theIndexListsTheDeckAndItsActions(): void
    {
        $id = $this->deck('published');

        $html = PresentationMarkUi::index((new PresentationService())->all('sk_SK'), 'sk_SK', $this->router);

        self::assertStringContainsString('/mark/presentations/' . $id, $html, 'The row links to its own edit screen.');
        self::assertStringContainsString('/mark/presentations/' . $id . '/slides', $html);
        self::assertStringContainsString('/mark/presentations/create', $html);
        self::assertStringContainsString('/mark/presentations/' . $id . '/download', $html, 'The row offers the deck as a file.');
        self::assertStringContainsString('enctype="multipart/form-data"', $html, 'The list carries the upload form.');
        self::assertStringContainsString('name="deck"', $html);
        self::assertStringContainsString('name="replace" value="1"', $html);
        self::assertStringContainsString(CardboardLayout::csrfField(), $html, 'Every mutating form carries the CSRF field.');
        self::assertStringContainsString('name="direction"', $this->slides($id), 'A slide can be moved with a form that says which way.');

        self::assertContains(
            $id,
            array_column((new PresentationService())->all(), 'id'),
            'The listing without a locale reads every deck, and PostgreSQL types that statement.',
        );

        $heroId = $this->deck('published');
        (new PresentationService())->setHero($heroId, true);
        $flagged = PresentationMarkUi::index((new PresentationService())->all('sk_SK'), 'sk_SK', $this->router);

        self::assertStringContainsString('name="hero" value="0"', $flagged, 'The hero row can clear the flag.');
        self::assertStringContainsString('Turn off hero', $flagged, 'The flagged deck is the one that offers the off button.');
        self::assertSame(1, substr_count($flagged, 'Turn off hero'), 'Only the flagged deck offers the off button.');
    }

    /**
     * A deck row keeps its facts in view and folds its secondary acts.
     *
     * The hero flag, the delete and the download are one press each and none
     * is the common path, so all three sit behind the row's own disclosure.
     * The badge, the status and the slide count stay visible, and both forms
     * keep their token and their locale field.
     */
    #[Test]
    public function theDeckListFoldsSecondaryActions(): void
    {
        $id = $this->deck('published');
        $service = new PresentationService();
        $service->setHero($id, true);

        $html = PresentationMarkUi::index($service->all('sk_SK'), 'sk_SK', $this->router);

        self::assertStringContainsString('<th>Deck</th><th>Status</th><th></th>', $html);
        self::assertSame(1, substr_count($html, 'data-deck-id="' . $id . '"'), 'The deck has one row.');
        self::assertMatchesRegularExpression(
            '/<tr data-deck-id="' . $id . '">.*?data-deck-actions.*?<\/tr>/s',
            $html,
            'The row carries one disclosure.',
        );
        self::assertStringContainsString('2 slides', $html, 'The row still counts its slides.');
        self::assertStringContainsString('hero</span>', $html, 'The hero mark stays in the row.');
        self::assertStringContainsString('name="hero" value="0"', $html);
        self::assertStringContainsString('Turn off hero', $html);
        self::assertStringContainsString('/mark/presentations/' . $id . '/delete', $html);
        self::assertMatchesRegularExpression(
            '/<details class="pra-actions" data-deck-actions[^>]*>.*?name="hero".*?\/mark\/presentations\/' . $id . '\/delete.*?<\/details>/s',
            $html,
            'The hero and delete forms sit inside the disclosure.',
        );
        self::assertMatchesRegularExpression(
            '/data-deck-actions[^>]*>.*?\/mark\/presentations\/' . $id . '\/download.*?<\/details>/s',
            $html,
            'The download sits inside the disclosure.',
        );
    }

    /**
     * The download is the export's bytes, one deck at a time.
     *
     * The route writes no file and invalidates nothing, so the assertion is
     * about the bytes: the test feeds the response back to the codec, because
     * a body a browser saves is only useful when the import reads it again.
     */
    #[Test]
    public function aDeckDownloadsAsTheFileTheImportReads(): void
    {
        $id = $this->deck('published');
        $deck = (new PresentationService())->find($id);
        self::assertNotNull($deck);

        $response = (new MarkPresentationDownloadAction($this->router))->handle(
            self::routeRequest('GET', '/mark/presentations/' . $id . '/download', ['id' => (string) $id]),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/markdown; charset=UTF-8', $response->getHeader('Content-Type'));
        self::assertSame(
            'attachment; filename="' . $deck['slug'] . '.md"',
            $response->getHeader('Content-Disposition'),
            'The file lands under the name the import matches.',
        );

        $body = $response->getContent();
        self::assertStringStartsWith("---\nlocale: \"sk_SK\"\nslug: \"" . $deck['slug'] . '"', $body);

        $file = (new DeckMarkdown())->read($body, APP_BASE_PATH . '/sk_SK/' . $deck['slug'] . '.md');

        self::assertSame($deck['title'], $file['title']);
        self::assertCount(2, $file['slides'], 'Both slides travel in the file.');
    }

    #[Test]
    public function aDeckThatIsNotStoredDoesNotDownload(): void
    {
        $response = (new MarkPresentationDownloadAction($this->router))->handle(
            self::routeRequest('GET', '/mark/presentations/999999/download', ['id' => '999999']),
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertNull($response->getHeader('Content-Disposition'), 'A missing deck sends no file.');
    }

    /**
     * A downloaded file can be uploaded again, which is the whole point of
     * the pair: the panel writes the bytes the codec would write and reads
     * the bytes a browser saved.
     */
    #[Test]
    public function anUploadedFileBecomesADeck(): void
    {
        $source = $this->deck('draft');
        $service = new PresentationService();
        $deck = $service->find($source);
        self::assertNotNull($deck);

        $bytes = (new DeckMarkdown())->write($service->portable($deck));

        // The upload would create that identity again, so the row the bytes
        // came from leaves first.
        $service->delete($source);
        $_FILES['deck'] = $this->upload($bytes);

        $response = (new MarkPresentationImportAction($this->router))->handle(
            Request::create('POST', '/mark/presentations/import'),
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString(
            'toast=Deck%20imported',
            (string) $response->getHeader('Location'),
            'The operator lands back on the list with the answer.',
        );

        $imported = $service->findBySlug($deck['slug'], 'sk_SK', false);
        self::assertNotNull($imported);
        $this->ids[] = (int) $imported['id'];

        self::assertSame($deck['title'], $imported['title']);
        self::assertCount(2, $service->slides((int) $imported['id']), 'Both slides arrived.');
    }

    #[Test]
    public function anUploadWithoutReplaceKeepsTheStoredDeck(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $deck = $service->find($id);
        self::assertNotNull($deck);

        $bytes = str_replace(
            'title: "' . $deck['title'] . '"',
            'title: "Replaced by the upload"',
            (new DeckMarkdown())->write($service->portable($deck)),
        );

        $_FILES['deck'] = $this->upload($bytes);
        $response = (new MarkPresentationImportAction($this->router))->handle(
            Request::create('POST', '/mark/presentations/import'),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('already exists', $response->getContent());
        self::assertSame($deck['title'], $service->find($id)['title'], 'Without replace the stored deck is untouched.');
    }

    #[Test]
    public function anUploadWithReplaceOverwritesTheStoredDeck(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $deck = $service->find($id);
        self::assertNotNull($deck);

        $bytes = str_replace(
            'title: "' . $deck['title'] . '"',
            'title: "Replaced by the upload"',
            (new DeckMarkdown())->write($service->portable($deck)),
        );

        $_FILES['deck'] = $this->upload($bytes);
        $response = (new MarkPresentationImportAction($this->router))->handle(
            Request::create('POST', '/mark/presentations/import', [], ['replace' => '1']),
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('Replaced by the upload', $service->find($id)['title']);
        self::assertCount(2, $service->slides($id), 'The replacement keeps the file\'s slides.');
    }

    #[Test]
    public function aFileOverTheLimitIsRefused(): void
    {
        $_FILES['deck'] = $this->upload(
            str_repeat('a', MarkPresentationImportAction::MAX_BYTES + 1),
            'big.md',
        );

        $response = (new MarkPresentationImportAction($this->router))->handle(
            Request::create('POST', '/mark/presentations/import'),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString((string) MarkPresentationImportAction::MAX_BYTES, $response->getContent());
    }

    #[Test]
    public function aRefusedFileNamesItsLineAndWritesNothing(): void
    {
        $before = count((new PresentationService())->all());
        $_FILES['deck'] = $this->upload(
            "---\nlocale: \"sk_SK\"\nslug: \"nope\"\nunknown: \"1\"\n---\n",
            'nope.md',
        );

        $response = (new MarkPresentationImportAction($this->router))->handle(
            Request::create('POST', '/mark/presentations/import'),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('unknown', $response->getContent());
        self::assertStringContainsString('nope.md', $response->getContent(), 'The refusal names the file.');
        self::assertCount($before, (new PresentationService())->all(), 'A refusal writes nothing.');
    }

    #[Test]
    public function theSlidesScreenNamesItsOrderAndControls(): void
    {
        $id = $this->deck('draft');

        $html = $this->slides($id);

        self::assertStringContainsString('Slide one', $html);
        self::assertStringContainsString('Slide two', $html);
        self::assertStringContainsString('value="up"', $html);
        self::assertStringContainsString('value="down"', $html);
        self::assertStringContainsString('/mark/presentations/' . $id . '/slides/create', $html);
        self::assertStringContainsString('/mark/presentations/' . $id . '/slides/' . (new PresentationService())->slides($id)[0]['id'] . '/delete', $html);
    }

    #[Test]
    public function theDeckFormPrefillsEveryFieldAndEscapesThem(): void
    {
        $service = new PresentationService();
        $id = $service->create([
            'locale' => 'sk_SK',
            'slug' => 'escape-check',
            'title' => 'Deck <script>alert(1)</script>',
            'eyebrow' => 'Eyebrow',
            'summary' => 'Summary',
            'cta_label' => 'Open',
            'hero_media' => '/storage/uploads/hero.jpg',
            'mono_motion' => '1',
            'status' => 'draft',
        ]);
        $this->ids[] = $id;
        $deck = $service->find($id);
        self::assertNotNull($deck);

        $html = PresentationMarkUi::deckForm($deck, [
            'locale' => 'sk_SK',
            'slug' => 'escape-check',
            'title' => 'Deck <script>alert(1)</script>',
            'eyebrow' => 'Eyebrow',
            'summary' => 'Summary',
            'cta_label' => 'Open',
            'hero_media' => '/storage/uploads/hero.jpg',
            'mono_motion' => '1',
            'status' => 'draft',
        ], [], 'sk_SK', $this->router);

        self::assertStringContainsString('Deck &lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('name="mono_motion" value="1" checked', $html, 'The deck carries its own motion option.');
        self::assertStringNotContainsString('Deck <script>alert(1)</script>', $html);
        self::assertStringContainsString('value="/storage/uploads/hero.jpg"', $html);
        self::assertStringContainsString('value="published"', $html, 'The status select offers the published word.');
        self::assertStringContainsString(CardboardLayout::csrfField(), $html);
    }

    #[Test]
    public function theSlideFormShowsTheUploadHint(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slides = $service->slides($id);
        $deck = $service->find($id);
        self::assertNotNull($deck);

        $html = PresentationMarkUi::slideForm($deck, $slides[0], [
            'eyebrow' => '',
            'title' => 'Slide one',
            'body' => '',
            'media' => '',
            'media_alt' => '',
            'tone' => 'dark',
            'notes' => '',
        ], [], 'sk_SK', $this->router);

        self::assertStringContainsString('/storage/uploads/', $html, 'The path hint is what stands in for a picker.');
        self::assertStringContainsString('Slide one', $html);
        self::assertStringContainsString('/mark/presentations/' . $id . '/slides/' . $slides[0]['id'], $html);
    }

    #[Test]
    public function theStoreKeepsSlidesNumberedAndMovesThem(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slides = $service->slides($id);

        self::assertSame([1, 2], array_column($slides, 'position'), 'Slides arrive at the end of the list.');

        $service->moveSlide((int) $slides[1]['id'], -1);
        $moved = $service->slides($id);

        self::assertSame([1, 2], array_column($moved, 'position'));
        self::assertSame('Slide two', $moved[0]['title'], 'Moving up swaps the two rows.');
        self::assertSame('Slide one', $moved[1]['title']);

        $service->deleteSlide((int) $moved[0]['id']);

        self::assertSame([1], array_column($service->slides($id), 'position'), 'The rest close the hole.');
    }

    /**
     * The order route's redirect names the toast, and the screen renders it.
     *
     * The route answers a drag with `?toast=Slides reordered`, and the browser
     * follows that redirect. A screen that ignored the query would finish the
     * drag with no word that the order was saved, which is the one thing the
     * redirect is for.
     */
    #[Test]
    public function theSlidesScreenShowsTheToastTheOrderRouteRedirectsWith(): void
    {
        $id = $this->deck('draft');
        $request = Request::create('GET', '/mark/presentations/' . $id . '/slides', ['toast' => 'Slides reordered']);
        $request->setRouteParams(['id' => (string) $id]);

        $html = (new MarkSlidesAction($this->router))->handle($request)->getContent();

        self::assertStringContainsString('data-toast-message="Slides reordered"', $html, 'The redirect\'s toast reaches the screen.');
        self::assertStringContainsString('data-toast-kind="ok"', $html);
    }

    /**
     * The deck list renders the shell once, so its table spans the page.
     *
     * `PresentationMarkUi::index()` returns the page whole, and the action
     * used to wrap that page in a second layout: the browser then held two
     * `.layout-sidebar` elements and a nested `.cba-wrap`, and the deck table
     * measured 644 px inside the shell's 912 px at 1440 px wide. Width is a
     * browser fact, so this pins the shape that produced it: one document,
     * one shell, one table wrapper.
     */
    #[Test]
    public function theIndexRendersOneShellAndItsTableSpansIt(): void
    {
        $this->deck('published');

        $html = (new MarkPresentationsIndexAction($this->router))
            ->handle(Request::create('GET', '/mark/presentations', ['locale' => 'sk']))
            ->getContent();

        self::assertOneShell($html, 'The deck list');
        self::assertSame(
            1,
            substr_count($html, '<div class="m-table-scroll"><table class="m-table"><thead><tr><th>Deck</th>'),
            'The deck table is the shell wrap\'s own table, not a table inside a nested shell.',
        );
    }

    /**
     * Every presentations screen renders the shell once.
     *
     * The deck list once wrapped a whole page in a second layout, and each of
     * these screens reaches the layout through a different action. A screen
     * that renders it twice carries two sidebars and a nested `.cba-wrap`,
     * which narrows whatever table it holds; the browser shows a width, so
     * this pins the shape the width comes from.
     */
    #[Test]
    public function everyPresentationsScreenRendersOneShell(): void
    {
        $id = $this->deck('published');
        $slideId = (int) (new PresentationService())->slides($id)[0]['id'];

        $screens = [
            'The deck list' => [
                new MarkPresentationsIndexAction($this->router),
                Request::create('GET', '/mark/presentations'),
            ],
            'The new deck form' => [
                new MarkPresentationCreateAction($this->router),
                Request::create('GET', '/mark/presentations/create'),
            ],
            'The deck form' => [
                new MarkPresentationEditAction($this->router),
                self::routeRequest('GET', '/mark/presentations/' . $id, ['id' => (string) $id]),
            ],
            'The slide list' => [
                new MarkSlidesAction($this->router),
                self::routeRequest('GET', '/mark/presentations/' . $id . '/slides', ['id' => (string) $id]),
            ],
            'The new slide form' => [
                new MarkSlideCreateAction($this->router),
                self::routeRequest('GET', '/mark/presentations/' . $id . '/slides/create', ['id' => (string) $id]),
            ],
            'The slide form' => [
                new MarkSlideEditAction($this->router),
                self::routeRequest(
                    'GET',
                    '/mark/presentations/' . $id . '/slides/' . $slideId,
                    ['id' => (string) $id, 'slideId' => (string) $slideId],
                ),
            ],
        ];

        foreach ($screens as $label => [$action, $request]) {
            self::assertOneShell($action->handle($request)->getContent(), $label);
        }
    }

    /**
     * A posted list is written as given and answered with the screen.
     *
     * The order is the ids the table renders, so a client cannot invent a
     * slide, and the answer is a 302 so the browser reads the renumbered rows
     * from the server rather than from its own guess.
     */
    #[Test]
    public function theOrderRouteKeepsTheListItWasGiven(): void
    {
        $id = $this->deck('published');
        $service = new PresentationService();
        $ids = array_column($service->slides($id), 'id');
        $reversed = array_reverse($ids);

        $response = (new MarkSlideOrderAction($this->router))->handle(
            self::orderRequest($id, implode(',', $reversed)),
        );

        self::assertSame(302, $response->getStatusCode(), 'A saved order goes back to the screen.');
        $location = (string) $response->getHeader('Location');
        self::assertStringContainsString('/mark/presentations/' . $id . '/slides', $location);
        self::assertStringContainsString('toast=Slides%20reordered', $location);

        $stored = $service->slides($id);
        self::assertSame([1, 2], array_column($stored, 'position'), 'The rows renumber from one.');
        self::assertSame($reversed, array_column($stored, 'id'), 'The posted order is the stored order.');

        $html = $this->slides($id);
        $first = strpos($html, 'data-slide-id="' . $reversed[0] . '"');
        $second = strpos($html, 'data-slide-id="' . $reversed[1] . '"');

        self::assertIsInt($first);
        self::assertIsInt($second);
        self::assertLessThan($second, $first, 'The screen renders the posted order.');
    }

    #[Test]
    public function theOrderRouteRefusesAListThatIsNotTheDeck(): void
    {
        $id = $this->deck('published');
        $other = $this->deck('published');
        $service = new PresentationService();
        $ids = array_column($service->slides($id), 'id');
        $foreign = array_column($service->slides($other), 'id')[0];

        $response = (new MarkSlideOrderAction($this->router))->handle(
            self::orderRequest($id, implode(',', [$foreign, $ids[1]])),
        );

        self::assertSame(400, $response->getStatusCode(), 'A foreign slide is refused.');
        self::assertStringContainsString('not this deck', $response->getContent());
        self::assertSame($ids, array_column($service->slides($id), 'id'), 'A refused list moves nothing.');
        self::assertSame([1, 2], array_column($service->slides($id), 'position'));
    }

    #[Test]
    public function theOrderRouteRefusesADuplicateOrMissingSlide(): void
    {
        $id = $this->deck('published');
        $service = new PresentationService();
        $ids = array_column($service->slides($id), 'id');
        $action = new MarkSlideOrderAction($this->router);

        foreach ([$ids[0] . ',' . $ids[0], (string) $ids[0]] as $order) {
            $response = $action->handle(self::orderRequest($id, $order));

            self::assertSame(400, $response->getStatusCode(), 'A list that is not the deck is refused: ' . $order);
        }

        self::assertSame($ids, array_column($service->slides($id), 'id'), 'Neither refusal writes.');
        self::assertSame([1, 2], array_column($service->slides($id), 'position'), 'The deck still numbers from one.');
    }

    /**
     * The screen marks its rows and names the route, and ships no handle.
     *
     * `draggable` and the handle are the script's, because a page whose script
     * did not run must not show an affordance it cannot honour, and because
     * `draggable` on a `<tr>` is uneven across browsers. The two move forms
     * and their tokens stay, and they are what keeps the screen usable with
     * scripting off.
     */
    #[Test]
    public function theSlidesScreenMarksItsRowsAndKeepsItsButtons(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slides = $service->slides($id);

        $html = $this->slides($id);

        self::assertStringContainsString('data-slide-order ', $html, 'The table names the list the script reorders.');
        self::assertStringContainsString('data-order-url="/mark/presentations/' . $id . '/order"', $html);
        self::assertStringContainsString('data-slide-id="' . $slides[0]['id'] . '"', $html);
        self::assertStringContainsString('data-slide-title="' . $slides[0]['title'] . '"', $html);
        self::assertStringContainsString('data-slide-order-status', $html, 'A refusal has a place to land.');
        self::assertStringContainsString('role="status"', $html);
        self::assertStringContainsString('aria-live="polite"', $html);
        self::assertSame(4, substr_count($html, 'name="direction"'), 'Both move forms stay in every row.');
        // Six forms belong to the two rows (up, down, delete); the panel's own
        // chrome adds at least one more, and a row that lost its token would
        // drop below that floor.
        self::assertGreaterThanOrEqual(6, substr_count($html, CardboardLayout::csrfField()), 'Every row keeps its token.');
        self::assertStringContainsString('<script nonce="__CSP_NONCE_PLACEHOLDER__">', $html, 'The screen carries the script tag.');
        self::assertStringNotContainsString('draggable="true"', $html, 'The server ships no draggable row.');
        self::assertStringNotContainsString('class="pra-drag-handle"', $html, 'The server ships no handle for a script that may not run.');
    }

    /**
     * Each row draws the layout its slide carries.
     *
     * The picture is the layout's track counts, so a 2 x 2 offers four cells
     * and an auto offers the one box the slide splits itself. The label is
     * the word the layout select shows, so the list and the form agree.
     */
    #[Test]
    public function theSlidesScreenDrawsTheLayoutEachSlideHas(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $this->setLayout($service, (int) $service->slides($id)[1]['id'], SlideLayout::Grid2x2);

        $html = $this->slides($id);

        self::assertStringContainsString('<th>Layout</th>', $html);
        self::assertStringContainsString('data-slide-layout="auto"', $html);
        self::assertStringContainsString('data-slide-layout="2x2"', $html);
        self::assertStringContainsString('>' . SlideLayout::Auto->label() . '</span>', $html, 'The badge names the slide layout.');
        self::assertStringContainsString('>' . SlideLayout::Grid2x2->label() . '</span>', $html, 'The badge names the stored grid.');
        self::assertSame(0, substr_count($html, 'data-layout-cell='), 'A row names the layout instead of drawing it.');
    }

    /**
     * A slide row keeps its edit link and folds the three writes.
     *
     * The order script still needs the table, the rows and the ids, so those
     * stay. What moves is what a pointer does not need on every row: the two
     * arrows and the delete now open under one disclosure per row.
     */
    #[Test]
    public function theSlideListFoldsItsMoves(): void
    {
        $id = $this->deck('draft');
        $html = $this->slides($id);
        $editHref = '/mark/presentations/' . $id . '/slides/' . (new PresentationService())->slides($id)[0]['id'];

        self::assertSame(2, substr_count($html, 'data-slide-actions'), 'Each slide carries one disclosure.');
        self::assertSame(4, substr_count($html, 'name="direction"'), 'Both move forms stay in every row.');
        self::assertStringContainsString('data-slide-order ', $html, 'The order script still finds its table.');
        self::assertStringContainsString('data-order-url="/mark/presentations/' . $id . '/order"', $html);
        self::assertMatchesRegularExpression(
            '/<details class="pra-actions" data-slide-actions[^>]*>.*?value="up".*?value="down".*?aria-label="Delete".*?<\/details>/s',
            $html,
            'The two moves and the delete sit inside the disclosure.',
        );
        self::assertMatchesRegularExpression(
            '/<a class="m-btn m-btn-ghost m-btn-sm" href="' . preg_quote($editHref, '/') . '[^"]*">.*?<details class="pra-actions" data-slide-actions/s',
            $html,
            'The edit link stays outside the disclosure.',
        );
    }

    /**
     * The script's contract, read as text.
     *
     * The tree has no browser in its suite, so the names the markup and the
     * script agree on are asserted rather than executed. A renamed attribute
     * or a dropped token field fails here instead of in a panel somebody has
     * to drag by hand.
     */
    #[Test]
    public function theOrderScriptPostsTheRowsItWasGiven(): void
    {
        $script = InlineJs::file('Modules/Presentations/Interfaces/HTTP/assets/scripts/slide-order.js');

        self::assertNotSame('', $script, 'The installed slice ships the order script.');

        // The token field's name is `CsrfMiddleware`'s, and its constant is
        // private: read the name off the field the layout prints rather than
        // spelling it a second time, which `NameOwnershipContractTest` counts.
        self::assertSame(
            1,
            preg_match('/name="([^"]+)"/', CardboardLayout::csrfField(), $matched),
            'The layout prints a named CSRF field.',
        );
        self::assertStringContainsString($matched[1], $script, 'The script posts the token field the row carries.');

        foreach ([
            '[data-slide-id]',
            '[data-slide-order]',
            'data-order-url',
            'pra-drag-handle',
            'dragstart',
            'dragover',
            'dragend',
            'location.assign',
        ] as $needle) {
            self::assertStringContainsString($needle, $script, 'The script does not use ' . $needle . '.');
        }

        self::assertStringNotContainsString('import ', $script, 'The panel ships classic scripts, not modules.');
    }

    /**
     * The order body, in the shape the route reads.
     *
     * The route parses `order` as a comma separated id list and the CSRF
     * middleware reads the token field the row carries. A payload assembled
     * in another order, or with a separator the route does not split, would
     * pass the contract test above and still post a list the server refuses.
     * The script is flattened first, because the source wraps the concatenation
     * for the column and the wrap is not part of the contract.
     */
    #[Test]
    public function theOrderPayloadIsTheTokenAndTheCommaSeparatedIds(): void
    {
        $script = InlineJs::file('Modules/Presentations/Interfaces/HTTP/assets/scripts/slide-order.js');
        $flat = preg_replace('/\s+/', ' ', $script) ?? '';

        self::assertSame(
            1,
            preg_match('/name="([^"]+)"/', CardboardLayout::csrfField(), $matched),
            'The layout prints a named CSRF field.',
        );

        self::assertStringContainsString(
            "var payload = '" . $matched[1] . "' + '=' + encodeURIComponent(token ? token.value : '') + '&order=' + encodeURIComponent(list.join(','));",
            $flat,
            'The body is the token field, then the comma separated ids.',
        );
    }

    /**
     * The layout select and the cells of the grid the slide already has.
     *
     * The GET is read through the action, not through the renderer, because
     * the action's `slideData()` is what fills the form: a missing `layout`
     * there would open the form on `auto` while the store says `2x2`, and the
     * next save would silently stack the slide again.
     */
    #[Test]
    public function theSlideFormOffersTheLayoutsAndTheCells(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];
        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);
        $service->replaceSections($slideId, [
            $this->section(1, 1, 'heading', 'Three claims', 1, 2),
        ]);

        $request = Request::create('GET', '/mark/presentations/' . $id . '/slides/' . $slideId);
        $request->setRouteParams(['id' => (string) $id, 'slideId' => (string) $slideId]);

        $response = (new MarkSlideEditAction($this->router))->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $html = $response->getContent();

        foreach (SlideLayout::cases() as $layout) {
            self::assertStringContainsString('<option value="' . $layout->value . '"', $html);
        }

        self::assertStringContainsString('<option value="2x2" selected>', $html, 'The form opens on the stored layout.');
        self::assertStringContainsString('data-slide-layout="2x2"', $html, 'The form draws the layout it opens on.');
        self::assertSame(3, substr_count($html, '<summary>Row '), 'A 2 x 2 with a 1 x 2 heading renders three field sets.');
        self::assertStringContainsString('data-covered-cell="1:2"', $html, 'The covered cell is a note, not a second field set.');
        self::assertStringContainsString('name="cells[1][1][move]"', $html, 'The anchor offers a move target.');
        self::assertStringContainsString('<option value="2:1">Row 2, column 1</option>', $html);
        self::assertStringNotContainsString('name="cells[1][2][kind]"', $html, 'A covered cell carries no fields.');
        self::assertStringContainsString('name="cells[1][1][kind]"', $html);
        self::assertStringContainsString('name="cells[2][2][media]"', $html);
        self::assertStringContainsString('name="cells[1][1][row_span]"', $html, 'A cell offers the rows it may cover.');
        self::assertStringContainsString('name="cells[1][1][column_span]"', $html, 'A cell offers the columns it may cover.');
        self::assertStringContainsString('<option value="2" selected>2</option>', $html, 'The stored column span is selected.');
        self::assertMatchesRegularExpression(
            '/name="cells\[1\]\[1\]\[row_span\]"><option value="1" selected>1<\/option><option value="2">2<\/option><\/select>/',
            $html,
            'The first cell may cover both rows.',
        );
        self::assertMatchesRegularExpression(
            '/name="cells\[2\]\[2\]\[column_span\]"><option value="1" selected>1<\/option><\/select>/',
            $html,
            'The last cell cannot span past the layout.',
        );
        self::assertStringContainsString('data-target="cell-2-2-media"', $html, 'Each cell picks into its own field.');
        self::assertStringContainsString('name="cells[1][1][background]"', $html, 'A cell carries a background field.');
        self::assertStringContainsString('type="color"', $html, 'A cell offers a colour picker.');
        self::assertStringContainsString('data-background-picker="cells[1][1][background]"', $html, 'The picker names the field it writes.');
        self::assertStringContainsString('name="cells[1][1][background_image]"', $html, 'A cell carries a background image field.');
        self::assertStringContainsString('data-target="cell-1-1-background"', $html, 'The cell picks a picture into that field.');
        self::assertStringContainsString('data-background-upload="cell-1-1-background"', $html, 'The cell uploads a picture into the same field.');
        self::assertStringContainsString('Row 2, column 2', $html);

        $create = Request::create('GET', '/mark/presentations/' . $id . '/slides/create');
        $create->setRouteParams(['id' => (string) $id]);
        $createHtml = (new MarkSlideCreateAction($this->router))->handle($create)->getContent();

        self::assertStringContainsString('<option value="4x4"', $createHtml, 'A new slide may choose a grid.');
        self::assertStringNotContainsString('name="cells[', $createHtml, 'A new slide has no cells to render yet.');
    }

    /**
     * The form is four groups, and the cells are folded.
     *
     * The order is the reading order of the work: what the slide says, the
     * picture, the layout, then the cells. The fields do not move, so the
     * parser reads the same POST.
     */
    #[Test]
    public function theSlideFormStagesItsControls(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];
        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);
        $service->replaceSections($slideId, [
            $this->section(1, 1, 'heading', 'Three claims', 1, 2),
        ]);

        $request = Request::create('GET', '/mark/presentations/' . $id . '/slides/' . $slideId);
        $request->setRouteParams(['id' => (string) $id, 'slideId' => (string) $slideId]);
        $html = (new MarkSlideEditAction($this->router))->handle($request)->getContent();

        self::assertMatchesRegularExpression(
            '/data-tab="slide".*?data-tab="media".*?data-tab="layout".*?data-tab="cells"/s',
            $html,
            'The stages appear as Slide, Media, Layout and Cells.',
        );
        foreach (['slide' => 'Slide', 'media' => 'Media', 'layout' => 'Layout'] as $key => $title) {
            self::assertMatchesRegularExpression('/data-tab="' . $key . '"[^>]*>' . $title . '<\/button>/', $html);
        }

        self::assertStringContainsString('>Cells · 1 of 4 filled</button>', $html);
        self::assertMatchesRegularExpression(
            '/<button[^>]*class="m-tabs__btn m-tabs__btn--active"[^>]*id="tab-slide"/',
            $html,
            'An untouched form opens on Slide.',
        );
        self::assertMatchesRegularExpression(
            '/id="tab-cells"[^>]*aria-selected="false"/',
            $html,
            'The cells stay behind their tab until asked for.',
        );
        self::assertStringContainsString('data-mark-tabs', $html, 'The tab bar is the script\'s marker.');

        foreach (['slide', 'media', 'layout', 'cells'] as $key) {
            self::assertStringContainsString(
                'id="panel-' . $key . '"',
                $html,
                'The ' . $key . ' panel is in the document, so a page with no script still posts it.',
            );
        }
        self::assertStringContainsString('Row 1, column 1 · Heading · 2 columns', $html);
        self::assertStringContainsString('Row 2, column 2 · Empty', $html);
        self::assertStringContainsString('name="cells[1][1][kind]"', $html);
        self::assertStringContainsString('name="cells[2][2][background]"', $html, 'A folded cell keeps its fields.');
    }

    /**
     * A refused save opens the tab that holds the field it refused.
     *
     * `MarkSlideEditAction` re-renders with the posted cells and the errors,
     * so opening the Cells tab and every cell is what keeps the message and
     * the field it names in the same view.
     */
    #[Test]
    public function aRefusedSaveOpensTheStagedCells(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $response = (new MarkSlideEditAction($this->router))->handle($this->slidePost($id, $slideId, [
            'layout' => SlideLayout::Grid2x2->value,
            'cells' => [1 => [1 => [
                'kind' => 'text',
                'body' => 'Red is not a hex colour',
                'media' => '',
                'media_alt' => '',
                'row_span' => 1,
                'column_span' => 1,
                'background' => 'red',
            ]]],
        ]));

        self::assertSame(400, $response->getStatusCode());
        $html = $response->getContent();

        self::assertMatchesRegularExpression(
            '/class="m-tabs__btn m-tabs__btn--active"[^>]*id="tab-cells"/',
            $html,
            'The refused save opens the Cells tab.',
        );
        self::assertMatchesRegularExpression('/<details class="pra-section" open>/', $html, 'Every cell opens.');
        self::assertStringContainsString('#rrggbb', $html, 'The refused field keeps its message.');
    }

    /**
     * A refused field opens its own stage, not the last one.
     *
     * A slide's title opens Slide, a picture without alternative text opens
     * Media, a layout the store does not know opens Layout, and a refused cell
     * still opens Cells, on a grid slide as much as on an auto one.
     */
    #[Test]
    public function aRefusedFieldOpensItsOwnStage(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];
        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);

        $cases = [
            'slide' => ['title' => ''],
            'media' => ['media' => '/storage/uploads/a.jpg', 'media_alt' => ''],
            'layout' => ['layout' => 'diagonal'],
        ];

        foreach ($cases as $stage => $post) {
            $response = (new MarkSlideEditAction($this->router))->handle($this->slidePost($id, $slideId, $post));

            self::assertSame(400, $response->getStatusCode(), 'The ' . $stage . ' field is refused.');
            self::assertMatchesRegularExpression(
                '/class="m-tabs__btn m-tabs__btn--active"[^>]*id="tab-' . $stage . '"/',
                $response->getContent(),
                'The refused ' . $stage . ' field opens its own tab.',
            );
        }

        $html = (new MarkSlideEditAction($this->router))->handle($this->slidePost($id, $slideId, [
            'title' => '',
            'layout' => SlideLayout::Grid2x2->value,
        ]))->getContent();

        self::assertMatchesRegularExpression(
            '/class="m-tabs__btn m-tabs__btn--active"[^>]*id="tab-slide"/',
            $html,
            'A grid slide with a refused title opens Slide, not Cells.',
        );
        self::assertMatchesRegularExpression('/id="tab-cells"[^>]*aria-selected="false"/', $html);

        $html = (new MarkSlideEditAction($this->router))->handle($this->slidePost($id, $slideId, [
            'layout' => SlideLayout::Grid2x2->value,
            'cells' => [1 => [1 => ['kind' => 'text', 'body' => 'Body', 'background' => 'red']]],
        ]))->getContent();

        self::assertMatchesRegularExpression(
            '/class="m-tabs__btn m-tabs__btn--active"[^>]*id="tab-cells"/',
            $html,
            'A refused cell still opens Cells.',
        );
    }

    /**
     * The board an operator drags on.
     *
     * One box per stored section, one handle per edge, and a script that
     * writes the two span selects the POST already reads. The cells a section
     * covers stay placeholders, so the rectangle can be read against the
     * layout it sits in.
     */
    #[Test]
    public function theSpanMapLetsAnOperatorDragAnEdge(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];
        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);
        $service->replaceSections($slideId, [
            $this->section(1, 1, 'heading', 'Three claims', 1, 2),
        ]);

        $request = Request::create('GET', '/mark/presentations/' . $id . '/slides/' . $slideId);
        $request->setRouteParams(['id' => (string) $id, 'slideId' => (string) $slideId]);
        $html = (new MarkSlideEditAction($this->router))->handle($request)->getContent();

        self::assertStringContainsString('data-span-map data-rows="2" data-columns="2"', $html);
        self::assertStringContainsString('data-span-section', $html);
        self::assertStringContainsString('data-row="1" data-column="1" data-row-span="1" data-column-span="2"', $html);
        self::assertSame(1, substr_count($html, 'data-span-handle="row"'), 'A section has one bottom edge.');
        self::assertSame(1, substr_count($html, 'data-span-handle="column"'), 'A section has one right edge.');
        self::assertSame(2, substr_count($html, 'class="pra-map__cell"'), 'The cells under a 1 x 2 heading stay placeholders.');
        self::assertStringContainsString('data-span-status', $html);
        self::assertStringContainsString('role="status"', $html);
        self::assertSame(
            1,
            substr_count($html, 'name="cells[1][1][row_span]"'),
            'The handle writes the select the POST reads.',
        );

        $script = InlineJs::file('Modules/Presentations/Interfaces/HTTP/assets/scripts/slide-grid.js');

        self::assertNotSame('', $script, 'The installed slice ships the span script.');

        foreach ([
            '[data-span-map]',
            '[data-span-section]',
            '[data-span-handle]',
            'data-background-picker',
            'data-background-upload',
            'row_span',
            'column_span',
            'gridArea',
            'pointerdown',
            'setPointerCapture',
            'ArrowRight',
        ] as $needle) {
            self::assertStringContainsString($needle, $script, 'The script does not use ' . $needle . '.');
        }

        self::assertStringNotContainsString('import ', $script, 'The panel ships classic scripts, not modules.');
    }

    /**
     * A move is a placement in the same POST: the anchor changes, and the
     * kind, the words and the rectangle travel with it.
     */
    #[Test]
    public function aSectionMovesToTheCellItNames(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];
        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);
        $service->replaceSections($slideId, [
            $this->section(1, 1, 'heading', 'Moved, not retyped', 1, 2),
        ]);

        $response = (new MarkSlideEditAction($this->router))->handle($this->slidePost($id, $slideId, [
            'layout' => SlideLayout::Grid2x2->value,
            'cells' => [1 => [1 => [
                'kind' => 'heading',
                'body' => 'Moved, not retyped',
                'media' => '',
                'media_alt' => '',
                'row_span' => 1,
                'column_span' => 2,
                'move' => '2:1',
            ]]],
        ]));

        self::assertSame(302, $response->getStatusCode());

        $sections = $service->sections($slideId);

        self::assertCount(1, $sections);
        self::assertSame(
            [2, 1],
            [$sections[0]['grid_row'], $sections[0]['grid_column']],
            'The section reads at the cell it named.',
        );
        self::assertSame('Moved, not retyped', $sections[0]['body'], 'The words travel with the section.');
        self::assertSame(2, $sections[0]['column_span'], 'The rectangle travels with the section.');
    }

    #[Test]
    public function aMoveOntoACoveredCellIsRefused(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];
        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);
        $service->replaceSections($slideId, [
            $this->section(1, 1, 'text', 'Left', 1, 2),
            $this->section(2, 1, 'text', 'Right'),
        ]);

        $response = (new MarkSlideEditAction($this->router))->handle($this->slidePost($id, $slideId, [
            'layout' => SlideLayout::Grid2x2->value,
            'cells' => [
                1 => [1 => [
                    'kind' => 'text',
                    'body' => 'Left',
                    'media' => '',
                    'media_alt' => '',
                    'row_span' => 1,
                    'column_span' => 2,
                    'move' => '2:1',
                ]],
                2 => [1 => [
                    'kind' => 'text',
                    'body' => 'Right',
                    'media' => '',
                    'media_alt' => '',
                    'row_span' => 1,
                    'column_span' => 1,
                ]],
            ],
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Two sections cover row 2, column 1.', $response->getContent());
        self::assertSame(
            [[1, 1], [2, 1]],
            array_map(static fn (array $section): array => [$section['grid_row'], $section['grid_column']], $service->sections($slideId)),
            'A refused move leaves both sections where they were.',
        );
    }

    #[Test]
    public function aMoveOfASpanPastTheEdgeIsRefused(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];
        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);
        $service->replaceSections($slideId, [
            $this->section(1, 1, 'text', 'Wide', 1, 2),
        ]);

        $response = (new MarkSlideEditAction($this->router))->handle($this->slidePost($id, $slideId, [
            'layout' => SlideLayout::Grid2x2->value,
            'cells' => [1 => [1 => [
                'kind' => 'text',
                'body' => 'Wide',
                'media' => '',
                'media_alt' => '',
                'row_span' => 1,
                'column_span' => 2,
                'move' => '1:2',
            ]]],
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('span past the edge', $response->getContent());
        self::assertSame(
            [[1, 1]],
            array_map(static fn (array $section): array => [$section['grid_row'], $section['grid_column']], $service->sections($slideId)),
            'A rectangle that leaves the layout from its new cell is refused.',
        );
    }

    #[Test]
    public function aMoveOutsideTheLayoutIsRefused(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];
        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);
        $service->replaceSections($slideId, [
            $this->section(1, 1, 'heading', 'Stays here'),
        ]);

        $response = (new MarkSlideEditAction($this->router))->handle($this->slidePost($id, $slideId, [
            'layout' => SlideLayout::Grid2x2->value,
            'cells' => [1 => [1 => [
                'kind' => 'heading',
                'body' => 'Stays here',
                'media' => '',
                'media_alt' => '',
                'row_span' => 1,
                'column_span' => 1,
                'move' => '3:1',
            ]]],
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('cannot move outside the layout', $response->getContent());
        self::assertSame(
            [[1, 1]],
            array_map(static fn (array $section): array => [$section['grid_row'], $section['grid_column']], $service->sections($slideId)),
            'A target outside the layout changes nothing.',
        );
    }

    /**
     * A covered cell is a note naming its section, not an empty field set the
     * operator can fill into a second section on top of the first.
     */
    #[Test]
    public function coveredCellsRenderANoteInsteadOfAFieldSet(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];
        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);
        $service->replaceSections($slideId, [
            $this->section(1, 1, 'heading', 'All four', 2, 2),
        ]);

        $request = Request::create('GET', '/mark/presentations/' . $id . '/slides/' . $slideId);
        $request->setRouteParams(['id' => (string) $id, 'slideId' => (string) $slideId]);
        $html = (new MarkSlideEditAction($this->router))->handle($request)->getContent();

        self::assertSame(1, substr_count($html, '<summary>Row '), 'One section covers the grid and owns one field set.');
        self::assertSame(3, substr_count($html, 'data-covered-cell='), 'The three covered cells are notes.');
        self::assertStringContainsString('data-covered-cell="2:2"', $html);
        self::assertStringContainsString('covered by the section at row 1, column 1', $html);
        self::assertStringNotContainsString('name="cells[2][2][kind]"', $html, 'A covered cell carries no fields.');
        self::assertStringContainsString('<option value="2:2">Row 2, column 2</option>', $html, 'The anchor may move to a covered cell once it shrinks.');
    }

    #[Test]
    public function aBackgroundThatIsNotAColourIsRefused(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $response = (new MarkSlideEditAction($this->router))->handle($this->slidePost($id, $slideId, [
            'layout' => SlideLayout::Grid2x2->value,
            'cells' => [1 => [1 => [
                'kind' => 'text',
                'body' => 'Red is not a hex colour',
                'media' => '',
                'media_alt' => '',
                'row_span' => 1,
                'column_span' => 1,
                'background' => 'red',
            ]]],
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('#rrggbb', $response->getContent());
        self::assertSame([], $service->sections($slideId), 'A refused save writes no cell.');
    }

    #[Test]
    public function theLayoutAndItsSectionsAreStored(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        // The cells appear after the layout is saved once, so the store is in
        // the state the edit screen renders before the operator fills them.
        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);

        $response = (new MarkSlideEditAction($this->router))->handle($this->slidePost($id, $slideId, [
            'layout' => SlideLayout::Grid2x2->value,
            'cells' => [
                1 => [1 => [
                    'kind' => 'heading',
                    'body' => 'Three claims',
                    'media' => '',
                    'media_alt' => '',
                    'row_span' => 1,
                    'column_span' => 2,
                    'background' => '#F4D03F',
                    'background_image' => 'https://example.test/bg.jpg',
                ]],
                2 => [1 => [
                    'kind' => 'media',
                    'body' => '',
                    'media' => 'https://example.test/a.jpg',
                    'media_alt' => 'A hall',
                    'row_span' => 1,
                    'column_span' => 1,
                ]],
            ],
        ]));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('2x2', $service->findSlide($slideId)['layout']);

        $sections = $service->sections($slideId);

        self::assertSame([1, 2], array_column($sections, 'grid_row'), 'Both cells are stored in reading order.');
        self::assertSame('heading', $sections[0]['kind']);
        self::assertSame(2, $sections[0]['column_span'], 'The heading covers both columns.');
        self::assertSame('#f4d03f', $sections[0]['background'], 'A posted colour is stored lower case.');
        self::assertSame('https://example.test/bg.jpg', $sections[0]['background_image']);
        self::assertSame(1, $sections[1]['column_span']);
        self::assertSame('A hall', $sections[1]['media_alt']);
        self::assertSame('', $sections[1]['background'], 'A cell without a colour stores none.');
        self::assertSame('', $sections[1]['background_image'], 'A cell without a picture stores none.');
    }

    #[Test]
    public function aSpanOutsideThePostedLayoutIsRefused(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $response = (new MarkSlideEditAction($this->router))->handle($this->slidePost($id, $slideId, [
            'layout' => SlideLayout::Grid2x2->value,
            'cells' => [1 => [2 => [
                'kind' => 'text',
                'body' => 'Two columns from the last one',
                'media' => '',
                'media_alt' => '',
                'row_span' => 1,
                'column_span' => 2,
            ]]],
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('span past the edge', $response->getContent());
        self::assertSame([], $service->sections($slideId), 'A refused save writes no cell.');
    }

    #[Test]
    public function twoSectionsOverOneCellAreRefused(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $response = (new MarkSlideEditAction($this->router))->handle($this->slidePost($id, $slideId, [
            'layout' => SlideLayout::Grid2x2->value,
            'cells' => [
                1 => [1 => [
                    'kind' => 'text',
                    'body' => 'Two rows',
                    'media' => '',
                    'media_alt' => '',
                    'row_span' => 2,
                    'column_span' => 1,
                ]],
                2 => [1 => [
                    'kind' => 'text',
                    'body' => 'The cell below',
                    'media' => '',
                    'media_alt' => '',
                    'row_span' => 1,
                    'column_span' => 1,
                ]],
            ],
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Two sections cover row 2, column 1.', $response->getContent());
        self::assertSame([], $service->sections($slideId), 'A refused save writes no cell.');
    }

    #[Test]
    public function aSectionWithoutAKindIsRefused(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $response = (new MarkSlideEditAction($this->router))->handle($this->slidePost($id, $slideId, [
            'layout' => SlideLayout::Grid2x2->value,
            'cells' => [1 => [1 => ['kind' => '', 'body' => 'Words without a kind', 'media' => '', 'media_alt' => '']]],
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('needs a kind', $response->getContent());
        self::assertSame([], $service->sections($slideId), 'A refused save writes no cell.');
    }

    #[Test]
    public function aSectionOutsideThePostedLayoutIsDroppedAndReported(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];

        $this->setLayout($service, $slideId, SlideLayout::Grid3x3);
        $service->replaceSections($slideId, [
            $this->section(1, 1, 'heading', 'Kept'),
            $this->section(3, 3, 'text', 'Outside the smaller grid'),
        ]);

        $response = (new MarkSlideEditAction($this->router))->handle($this->slidePost($id, $slideId, [
            'layout' => SlideLayout::Grid2x2->value,
            'cells' => [1 => [1 => ['kind' => 'heading', 'body' => 'Kept', 'media' => '', 'media_alt' => '']]],
        ]));

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('dropped%3A%201', (string) $response->getHeader('Location'), 'The toast names the loss.');
        self::assertSame(
            [[1, 1]],
            array_map(static fn (array $section): array => [$section['grid_row'], $section['grid_column']], $service->sections($slideId)),
            'The cell outside the 2 x 2 is gone and the one inside stayed.',
        );
    }

    #[Test]
    public function switchingToAutoKeepsTheCellsDormant(): void
    {
        // Published, because the test reads the deck page to prove that `auto`
        // keeps today's markup and that the return renders the cells again.
        $id = $this->deck('published');
        $service = new PresentationService();
        $slideId = (int) $service->slides($id)[0]['id'];
        $action = new MarkSlideEditAction($this->router);

        $this->setLayout($service, $slideId, SlideLayout::Grid2x2);
        $service->replaceSections($slideId, [
            $this->section(1, 1, 'heading', 'One'),
            $this->section(1, 2, 'text', 'Two'),
            $this->section(2, 1, 'quote', 'Three'),
            $this->section(2, 2, 'text', 'Four'),
        ]);

        // The auto form renders no cells, so this is exactly what it posts.
        $auto = $action->handle($this->slidePost($id, $slideId, ['layout' => SlideLayout::Auto->value]));

        self::assertSame(302, $auto->getStatusCode());
        self::assertSame('auto', $service->findSlide($slideId)['layout']);
        self::assertCount(4, $service->sections($slideId), 'The cells are dormant, not deleted.');
        // The sheet is inlined in the page, so the assertion names the markup
        // and not the class the stylesheet also spells.
        self::assertStringNotContainsString(
            'class="pr-slide__grid',
            $this->deckPage($id),
            'Auto renders today\'s markup.',
        );

        $grid = $action->handle($this->slidePost($id, $slideId, ['layout' => SlideLayout::Grid2x2->value]));

        self::assertSame(302, $grid->getStatusCode());
        self::assertCount(4, $service->sections($slideId), 'Returning to the grid keeps them.');
        self::assertStringContainsString('class="pr-slide__grid pr-grid--2x2"', $this->deckPage($id));
    }

    /**
     * A POST to the order route, as the table's script builds it.
     */
    private static function orderRequest(int $id, string $order): Request
    {
        $request = Request::create('POST', '/mark/presentations/' . $id . '/order', [], [
            'order' => $order,
        ]);
        $request->setRouteParams(['id' => (string) $id]);

        return $request;
    }

    /**
     * A deck write drops the two pages a deck appears on, and nothing else.
     *
     * Deleting the entries is PageCache's own answer, proved against a cache
     * this suite does not own. What belongs to this module is the list and
     * the fact that every write names it: a slide save that forgot
     * `PresentationPageCache::invalidate()` would keep serving a landing band
     * the panel has already changed, and one that called `flush()` would cost
     * every other page its render.
     */
    #[Test]
    public function aWriteInvalidatesThePagesItChanges(): void
    {
        self::assertSame(
            ['/', '/prezentacie'],
            PresentationPageCache::paths(),
            'A deck write changes the landing band and the deck pages, and no other page.',
        );

        $writes = [
            'MarkPresentationCreateAction.php',
            'MarkPresentationEditAction.php',
            'MarkPresentationDeleteAction.php',
            'MarkPresentationHeroAction.php',
            'MarkSlideCreateAction.php',
            'MarkSlideEditAction.php',
            'MarkSlideMoveAction.php',
            'MarkSlideDeleteAction.php',
            'MarkSlideOrderAction.php',
        ];

        foreach ($writes as $file) {
            $source = (string) file_get_contents(
                APP_BASE_PATH . '/modules/Presentations/Interfaces/HTTP/Actions/' . $file,
            );

            self::assertStringContainsString(
                'PresentationPageCache::invalidate()',
                $source,
                $file . ' changes the deck set without invalidating the pages it changes.',
            );
            self::assertStringNotContainsString(
                'flush()',
                $source,
                $file . ' flushes the whole page cache; a deck write names its two pages.',
            );
        }
    }

    #[Test]
    public function theStoreKeepsTheMonoMotionOption(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $deck = $service->find($id);
        self::assertNotNull($deck);
        self::assertFalse($deck['mono_motion'], 'A deck starts without the mono motion.');

        $service->update($id, array_merge(self::deckData($deck), ['mono_motion' => '1']));
        $deck = $service->find($id);
        self::assertNotNull($deck);
        self::assertTrue($deck['mono_motion'], 'The panel can turn the option on.');
    }

    /**
     * A deck's motion and its clock are the panel's to choose, and a value
     * outside either list is refused rather than coerced: a typo that became
     * `none` would be a deck that silently stopped moving.
     */
    #[Test]
    public function theDeckFormSavesItsTransitionAndItsAutoplay(): void
    {
        $service = new PresentationService();
        $slug = 'test-motion-' . bin2hex(random_bytes(5));
        $id = $service->create([
            'locale' => 'sk_SK',
            'slug' => $slug,
            'title' => 'Motion deck ' . $slug,
            'eyebrow' => 'Eyebrow',
            'summary' => 'Summary',
            'cta_label' => 'Open',
            'hero_media' => '',
            'status' => 'draft',
            'transition' => 'fade',
            'autoplay' => '8',
        ]);
        $this->ids[] = $id;

        $deck = $service->find($id);
        self::assertNotNull($deck);
        self::assertSame('fade', $deck['transition'], 'The panel can choose a crossfade.');
        self::assertSame(8, $deck['autoplay'], 'The panel can set a clock.');

        $service->update($id, array_merge(self::deckData($deck), [
            'transition' => 'rise',
            'autoplay' => '12',
        ]));
        $deck = $service->find($id);
        self::assertNotNull($deck);
        self::assertSame('rise', $deck['transition']);
        self::assertSame(12, $deck['autoplay']);

        ['data' => $data, 'errors' => $errors] = PresentationMarkUi::deckRequest(
            Request::create('POST', '/mark/presentations/' . $id, [], [
                'locale' => 'sk_SK',
                'title' => 'Motion deck',
                'transition' => 'none',
                'autoplay' => '0',
            ]),
        );

        self::assertSame([], $errors);
        self::assertSame('none', $data['transition'], 'The form reads the motion it was given.');
        self::assertSame('0', $data['autoplay']);

        foreach (['spin', '2'] as $wrong) {
            ['errors' => $refused] = PresentationMarkUi::deckRequest(
                Request::create('POST', '/mark/presentations/' . $id, [], [
                    'locale' => 'sk_SK',
                    'title' => 'Motion deck',
                    'transition' => $wrong,
                    'autoplay' => $wrong,
                ]),
            );

            self::assertNotSame([], $refused, $wrong . ' is neither a motion nor an interval.');
        }

        $request = Request::create('POST', '/mark/presentations/' . $id, [], [
            'locale' => 'sk_SK',
            'title' => 'Motion deck ' . $slug,
            'slug' => $slug,
            'transition' => 'spin',
        ]);
        $request->setRouteParams(['id' => (string) $id]);
        $response = (new MarkPresentationEditAction($this->router))->handle($request);

        self::assertSame(400, $response->getStatusCode(), 'A refused save answers the form.');
        self::assertStringContainsString('none, fade or rise', (string) $response->getContent());

        $unchanged = $service->find($id);
        self::assertNotNull($unchanged);
        self::assertSame('rise', $unchanged['transition'], 'A refused save changes nothing.');
        self::assertSame(12, $unchanged['autoplay']);

        $html = PresentationMarkUi::deckForm($deck, self::deckData($deck), [], 'sk_SK', $this->router);

        self::assertStringContainsString('name="transition"', $html, 'The deck form offers the motion.');
        self::assertStringContainsString('name="autoplay"', $html, 'The deck form offers the clock.');
        self::assertStringContainsString('<option value="rise" selected>', $html);
        self::assertStringContainsString('value="12"', $html);
    }

    #[Test]
    public function oneDeckIsTheHeroPerLocale(): void
    {
        $first = $this->deck('published');
        $second = $this->deck('published');
        $service = new PresentationService();

        $service->setHero($first, true);
        self::assertSame($first, $service->hero('sk_SK')['presentation']['id'] ?? null);

        $service->setHero($second, true);
        $hero = $service->hero('sk_SK');

        self::assertNotNull($hero);
        self::assertSame($second, $hero['presentation']['id'], 'A second flag clears the first.');
        self::assertSame('Slide one', $hero['slide']['title'], 'The hero reads the first slide of the deck.');

        $service->setHero($second, false);
        self::assertNull($service->hero('sk_SK'), 'Unflagging leaves the locale without a hero.');
    }

    #[Test]
    public function theCopyIsChosenByCanonicalCode(): void
    {
        $slovak = PresentationMarkUi::language('sk_SK');
        $english = PresentationMarkUi::language(ContentLocaleServices::mapper()->locales()[1]);

        self::assertSame($slovak, ContentLocaleServices::mapper()->languageCode('sk_SK'));
        self::assertNotSame($slovak, $english);
    }

    #[Test]
    public function theStoreKeepsTheSplitOption(): void
    {
        $id = $this->deck('draft');
        $service = new PresentationService();
        $deck = $service->find($id);

        self::assertNotNull($deck);
        self::assertTrue($deck['split'], 'A deck starts split.');

        $service->update($id, array_merge(self::deckData($deck), ['split' => '0']));
        $deck = $service->find($id);

        self::assertNotNull($deck);
        self::assertFalse($deck['split'], 'The panel can stack the columns.');

        $form = PresentationMarkUi::deckForm($deck, self::deckData($deck), [], 'sk_SK', $this->router);

        self::assertStringContainsString('Split layout', $form, 'The panel names the setting.');
        self::assertStringContainsString('Off stacks the title over the body.', $form, 'The hint says what off means.');
        self::assertStringContainsString('name="split" value="0"', $form, 'The hidden field posts the stack.');
        self::assertStringNotContainsString('name="split" value="1" checked', $form, 'A stacked deck unchecks the box.');

        $service->update($id, array_merge(self::deckData($deck), ['split' => '1']));
        $deck = $service->find($id);

        self::assertNotNull($deck);
        self::assertTrue($deck['split'], 'The panel can split the columns again.');

        $data = self::deckData($deck);
        unset($data['split']);
        $service->update($id, $data);
        $deck = $service->find($id);

        self::assertNotNull($deck);
        self::assertTrue($deck['split'], 'A missing value reads on, so a row written before the column is split.');

        $checked = PresentationMarkUi::deckForm($deck, self::deckData($deck), [], 'sk_SK', $this->router);

        self::assertStringContainsString('name="split" value="1" checked', $checked, 'The split is the box the form starts checked.');
    }

    #[Test]
    public function theSchemaAddsTheSplitColumnToAnOlderDatabase(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec(
            "CREATE TABLE presentations (\n"
            . "    id INTEGER PRIMARY KEY AUTOINCREMENT,\n"
            . "    locale VARCHAR(10) NOT NULL,\n"
            . "    slug VARCHAR(120) NOT NULL,\n"
            . "    title VARCHAR(200) NOT NULL,\n"
            . "    eyebrow VARCHAR(120) NOT NULL DEFAULT '',\n"
            . "    summary VARCHAR(400) NOT NULL DEFAULT '',\n"
            . "    cta_label VARCHAR(80) NOT NULL DEFAULT '',\n"
            . "    hero_media VARCHAR(300) NOT NULL DEFAULT '',\n"
            . "    is_hero INTEGER NOT NULL DEFAULT 0,\n"
            . "    mono_motion INTEGER NOT NULL DEFAULT 0,\n"
            . "    transition VARCHAR(10) NOT NULL DEFAULT 'none',\n"
            . "    autoplay INTEGER NOT NULL DEFAULT 0,\n"
            . "    status VARCHAR(20) NOT NULL DEFAULT 'draft',\n"
            . "    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,\n"
            . "    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,\n"
            . "    UNIQUE (locale, slug)\n"
            . ')',
        );

        PresentationsSchema::install($pdo);
        PresentationsSchema::install($pdo);

        $statement = $pdo->query('PRAGMA table_info(presentations)');
        self::assertNotFalse($statement);
        $columns = array_column($statement->fetchAll(\PDO::FETCH_ASSOC), 'name');

        self::assertContains('split', $columns, 'The conditional ALTER adds the split to an older table.');
    }

    #[Test]
    public function theSchemaAddsTheSpanColumnsToAnOlderSectionTable(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec(
            "CREATE TABLE presentation_slide_sections (\n"
            . "    id INTEGER PRIMARY KEY AUTOINCREMENT,\n"
            . "    slide_id INTEGER NOT NULL,\n"
            . "    grid_row INTEGER NOT NULL,\n"
            . "    grid_column INTEGER NOT NULL,\n"
            . "    kind VARCHAR(10) NOT NULL,\n"
            . "    body TEXT NOT NULL DEFAULT '',\n"
            . "    media VARCHAR(300) NOT NULL DEFAULT '',\n"
            . "    media_alt VARCHAR(200) NOT NULL DEFAULT '',\n"
            . "    UNIQUE (slide_id, grid_row, grid_column)\n"
            . ')',
        );
        $pdo->exec(
            "INSERT INTO presentation_slide_sections (slide_id, grid_row, grid_column, kind)
             VALUES (1, 1, 1, 'text')",
        );

        PresentationsSchema::install($pdo);
        PresentationsSchema::install($pdo);

        $statement = $pdo->query('PRAGMA table_info(presentation_slide_sections)');
        self::assertNotFalse($statement);
        $columns = array_column($statement->fetchAll(\PDO::FETCH_ASSOC), 'name');

        self::assertContains('row_span', $columns, 'An older section table gains its row span.');
        self::assertContains('column_span', $columns, 'An older section table gains its column span.');

        $stored = $pdo->query('SELECT row_span, column_span FROM presentation_slide_sections')->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($stored);
        self::assertSame(1, (int) $stored['row_span'], 'A stored section keeps the one cell it had.');
        self::assertSame(1, (int) $stored['column_span']);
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
    private function section(
        int $row,
        int $column,
        string $kind,
        string $body,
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
            'kind' => $kind,
            'body' => $body,
            'media' => '',
            'media_alt' => '',
            'background' => $background,
            'background_image' => $backgroundImage,
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function slidePost(int $id, int $slideId, array $body): Request
    {
        $request = Request::create('POST', '/mark/presentations/' . $id . '/slides/' . $slideId, [], $body + [
            'eyebrow' => '01',
            'title' => 'Slide one',
            'body' => 'One sentence.',
            'media' => '',
            'media_alt' => '',
            'tone' => 'dark',
            'notes' => '',
            'layout' => SlideLayout::Auto->value,
        ]);
        $request->setRouteParams(['id' => (string) $id, 'slideId' => (string) $slideId]);

        return $request;
    }

    /**
     * A request whose route parameters are already resolved, as a handler sees
     * them.
     *
     * @param array<string, string> $params
     */
    /**
     * A posted upload as PHP stages one: the bytes in a file on disk and the
     * `$_FILES` entry that names it. The action accepts a real file, which is
     * how a test hands over what a browser staged.
     *
     * @return array<string, mixed>
     */
    private function upload(string $bytes, string $name = 'deck.md'): array
    {
        $path = tempnam(sys_get_temp_dir(), 'deck-upload-');
        self::assertIsString($path);
        file_put_contents($path, $bytes);
        $this->uploaded[] = $path;

        return [
            'name' => $name,
            'tmp_name' => $path,
            'error' => UPLOAD_ERR_OK,
            'size' => strlen($bytes),
        ];
    }

    private static function routeRequest(string $method, string $path, array $params): Request
    {
        $request = Request::create($method, $path);
        $request->setRouteParams($params);

        return $request;
    }

    /**
     * One document, one shell: the shape the layout owns and a screen may not
     * repeat.
     */
    private static function assertOneShell(string $html, string $label): void
    {
        self::assertSame(1, substr_count($html, '<!DOCTYPE html>'), $label . ' renders one document.');
        self::assertSame(1, substr_count($html, 'class="layout-sidebar"'), $label . ' renders one sidebar.');
        self::assertSame(1, substr_count($html, '<main class="layout-page"'), $label . ' renders one main column.');
        self::assertSame(1, substr_count($html, 'class="cba-wrap"'), $label . ' renders one content wrap.');
    }

    private function deckPage(int $id): string
    {
        $deck = (new PresentationService())->find($id);
        self::assertNotNull($deck);

        $kernel = new Kernel(new Router([APP_BASE_PATH . '/src/Modules']));
        $response = $kernel->handle(Request::create('GET', '/prezentacie/' . $deck['slug']));

        self::assertSame(200, $response->getStatusCode());

        return $response->getContent();
    }

    /**
     * @param array<string, mixed> $deck
     *
     * @return array<string, string>
     */
    private static function deckData(array $deck): array
    {
        return [
            'locale' => $deck['locale'],
            'slug' => $deck['slug'],
            'title' => $deck['title'],
            'eyebrow' => $deck['eyebrow'],
            'summary' => $deck['summary'],
            'cta_label' => $deck['cta_label'],
            'hero_media' => $deck['hero_media'],
            'mono_motion' => $deck['mono_motion'] ? '1' : '0',
            'split' => $deck['split'] ? '1' : '0',
            'transition' => (string) $deck['transition'],
            'autoplay' => (string) $deck['autoplay'],
            'status' => $deck['status'],
        ];
    }

    private function deck(string $status): int
    {
        $slug = 'test-admin-' . bin2hex(random_bytes(5));
        $service = new PresentationService();
        $id = $service->create([
            'locale' => 'sk_SK',
            'slug' => $slug,
            'title' => 'Admin deck ' . $slug,
            'eyebrow' => 'Eyebrow',
            'summary' => 'Summary',
            'cta_label' => 'Open',
            'hero_media' => '',
            'status' => $status,
        ]);
        $this->ids[] = $id;

        foreach (['Slide one', 'Slide two'] as $title) {
            $service->addSlide($id, [
                'eyebrow' => '',
                'title' => $title,
                'body' => 'One sentence.',
                'media' => '',
                'media_alt' => '',
                'tone' => 'dark',
                'notes' => '',
            ]);
        }

        return $id;
    }

    private function slides(int $id): string
    {
        $service = new PresentationService();
        $deck = $service->find($id);
        self::assertNotNull($deck);

        return PresentationMarkUi::slides($deck, $service->slides($id), 'sk_SK', $this->router);
    }
}
