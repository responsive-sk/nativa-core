<?php

declare(strict_types = 1);

namespace Modules\Glossary\Tests;

use Modules\Glossary\Application\Services\GlossaryCatalog;
use Modules\Glossary\Application\Services\GlossaryUrl;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * GlossaryCatalogTest — a term, its alias, its pair and its address.
 *
 * The fixture is a temporary directory the test writes and removes itself:
 * the glossary's real corpus (`storage/glossary/`) is content an operator
 * edits, and a test that asserted its size would fail on the day someone adds
 * a sixth term.
 *
 * The suite skips rather than fails on a kernel-only tree: Glossary is a
 * module, and this file lives beside the code it covers.
 */
final class GlossaryCatalogTest extends TestCase
{
    /** Temporary root the test owns. */
    private string $root;

    protected function setUp(): void
    {
        if (!is_dir(APP_BASE_PATH . '/src/Modules/Glossary')) {
            $this->markTestSkipped('Glossary is not installed — the catalog is a Glossary service.');
        }

        $this->root = sys_get_temp_dir() . '/glossary-test-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (!isset($this->root) || !is_dir($this->root)) {
            return;
        }

        foreach (glob($this->root . '/*.md') ?: [] as $file) {
            unlink($file);
        }

        foreach (glob($this->root . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
            foreach (glob($directory . '/*.md') ?: [] as $file) {
                unlink($file);
            }

            rmdir($directory);
        }

        rmdir($this->root);
    }

    #[Test]
    public function aTermIsReadWithItsAliasesAndItsPair(): void
    {
        $this->write('taxonomia.md', "---\nterm: \"Taxonómia\"\naliases: [\"triedenie\"]\ntranslation: \"taxonomy\"\n---\n\nPrvá definícia.\n");

        $catalog = new GlossaryCatalog($this->root);
        $term = $catalog->find('sk_SK', 'taxonomia');

        self::assertNotNull($term);
        self::assertSame('Taxonómia', $term->term);
        self::assertSame('Prvá definícia.', $term->definition);
        self::assertSame(['triedenie'], $term->aliases);
        self::assertSame('taxonomy', $term->translation);
    }

    #[Test]
    public function anAliasResolvesToTheTermAndADiacriticIsNotA404(): void
    {
        $this->write('taxonomia.md', "---\nterm: \"Taxonómia\"\naliases: [\"triedenie\"]\n---\n\nPrvá definícia.\n");

        $catalog = new GlossaryCatalog($this->root);

        self::assertNotNull($catalog->find('sk_SK', 'triedenie'));
        self::assertNotNull($catalog->find('sk_SK', 'taxonómia'));
        self::assertNull($catalog->find('sk_SK', 'nieco-ine'));
    }

    #[Test]
    public function theEnglishTermsLiveInTheirOwnDirectory(): void
    {
        $this->write('taxonomia.md', "---\nterm: \"Taxonómia\"\ntranslation: \"taxonomy\"\n---\n\nPrvá definícia.\n");
        $this->write('en/taxonomy.md', "---\nterm: \"Taxonomy\"\ntranslation: \"taxonomia\"\n---\n\nFirst definition.\n");

        $catalog = new GlossaryCatalog($this->root);
        $slovak = $catalog->find('sk_SK', 'taxonomia');

        self::assertNotNull($slovak);
        self::assertSame('Taxonomy', $catalog->find('en_US', 'taxonomy')?->term);

        $paired = $catalog->translation($slovak, GlossaryUrl::language(GlossaryUrl::ENGLISH_PATH));

        self::assertNotNull($paired);
        self::assertSame('taxonomy', $paired->slug);
    }

    #[Test]
    public function aMissingDirectoryIsAnEmptyGlossaryRatherThanAnError(): void
    {
        $catalog = new GlossaryCatalog($this->root . '/absent');

        self::assertSame([], $catalog->all('sk_SK'));
        self::assertNull($catalog->find('sk_SK', 'cokolvek'));
    }

    #[Test]
    public function theTwoLanguagesAnswerOnTheirOwnPaths(): void
    {
        self::assertSame(GlossaryUrl::SLOVAK_PATH . '/taxonomia', GlossaryUrl::term(GlossaryUrl::language(GlossaryUrl::SLOVAK_PATH), 'taxonomia'));
        self::assertSame('/en' . GlossaryUrl::ENGLISH_PATH . '/taxonomy', GlossaryUrl::term(GlossaryUrl::language(GlossaryUrl::ENGLISH_PATH), 'taxonomy'));
        self::assertSame(GlossaryUrl::SLOVAK_PATH, GlossaryUrl::index(GlossaryUrl::language(GlossaryUrl::SLOVAK_PATH)));
        self::assertSame('/en' . GlossaryUrl::ENGLISH_PATH, GlossaryUrl::index(GlossaryUrl::language(GlossaryUrl::ENGLISH_PATH)));
    }

    private function write(string $relative, string $contents): void
    {
        $path = $this->root . '/' . $relative;
        $directory = dirname($path);

        if (!is_dir($directory)) {
            mkdir($directory, 0o775, true);
        }

        file_put_contents($path, $contents);
    }
}
