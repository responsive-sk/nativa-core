<?php

declare(strict_types = 1);

namespace Modules\Settings\Tests;

use Modules\Core\Infrastructure\Env;
use Modules\Settings\Application\Seo\SeoSettings;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SeoSettingsTest — the resolver turns stored rows into SEO values.
 */
final class SeoSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!is_dir(APP_BASE_PATH . '/src/Modules/Settings')) {
            $this->markTestSkipped('Settings is not installed.');
        }
    }

    #[Test]
    public function storedValuesWinOverDefaults(): void
    {
        $settings = SeoSettings::fromStored([
            SeoSettings::KEY_ORG_NAME => 'responsive.sk',
            SeoSettings::KEY_ROBOTS_DEFAULT => 'noindex, nofollow',
            SeoSettings::KEY_SITEMAP_ENABLED => '1',
        ]);

        self::assertSame('responsive.sk', $settings->orgName);
        self::assertSame('noindex, nofollow', $settings->robotsDefault);
        self::assertTrue($settings->sitemapEnabled);
    }

    #[Test]
    public function aBlankRowAbstains(): void
    {
        $settings = SeoSettings::fromStored([
            SeoSettings::KEY_OG_IMAGE => '',
            SeoSettings::KEY_DESCRIPTION => '   ',
        ]);

        self::assertNull($settings->ogImage);
        self::assertNull($settings->description);
    }

    #[Test]
    public function missingKeysAbstain(): void
    {
        $settings = SeoSettings::fromStored([]);

        self::assertNull($settings->titleDefault);
        self::assertNull($settings->ogImage);
        self::assertNull($settings->twitterHandle);
        self::assertNull($settings->canonicalBase);
        self::assertNull($settings->orgName);
        self::assertNull($settings->orgLogo);
        self::assertNull($settings->orgUrl);
    }

    #[Test]
    public function robotsDefaultsToIndexFollow(): void
    {
        $settings = SeoSettings::fromStored([]);

        self::assertSame('index, follow', $settings->robotsDefault);
    }

    #[Test]
    public function sitemapDefaultsToEnabled(): void
    {
        $settings = SeoSettings::fromStored([]);

        self::assertTrue($settings->sitemapEnabled);
    }

    #[Test]
    public function sitemapDisabledWhenStoredZero(): void
    {
        $settings = SeoSettings::fromStored([
            SeoSettings::KEY_SITEMAP_ENABLED => '0',
        ]);

        self::assertFalse($settings->sitemapEnabled);
    }

    #[Test]
    public function environmentFallbackForCanonicalBase(): void
    {
        putenv('APP_URL=https://example.com');
        Env::reset();

        $settings = SeoSettings::fromStored([]);

        self::assertSame('https://example.com', $settings->canonicalBase);

        putenv('APP_URL');
        Env::reset();
    }
}