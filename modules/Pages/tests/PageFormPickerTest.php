<?php

declare(strict_types = 1);

namespace Modules\Pages\Tests;

use Modules\Cardboard\Domain\Contracts\FieldChoices;
use Modules\Cardboard\Infrastructure\Registry\FieldChoiceRegistry;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Kernel\Contracts\RouterInterface;
use Modules\Pages\Application\Services\PageCrudService;
use Modules\Pages\Interfaces\HTTP\Actions\PagesCreateAction;
use Modules\Pages\Interfaces\HTTP\Actions\PagesEditAction;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\AuditDatabase;

/**
 * PageFormPickerTest — the embedded-form field is a picker, or the old input.
 *
 * The editor asked for a form slug from memory, so embedding a form meant
 * leaving the page, reading `/mark/forms`, coming back and typing a word that
 * had to match exactly. The picker answers from the module that owns the
 * definitions, through Cardboard, because Pages importing Forms would close
 * the cycle Forms already has on Pages.
 *
 * The sources are fixed here on purpose: this file pins the CONTROL, and the
 * Forms side's own labels are its module's business.
 */
final class PageFormPickerTest extends TestCase
{
    use AuditDatabase;

    private RouterInterface $router;

    /** @var list<string> */
    private array $slugs = [];

    /** Did setUp() get far enough to leave state behind? */
    private bool $installed = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->installed = is_dir(APP_BASE_PATH . '/src/Modules/Pages')
            && is_dir(APP_BASE_PATH . '/src/Modules/Cardboard');

        if (!$this->installed) {
            // PHPUnit runs tearDown() after a skipped setUp(), so the flag
            // above is what keeps the cleanup off a class the tree lacks.
            $this->markTestSkipped('Pages or Cardboard is not installed.');
        }

        $this->useAuditDatabase();

        $this->router = new class implements RouterInterface {
            public function match(Request $request): ?array
            {
                return null;
            }

            public function url(string $name, array $params = []): string
            {
                return match ($name) {
                    'pages.index' => '/mark/pages',
                    'pages.create' => '/mark/pages/create',
                    'pages.edit' => '/mark/pages/' . (string) ($params['slug'] ?? '') . '/edit',
                    default => '/mark/stub/' . $name,
                };
            }
        };
    }

    protected function tearDown(): void
    {
        if (!$this->installed) {
            parent::tearDown();

            return;
        }

        FieldChoiceRegistry::setSources(null);

        foreach ($this->slugs as $slug) {
            $file = APP_BASE_PATH . '/storage/pages/' . $slug . '.md';

            if (is_file($file)) {
                unlink($file);
            }
        }

        $this->releaseAuditDatabase();

        parent::tearDown();
    }

    #[Test]
    public function theEditorPicksFromTheFormDefinitions(): void
    {
        $this->useSources([['value' => 'contact', 'label' => 'Kontaktný formulár (contact)']]);

        $slug = $this->create(['form' => 'contact']);

        $html = $this->open($slug);

        self::assertStringContainsString(
            '<select id="form" name="form"><option value="">None</option>',
            $html,
            'The field is a select with None as an explicit answer.',
        );
        self::assertStringContainsString(
            '<option value="contact" selected>Kontaktný formulár (contact)</option>',
            $html,
            'The page\'s own form is the selected option.',
        );
        self::assertStringNotContainsString(
            'placeholder="contact" maxlength="80"',
            $html,
            'The free-text slug field is gone once a source answers.',
        );
    }

    #[Test]
    public function theCreateFormOffersTheSamePicker(): void
    {
        $this->useSources([['value' => 'contact', 'label' => 'Kontaktný formulár (contact)']]);

        $response = (new PagesCreateAction($this->router))->handle(
            Request::create('GET', '/mark/pages/create', ['locale' => 'sk'], []),
        );

        self::assertSame(200, $response->getStatusCode());

        $html = $response->getContent();

        self::assertStringContainsString('<select id="form" name="form">', $html);
        self::assertStringContainsString('<option value="contact">Kontaktný formulár (contact)</option>', $html);
    }

    #[Test]
    public function aSlugTheListNoLongerCarriesStaysSelected(): void
    {
        $this->useSources([['value' => 'contact', 'label' => 'Kontaktný formulár (contact)']]);

        $slug = $this->create(['form' => 'stary-formular']);

        $html = $this->open($slug);

        self::assertStringContainsString(
            '<option value="stary-formular" selected>stary-formular (not in this locale)</option>',
            $html,
            'A slug the locale no longer defines must not be dropped by an unrelated save.',
        );
    }

    #[Test]
    public function withoutASourceTheFieldStaysATextInput(): void
    {
        FieldChoiceRegistry::setSources([]);

        $slug = $this->create(['form' => 'contact']);

        $html = $this->open($slug);

        self::assertStringContainsString(
            'name="form" value="contact"',
            $html,
            'With nothing answering the picker, a page still edits its form slug.',
        );
        self::assertStringNotContainsString('<select id="form"', $html);
    }

    /**
     * @param array<string, string> $extra
     */
    private function create(array $extra): string
    {
        $slug = 'zz-page-picker-' . bin2hex(random_bytes(4));
        $this->slugs[] = $slug;

        $status = (new PagesCreateAction($this->router))->handle(
            self::request('POST', $extra + [
                'title' => 'Page picker case',
                'slug' => $slug,
                'body' => 'Body',
                'published' => '1',
            ]),
        )->getStatusCode();

        self::assertSame(302, $status, 'The fixture page has to exist before the editor opens.');
        self::assertNotNull((new PageCrudService())->find($slug, 'sk_SK'));

        return $slug;
    }

    private function open(string $slug): string
    {
        $response = (new PagesEditAction($this->router))->handle(
            self::request('GET', [], $slug),
        );

        self::assertSame(200, $response->getStatusCode());

        return $response->getContent();
    }

    /**
     * @param list<array{value: string, label: string}> $choices
     */
    private function useSources(array $choices): void
    {
        FieldChoiceRegistry::setSources([
            new class ($choices) implements FieldChoices {
                /**
                 * @param list<array{value: string, label: string}> $choices
                 */
                public function __construct(private readonly array $choices)
                {
                }

                public function field(): string
                {
                    return 'form';
                }

                public function choices(string $locale): array
                {
                    return $this->choices;
                }
            },
        ]);
    }

    /**
     * @param array<string, string> $body
     */
    private static function request(string $method, array $body, ?string $slug = null): Request
    {
        $request = Request::create($method, '/mark/pages', ['locale' => 'sk'], $body);
        $request->setAttribute('locale', 'sk_SK');

        if (null !== $slug) {
            $request->setRouteParams(['slug' => $slug]);
        }

        return $request;
    }
}
