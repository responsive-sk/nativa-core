<?php

declare(strict_types = 1);

namespace Modules\Glossary\Tests;

use Modules\Glossary\Application\Services\GlossaryCatalog;
use Modules\Glossary\Application\Services\TermLinker;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * TermLinkerTest — first mention only, and never inside something that is not
 * prose.
 *
 * The fixture is a temporary glossary: the real corpus is content an operator
 * edits, and a test that counted its terms would fail the day a term is added.
 */
final class TermLinkerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        if (!is_dir(APP_BASE_PATH . '/src/Modules/Glossary')) {
            $this->markTestSkipped('Glossary is not installed — the linker is a Glossary service.');
        }

        $this->root = sys_get_temp_dir() . '/glossary-linker-' . bin2hex(random_bytes(6));
        $this->write('modul.md', "---\nterm: \"Modul\"\naliases: [\"module\"]\n---\n\nDefinícia.\n");
        $this->write('en/module.md', "---\nterm: \"Module\"\n---\n\nDefinition.\n");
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
    public function onlyTheFirstMentionIsLinked(): void
    {
        $html = (new TermLinker(new GlossaryCatalog($this->root)))
            ->link('<p>Modul je malý. Druhý modul nie je prvý.</p>', 'sk_SK');

        self::assertSame(1, substr_count($html, 'href="/slovnik/modul"'));
        self::assertStringContainsString('<a class="glossary-term" href="/slovnik/modul">Modul</a>', $html);
    }

    #[Test]
    public function anAliasLinksTheTermOnceToo(): void
    {
        $html = (new TermLinker(new GlossaryCatalog($this->root)))
            ->link('<p>Jeden modul a jeden module.</p>', 'sk_SK');

        self::assertSame(1, substr_count($html, '/slovnik/modul'));
    }

    #[Test]
    public function codeHeadingsAndExistingLinksAreLeftAlone(): void
    {
        $html = '<h2>Modul</h2><pre><code>Modul</code></pre><p><a href="/x">Modul</a> a modul.</p>';

        $linked = (new TermLinker(new GlossaryCatalog($this->root)))->link($html, 'sk_SK');

        self::assertSame(1, substr_count($linked, 'glossary-term'));
        self::assertStringContainsString('<h2>Modul</h2>', $linked);
        self::assertStringContainsString('<code>Modul</code>', $linked);
        self::assertStringContainsString('<a href="/x">Modul</a>', $linked);
    }

    #[Test]
    public function theEnglishPageLinksAtTheEnglishGlossary(): void
    {
        $html = (new TermLinker(new GlossaryCatalog($this->root)))
            ->link('<p>A module is a slice.</p>', 'en_US');

        self::assertStringContainsString('href="/en/glossary/module"', $html);
    }

    #[Test]
    public function aGlossaryWithNoTermsChangesNothing(): void
    {
        $html = '<p>Modul je malý.</p>';

        self::assertSame($html, (new TermLinker(new GlossaryCatalog($this->root . '/absent')))->link($html, 'sk_SK'));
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
