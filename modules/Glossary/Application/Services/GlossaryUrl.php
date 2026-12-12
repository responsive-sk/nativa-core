<?php

declare(strict_types = 1);

namespace Modules\Glossary\Application\Services;

use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;

/**
 * GlossaryUrl — the one owner of a glossary address.
 *
 * The glossary is two surfaces, not one prefixed surface: the Slovak terms
 * live at `/slovnik/<slug>` and the English ones at `/en/glossary/<slug>`.
 * The ROUTES are literal (LocaleMiddleware strips the `/en` before routing),
 * so the path segment per language is a fact that the routes, the index links,
 * the canonical tags, the hreflang pair and the sitemap rows all share. A
 * caller that spelled `/slovnik` itself could drift from the route; this class
 * is where the two spellings are written once.
 *
 * The route path is the key and the language follows from it, because that is
 * the direction the request travels: `/glossary` is English for a Slovak
 * visitor too, and an action that named the language itself would be the
 * second place that decides it.
 */
final class GlossaryUrl
{
    /** The content family, i.e. the `storage/` directory the terms live in. */
    public const string FAMILY = 'glossary';

    /** The route paths, spelled once so the attributes and the builders agree. */
    public const string SLOVAK_PATH = '/slovnik';

    public const string ENGLISH_PATH = '/glossary';

    /**
     * The two surfaces, in the mapper's own order: the configured default
     * locale first, the other language second. Keying the pair this way is what
     * keeps the language codes where they are owned — the mapper — instead of
     * spelling `'sk'` and `'en'` a second time here.
     */
    private const array PATHS = [self::SLOVAK_PATH, self::ENGLISH_PATH];

    /** `/slovnik` or `/en/glossary` — the locale prefix comes from the mapper. */
    public static function index(string $languageCode): string
    {
        return ContentLocaleServices::mapper()->urlPrefix(self::localeCode($languageCode))
            . self::pathFor($languageCode);
    }

    /** One term's address, its slug kept as the file-name slug it already is. */
    public static function term(string $languageCode, string $slug): string
    {
        return self::index($languageCode) . '/' . rawurlencode($slug);
    }

    /**
     * The language a surface is written in, from the route path that answered.
     */
    public static function language(string $surfacePath): string
    {
        $mapper = ContentLocaleServices::mapper();
        $locales = $mapper->locales();
        $at = array_search($surfacePath, self::PATHS, true);
        $locale = $locales[false === $at ? 0 : $at] ?? $mapper->defaultLocale();

        return $mapper->languageCode($locale);
    }

    /**
     * The languages this surface is written in, in the order the sitemap
     * iterates them.
     *
     * @return list<string>
     */
    public static function languages(): array
    {
        return array_map(self::language(...), self::PATHS);
    }

    /**
     * The surface's own name in a language: the page title, the heading and the
     * `DefinedTermSet` name are one fact with one spelling.
     */
    public static function name(string $languageCode): string
    {
        return 'sk' === $languageCode ? 'Slovník pojmov' : 'Glossary';
    }

    /**
     * A locale code for a language code, so a caller holding 'sk' asks the
     * mapper which configured locale that is rather than assuming `sk_SK`.
     */
    public static function localeCode(string $languageCode): string
    {
        return ContentLocaleServices::mapper()->code($languageCode);
    }

    /**
     * The language a glossary is paired with: two surfaces, so one walk of
     * the map rather than a second `'sk'`/`'en'` ternary in every page.
     */
    public static function other(string $languageCode): string
    {
        foreach (self::languages() as $candidate) {
            if ($candidate !== $languageCode) {
                return $candidate;
            }
        }

        return $languageCode;
    }

    private static function pathFor(string $languageCode): string
    {
        foreach (self::PATHS as $path) {
            if (self::language($path) === $languageCode) {
                return $path;
            }
        }

        return self::SLOVAK_PATH;
    }
}
