<?php

declare(strict_types = 1);

namespace Modules\Markdown\Tests;

use Modules\Markdown\Application\Services\MarkdownRenderer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * MarkdownImageTest, the `![alt](url)` inline form.
 *
 * The renderer supported links but not images, so `![Alt](/photo.jpg)` shipped
 * as a literal `!` followed by an anchor. The gallery page read that as a list
 * of links instead of the photos the editor wrote.
 */
final class MarkdownImageTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(MarkdownRenderer::class)) {
            $this->markTestSkipped('Markdown is not installed: the renderer ships with this module.');
        }
    }

    #[Test]
    public function anImageRendersAsAnImage(): void
    {
        $html = (new MarkdownRenderer())->render('![Najvyšší remeselníci](/storage/a.jpg)' . "\n");

        $this->assertSame(
            '<p><a data-lightbox-link href="/storage/a.jpg"><img src="/storage/a.jpg" alt="Najvyšší remeselníci" loading="lazy"></a></p>' . "\n",
            $html,
        );
    }

    #[Test]
    public function anAbsoluteImageRenders(): void
    {
        $html = (new MarkdownRenderer())->render('![Cloud](https://example.test/a.jpg)' . "\n");

        $this->assertStringContainsString(
            '<a data-lightbox-link href="https://example.test/a.jpg"><img src="https://example.test/a.jpg" alt="Cloud" loading="lazy"></a>',
            $html,
        );
    }

    #[Test]
    public function anImageKeepsTheTextAroundIt(): void
    {
        $html = (new MarkdownRenderer())->render('Pred ![Alt](/a.jpg) po.' . "\n");

        $this->assertSame(
            '<p>Pred <a data-lightbox-link href="/a.jpg"><img src="/a.jpg" alt="Alt" loading="lazy"></a> po.</p>' . "\n",
            $html,
        );
    }

    #[Test]
    public function unsafeImageSourcesStayLiteral(): void
    {
        foreach (['javascript:alert(1)', 'data:image/png;base64,AAAA', '//evil.example/a.jpg', 'photo.jpg'] as $url) {
            $html = (new MarkdownRenderer())->render('![Alt](' . $url . ')' . "\n");

            $this->assertStringNotContainsString('<img', $html, $url . ' must not become an image.');
            $this->assertStringNotContainsString('<a ', $html, $url . ' must not become a link either.');
            $this->assertStringNotContainsString('data-lightbox-link', $html, $url . ' must not become a lightbox link.');
        }
    }

    #[Test]
    public function imageAltAndSourceAreEscaped(): void
    {
        $html = (new MarkdownRenderer())->render('![A "quote" & <tag>](/a.jpg?x=1&y=2)' . "\n");

        $this->assertStringContainsString(
            'src="/a.jpg?x=1&amp;y=2" alt="A &quot;quote&quot; &amp; &lt;tag&gt;"',
            $html,
        );
    }

    #[Test]
    public function plainLinksStillRenderAsLinks(): void
    {
        $html = (new MarkdownRenderer())->render('[Alt](/storage/a.jpg)' . "\n");

        $this->assertSame('<p><a href="/storage/a.jpg">Alt</a></p>' . "\n", $html);
    }
}
