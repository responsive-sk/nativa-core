<?php

declare(strict_types = 1);

namespace Modules\Media\Tests;

use Modules\Core\Infrastructure\Paths\AppPaths;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * MediaPickerAccessibilityTest — the picker is a dialog a keyboard can use.
 *
 * The grid's keyboard walk (docs/kernel-status/47) reached every cell's picker
 * button and then stopped: the library items were divs with `tabIndex -1`, the
 * overlay took no focus, Escape did nothing, and closing dropped focus to body.
 * The suite has no browser, so this file reads the two files the panel serves
 * and holds the contract the walk found missing: a named dialog, one button per
 * item, focus in on open and back on close, Escape to close, Tab inside.
 */
final class MediaPickerAccessibilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!is_dir(APP_BASE_PATH . '/src/Modules/Media')) {
            $this->markTestSkipped('Media is not installed — the picker ships with this module.');
        }
    }

    #[Test]
    public function thePickerIsADialogWithAName(): void
    {
        $html = self::read('Modules/Media/Interfaces/HTTP/templates/media-picker.phtml');

        self::assertStringContainsString('role="dialog"', $html);
        self::assertStringContainsString('aria-modal="true"', $html);
        self::assertStringContainsString('aria-labelledby="media-picker-title"', $html);
        self::assertStringContainsString('id="media-picker-title"', $html);
    }

    #[Test]
    public function everyLibraryItemIsAButtonThatTakesFocus(): void
    {
        $script = self::script();

        self::assertStringContainsString("document.createElement('button')", $script);
        self::assertStringContainsString("div.type='button';", $script);
        self::assertStringContainsString("div.addEventListener('focus'", $script);
        self::assertStringNotContainsString(
            'tabIndex',
            $script,
            'A library item has to sit in the tab order; a div with tabIndex -1 cannot take focus.',
        );
    }

    #[Test]
    public function openingMovesFocusIntoTheDialogAndClosingRestoresIt(): void
    {
        $script = self::script();

        self::assertStringContainsString('_pickerOpener=document.activeElement', $script);
        self::assertStringContainsString("modal.querySelector('[data-action=\"close-media-picker\"]')", $script);
        self::assertStringContainsString('close.focus();', $script);
        self::assertMatchesRegularExpression(
            "/function closeMediaPicker\\(\\).*?modal\\.style\\.display='none';.*?opener\\.focus\\(\\);/s",
            $script,
            'Closing has to hide the dialog and give focus back to the control that opened it.',
        );
    }

    #[Test]
    public function escapeClosesAndTabStaysInsideTheDialog(): void
    {
        $script = self::script();

        self::assertStringContainsString("event.key==='Escape'", $script);
        self::assertStringContainsString("event.key==='Tab'", $script);
        self::assertStringContainsString('!modal.contains(document.activeElement)', $script);
        self::assertStringContainsString('event.preventDefault();', $script);
    }

    private static function script(): string
    {
        return self::read('Modules/Media/Interfaces/HTTP/assets/scripts/media-picker.js');
    }

    private static function read(string $path): string
    {
        $file = AppPaths::instance()->src($path);
        self::assertFileExists($file);

        return (string) file_get_contents($file);
    }
}
