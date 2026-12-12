<?php

declare(strict_types = 1);

namespace Modules\Settings\Application\Seo;

use Modules\Core\Infrastructure\Env;

/**
 * SeoSettings — one resolved answer to "what does this site say about itself
 * to search engines and social cards?".
 *
 * The resolver reads stored rows through `SettingsServices` (or a supplied
 * stored map for tests) and applies environment fallbacks and kernel
 * defaults, so `PageViewAction` and the shell never read settings rows
 * directly. It is pure: it never opens a database itself.
 */
final readonly class SeoSettings
{
    public const string KEY_TITLE_DEFAULT = 'seo_title_default';

    public const string KEY_DESCRIPTION = 'seo_description';

    public const string KEY_OG_IMAGE = 'seo_og_image';

    public const string KEY_TWITTER_HANDLE = 'seo_twitter_handle';

    public const string KEY_CANONICAL_BASE = 'seo_canonical_base';

    public const string KEY_ROBOTS_DEFAULT = 'seo_robots_default';

    public const string KEY_SITEMAP_ENABLED = 'seo_sitemap_enabled';

    public const string KEY_ORG_NAME = 'seo_org_name';

    public const string KEY_ORG_LOGO = 'seo_org_logo';

    public const string KEY_ORG_URL = 'seo_org_url';

    public const string ENV_URL = 'APP_URL';

    public const string DEFAULT_ROBOTS = 'index, follow';

    public function __construct(
        public ?string $titleDefault,
        public ?string $description,
        public ?string $ogImage,
        public ?string $twitterHandle,
        public ?string $canonicalBase,
        public ?string $robotsDefault,
        public bool $sitemapEnabled,
        public ?string $orgName,
        public ?string $orgLogo,
        public ?string $orgUrl,
    ) {
    }

    /**
     * Resolve from a stored settings map (pure; used by tests and callers
     * that already hold the rows).
     *
     * @param array<string, mixed> $stored
     */
    public static function fromStored(array $stored): self
    {
        $titleDefault = self::nullableString($stored[self::KEY_TITLE_DEFAULT] ?? null);
        $description = self::nullableString($stored[self::KEY_DESCRIPTION] ?? null);
        $ogImage = self::nullableString($stored[self::KEY_OG_IMAGE] ?? null);
        $twitterHandle = self::nullableString($stored[self::KEY_TWITTER_HANDLE] ?? null);
        $canonicalBase = self::nullableString($stored[self::KEY_CANONICAL_BASE] ?? null);

        if (null === $canonicalBase) {
            $canonicalBase = self::env(self::ENV_URL);
        }

        $robotsDefault = self::nullableString($stored[self::KEY_ROBOTS_DEFAULT] ?? null);

        if (null === $robotsDefault) {
            $robotsDefault = self::DEFAULT_ROBOTS;
        }

        $sitemapRaw = $stored[self::KEY_SITEMAP_ENABLED] ?? null;
        $sitemapEnabled = true;

        if (is_string($sitemapRaw) || is_bool($sitemapRaw)) {
            $sitemapEnabled = !in_array($sitemapRaw, ['0', 0, false, 'false', ''], true);
        }

        $orgName = self::nullableString($stored[self::KEY_ORG_NAME] ?? null);
        $orgLogo = self::nullableString($stored[self::KEY_ORG_LOGO] ?? null);
        $orgUrl = self::nullableString($stored[self::KEY_ORG_URL] ?? null);

        if (null === $orgUrl) {
            $orgUrl = self::env(self::ENV_URL);
        }

        return new self(
            $titleDefault,
            $description,
            $ogImage,
            $twitterHandle,
            $canonicalBase,
            $robotsDefault,
            $sitemapEnabled,
            $orgName,
            $orgLogo,
            $orgUrl,
        );
    }

    /**
     * Read through SettingsServices and resolve.
     */
    public static function resolve(): self
    {
        $services = \Modules\Settings\Interfaces\HTTP\SettingsServices::settings();

        return self::fromStored($services->all());
    }

    /**
     * All extended SEO keys with their groups, for save handling.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return [
            self::KEY_TITLE_DEFAULT,
            self::KEY_DESCRIPTION,
            self::KEY_OG_IMAGE,
            self::KEY_TWITTER_HANDLE,
            self::KEY_CANONICAL_BASE,
            self::KEY_ROBOTS_DEFAULT,
            self::KEY_SITEMAP_ENABLED,
            self::KEY_ORG_NAME,
            self::KEY_ORG_LOGO,
            self::KEY_ORG_URL,
        ];
    }

    private static function nullableString(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return '' === $text ? null : $text;
    }

    private static function env(string $key): ?string
    {
        $value = Env::get($key);

        if (!is_string($value) || '' === trim($value)) {
            return null;
        }

        return trim($value);
    }
}