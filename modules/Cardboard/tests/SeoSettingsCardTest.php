<?php

declare(strict_types = 1);

namespace Modules\Cardboard\Tests;

use Modules\Cardboard\Interfaces\HTTP\Actions\SettingsAction;
use Modules\Settings\Application\Seo\SeoSettings;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SeoSettingsCardTest extends TestCase
{
    protected function setUp(): void
    {
        if (!is_dir(APP_BASE_PATH . '/src/Modules/Cardboard')) {
            $this->markTestSkipped('Cardboard is not installed.');
        }
    }

    #[Test]
    public function theSeoTabRendersThePersistedValues(): void
    {
        $stored = [
            SeoSettings::KEY_TITLE_DEFAULT => 'Default title',
            SeoSettings::KEY_DESCRIPTION => 'Default description',
            SeoSettings::KEY_OG_IMAGE => 'https://example.com/og.png',
            SeoSettings::KEY_TWITTER_HANDLE => '@example',
            SeoSettings::KEY_CANONICAL_BASE => 'https://example.com',
            SeoSettings::KEY_ROBOTS_DEFAULT => 'index, follow',
            SeoSettings::KEY_SITEMAP_ENABLED => '1',
            SeoSettings::KEY_ORG_NAME => 'Example Org',
            SeoSettings::KEY_ORG_LOGO => 'https://example.com/logo.png',
            SeoSettings::KEY_ORG_URL => 'https://example.com',
        ];

        $html = SettingsAction::renderSeoCard(
            $stored,
            '<input type="hidden" name="_token" value="csrf-token">',
            '/mark/settings/seo',
        );

        self::assertStringContainsString('Default title', $html);
        self::assertStringContainsString('Default description', $html);
        self::assertStringContainsString('https://example.com/og.png', $html);
        self::assertStringContainsString('@example', $html);
        self::assertStringContainsString('Example Org', $html);
    }

    #[Test]
    public function aBlankStoredValueLeavesItsInputEmpty(): void
    {
        $stored = [
            SeoSettings::KEY_OG_IMAGE => '',
        ];

        $html = SettingsAction::renderSeoCard($stored);

        self::assertStringNotContainsString('https://example.com/og.png', $html);
    }
}