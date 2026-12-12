<?php

declare(strict_types = 1);

namespace Modules\Cardboard\Tests;

use Modules\Cardboard\Interfaces\HTTP\MarkTabs;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * MarkTabsTest — the one shape every panel form's tabs are built from.
 *
 * The component is the owner of the bar and the panel. A regression here
 * reaches the slide editor, the article editor and the page editor at once,
 * which is why it is pinned on its own as well as through those editors.
 *
 * Like every module test it drives the INSTALLED copy and skips when the module
 * is absent.
 */
final class MarkTabsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!is_dir(APP_BASE_PATH . '/src/Modules/Cardboard')) {
            $this->markTestSkipped('Cardboard is not installed.');
        }
    }

    #[Test]
    public function theBarAndItsPanelsKeepTheOrderGiven(): void
    {
        $html = MarkTabs::render([
            ['key' => 'one', 'title' => 'One', 'body' => '<p>first</p>'],
            ['key' => 'two', 'title' => 'Two', 'body' => '<p>second</p>', 'class' => 'custom-panel'],
        ], 'two', 'Sections');

        self::assertStringContainsString('data-mark-tabs', $html, 'The container is the script marker.');
        self::assertStringContainsString('role="tablist" aria-label="Sections"', $html);
        self::assertMatchesRegularExpression('/data-tab="one".*data-tab="two"/s', $html);
        self::assertMatchesRegularExpression(
            '/class="m-tabs__btn m-tabs__btn--active"[^>]*id="tab-two"/',
            $html,
            'The named tab is the one the page opens on.',
        );
        self::assertMatchesRegularExpression('/id="tab-one"[^>]*aria-selected="false"[^>]*tabindex="-1"/', $html);
        self::assertMatchesRegularExpression('/id="tab-two"[^>]*aria-selected="true"[^>]*tabindex="0"/', $html);
        self::assertStringContainsString('id="panel-one" data-tab-panel="one" role="tabpanel"', $html);
        self::assertStringNotContainsString(
            'class="m-tab-panel"',
            $html,
            'The theme hides m-tab-panel until --active, so a no-script page would show no field at all.',
        );
        self::assertStringContainsString('class="custom-panel" id="panel-two"', $html);
        self::assertStringContainsString('<p>first</p>', $html, 'Every panel keeps its field body.');
        self::assertStringContainsString('<p>second</p>', $html);
    }

    #[Test]
    public function titlesAndLabelsAreEscaped(): void
    {
        $html = MarkTabs::render([
            ['key' => 'x', 'title' => '<b>Title</b>', 'body' => ''],
        ], 'x', '"quoted"');

        self::assertStringNotContainsString('<b>Title</b>', $html);
        self::assertStringContainsString('&lt;b&gt;Title&lt;/b&gt;', $html);
        self::assertStringContainsString('aria-label="&quot;quoted&quot;"', $html);
    }

    #[Test]
    public function aRefusedKeyOpensItsTabAndAnUnknownOneFallsBack(): void
    {
        $tabs = [
            ['key' => 'a', 'title' => 'A', 'body' => ''],
            ['key' => 'b', 'title' => 'B', 'body' => ''],
        ];

        self::assertSame('b', MarkTabs::active($tabs, 'b', 'a'));
        self::assertSame('a', MarkTabs::active($tabs, 'gone', 'a'), 'A tab the form does not render falls back.');
        self::assertSame('a', MarkTabs::active($tabs, null, 'a'));
        self::assertSame('a', MarkTabs::active($tabs, 'gone', 'also-gone'), 'The first tab is the last resort.');
    }

    #[Test]
    public function theScriptShipsWithThePage(): void
    {
        $script = MarkTabs::script();

        self::assertStringContainsString('<script', $script);
        self::assertStringContainsString('[data-mark-tabs]', $script, 'The script finds the bar by its marker.');
        self::assertStringContainsString('m-tabs__btn', $script);
        self::assertStringContainsString('stage', $script, 'The open tab is carried in ?stage=.');
    }
}
