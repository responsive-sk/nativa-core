<?php

declare(strict_types = 1);

namespace Modules\Media\Tests;

use Modules\Core\Infrastructure\Paths\AppPaths;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * MediaUploadFormTest — the form offers what the store accepts.
 *
 * The store's whitelist and the file picker's `accept` list are two copies of
 * one rule, and a video the store accepts but the picker hides is a file
 * nobody can choose. This test reads the two templates the panel serves.
 */
final class MediaUploadFormTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!is_dir(APP_BASE_PATH . '/src/Modules/Media')) {
            $this->markTestSkipped('Media is not installed — the upload form ships with this module.');
        }
    }

    #[Test]
    public function theFormListsTheVideoFormats(): void
    {
        foreach ([
            'Modules/Media/Interfaces/HTTP/templates/media-upload-form.phtml',
            'Modules/Media/Interfaces/HTTP/templates/media-picker.phtml',
        ] as $template) {
            $html = file_get_contents(AppPaths::instance()->src($template));

            self::assertIsString($html);
            self::assertStringContainsString('video/mp4', $html, $template . ' accepts an MP4.');
            self::assertStringContainsString('video/webm', $html, $template . ' accepts a WebM.');
        }
    }
}
