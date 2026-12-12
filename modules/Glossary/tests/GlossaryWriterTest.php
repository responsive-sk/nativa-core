<?php

declare(strict_types = 1);

namespace Modules\Glossary\Tests;

use Modules\Glossary\Application\Services\GlossaryCatalog;
use Modules\Glossary\Application\Services\GlossaryWriter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * GlossaryWriterTest — what the panel writes is what the catalog reads.
 *
 * The fixture is a temporary root: the writer is the panel's half of the
 * glossary, and a test that wrote into `storage/glossary/` would edit the
 * site's own content.
 */
final class GlossaryWriterTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        if (!is_dir(APP_BASE_PATH . '/src/Modules/Glossary')) {
            $this->markTestSkipped('Glossary is not installed — the writer is a Glossary service.');
        }

        $this->root = sys_get_temp_dir() . '/glossary-writer-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        if (!isset($this->root) || !is_dir($this->root)) {
            return;
        }

        foreach (glob($this->root . '/*.md') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->root);
    }

    #[Test]
    public function aSavedTermIsReadBackWithItsAliasesAndPair(): void
    {
        $catalog = new GlossaryCatalog($this->root);
        $writer = new GlossaryWriter($catalog);

        $saved = $writer->save('sk_SK', [
            'slug' => 'modul',
            'term' => 'Modul',
            'body' => "Prvá veta.\nDruhá veta.",
            'aliases' => ['moduly', 'module'],
            'translation' => 'module',
        ]);

        self::assertSame('modul', $saved);

        $term = $catalog->find('sk_SK', 'modul');

        self::assertNotNull($term);
        self::assertSame('Modul', $term->term);
        self::assertSame(['moduly', 'module'], $term->aliases);
        self::assertSame('module', $term->translation);
        self::assertStringContainsString('Prvá veta.', $term->body);
    }

    #[Test]
    public function aSlugThatIsNotAFileNameIsRefused(): void
    {
        $writer = new GlossaryWriter(new GlossaryCatalog($this->root));

        self::assertNull($writer->save('sk_SK', [
            'slug' => '../escape',
            'term' => 'X',
            'body' => 'Y',
            'aliases' => [],
            'translation' => '',
        ]));
    }

    #[Test]
    public function aTermWithNoNameOrDefinitionIsRefused(): void
    {
        $writer = new GlossaryWriter(new GlossaryCatalog($this->root));

        self::assertNull($writer->save('sk_SK', [
            'slug' => 'prazdny',
            'term' => ' ',
            'body' => 'Definícia.',
            'aliases' => [],
            'translation' => '',
        ]));

        self::assertNull($writer->save('sk_SK', [
            'slug' => 'prazdny',
            'term' => 'Prázdny',
            'body' => ' ',
            'aliases' => [],
            'translation' => '',
        ]));
    }

    #[Test]
    public function aTakenSlugIsReportedExceptForTheTermItself(): void
    {
        $catalog = new GlossaryCatalog($this->root);
        $writer = new GlossaryWriter($catalog);

        $writer->save('sk_SK', [
            'slug' => 'modul',
            'term' => 'Modul',
            'body' => 'Definícia.',
            'aliases' => [],
            'translation' => '',
        ]);

        self::assertTrue($writer->taken('sk_SK', 'modul'));
        self::assertFalse($writer->taken('sk_SK', 'modul', 'modul'));
        self::assertTrue($writer->taken('sk_SK', 'modul', 'ine'));
    }

    #[Test]
    public function deleteRemovesTheFileAndAnAbsentFileIsNotAnError(): void
    {
        $catalog = new GlossaryCatalog($this->root);
        $writer = new GlossaryWriter($catalog);

        $writer->save('sk_SK', [
            'slug' => 'modul',
            'term' => 'Modul',
            'body' => 'Definícia.',
            'aliases' => [],
            'translation' => '',
        ]);

        self::assertTrue($writer->delete('sk_SK', 'modul'));
        self::assertNull($catalog->find('sk_SK', 'modul'));
        self::assertTrue($writer->delete('sk_SK', 'modul'));
    }
}
