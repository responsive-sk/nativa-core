<?php

declare(strict_types = 1);

namespace Tests\Shell;

use Modules\Core\Interfaces\HTTP\FrontendLayout;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * HeadStylesheetsTest: the shell's one way to add a built stylesheet to <head>.
 *
 * A page whose module owns a compiled stylesheet cannot inline it before paint
 * and cannot write its own `<link>` without owning the head. `render()`'s
 * optional `headStylesheets` list is the shell's answer: one `<link>` per URL,
 * emitted after the theme block so the module sheet wins the cascade, and
 * nothing at all when the list is empty.
 *
 * The baseline is the same document rendered without the argument, so "the rest
 * of the document is byte-identical" is measured against the shell itself and
 * not against a fixture that would rot.
 */
final class HeadStylesheetsTest extends TestCase
{
    private static function css(): string
    {
        return '/dist/presentations/assets/index-abc123.css';
    }

    #[Test]
    public function oneLinkPerUrlAfterTheThemeBlock(): void
    {
        $baseline = FrontendLayout::render('Test', '<p>x</p>');

        $html = FrontendLayout::render(
            'Test',
            '<p>x</p>',
            headStylesheets: [self::css(), '/dist/presentations/assets/deck-def456.css'],
        );

        $first = '<link rel="stylesheet" href="' . self::css() . '">';
        $second = '<link rel="stylesheet" href="/dist/presentations/assets/deck-def456.css">';

        $head = substr($html, 0, (int) strpos($html, '</head>'));

        $this->assertStringContainsString($first, $head, 'The first URL did not reach <head>.');
        $this->assertStringContainsString($second, $head, 'The second URL did not reach <head>.');
        $this->assertLessThan(
            strpos($head, $second),
            strpos($head, $first),
            'The links are not emitted in the order the caller gave them.',
        );

        $lastStyle = strrpos($head, '</style>');

        $this->assertNotFalse($lastStyle, 'The head carries no theme block, so the order cannot be asserted.');
        $this->assertGreaterThan(
            $lastStyle,
            strpos($head, $first),
            'The module stylesheet is linked before the theme block, so the theme wins the cascade.',
        );

        $single = FrontendLayout::render('Test', '<p>x</p>', headStylesheets: [self::css()]);

        $this->assertSame(
            $baseline,
            preg_replace('/\n?[ \t]*' . preg_quote($first, '/') . '/', '', $single, 1),
            'Adding a stylesheet changed more than the link itself.',
        );
    }

    #[Test]
    public function anEmptyListRendersTheSameDocument(): void
    {
        $baseline = FrontendLayout::render('Test', '<p>x</p>');

        $this->assertSame(
            $baseline,
            FrontendLayout::render('Test', '<p>x</p>', headStylesheets: []),
            'An empty list changed the document.',
        );
        $this->assertStringNotContainsString(
            '<link rel="stylesheet"',
            $baseline,
            'The baseline document already carries a linked stylesheet, so the empty case proves nothing.',
        );
    }
}
