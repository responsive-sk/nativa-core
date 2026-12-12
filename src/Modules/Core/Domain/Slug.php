<?php

declare(strict_types = 1);

namespace Modules\Core\Domain;

/**
 * Slug — the one owner of how a human string becomes a URL segment.
 *
 * Three surfaces need it and cannot share a module: the blog's taxonomy links,
 * the themes that render the same tag cloud, and the site homepage's stack
 * list. Themes and Site may not import Blog (a theme that named a module would
 * make the theme removable only after the blog), so the rule lives in the
 * kernel and every caller reads it from here.
 *
 * `fold()` is the diacritics table: a Slovak or Czech letter becomes its ASCII
 * base before the lowercase, because `strtolower()` is not multibyte-safe.
 * `of()` folds and collapses everything else to dashes. `segment()` is what a
 * URL builder calls: encoding the DISPLAY value (`rawurlencode('architektúra')`
 * → `architekt%C3%BAra`) produces a path the taxonomy routes never match,
 * because they compare against the folded slug.
 */
final class Slug
{
    private const array DIACRITICS = [
        'á' => 'a', 'Á' => 'a', 'à' => 'a', 'À' => 'a', 'â' => 'a', 'Â' => 'a', 'ä' => 'a', 'Ä' => 'a',
        'ã' => 'a', 'Ã' => 'a', 'å' => 'a', 'Å' => 'a', 'ā' => 'a', 'Ā' => 'a', 'ă' => 'a', 'Ă' => 'a', 'ą' => 'a', 'Ą' => 'a',
        'é' => 'e', 'É' => 'e', 'è' => 'e', 'È' => 'e', 'ê' => 'e', 'Ê' => 'e', 'ë' => 'e', 'Ë' => 'e',
        'ě' => 'e', 'Ě' => 'e', 'ē' => 'e', 'Ē' => 'e', 'ė' => 'e', 'Ė' => 'e', 'ę' => 'e', 'Ę' => 'e',
        'í' => 'i', 'Í' => 'i', 'ì' => 'i', 'Ì' => 'i', 'î' => 'i', 'Î' => 'i', 'ï' => 'i', 'Ï' => 'i',
        'ī' => 'i', 'Ī' => 'i', 'į' => 'i', 'Į' => 'i', 'ĭ' => 'i', 'Ĭ' => 'i',
        'ó' => 'o', 'Ó' => 'o', 'ò' => 'o', 'Ò' => 'o', 'ô' => 'o', 'Ô' => 'o', 'ö' => 'o', 'Ö' => 'o',
        'õ' => 'o', 'Õ' => 'o', 'ō' => 'o', 'Ō' => 'o', 'ŏ' => 'o', 'Ŏ' => 'o',
        'ú' => 'u', 'Ú' => 'u', 'ù' => 'u', 'Ù' => 'u', 'û' => 'u', 'Û' => 'u', 'ü' => 'u', 'Ü' => 'u',
        'ů' => 'u', 'Ů' => 'u', 'ū' => 'u', 'Ū' => 'u', 'ű' => 'u', 'Ű' => 'u', 'ŭ' => 'u', 'Ŭ' => 'u',
        'ý' => 'y', 'Ý' => 'y', 'ÿ' => 'y', 'Ÿ' => 'y',
        'č' => 'c', 'Č' => 'c', 'ć' => 'c', 'Ć' => 'c', 'ç' => 'c', 'Ç' => 'c',
        'ď' => 'd', 'Ď' => 'd', 'đ' => 'd', 'Đ' => 'd',
        'ň' => 'n', 'Ň' => 'n', 'ñ' => 'n', 'Ñ' => 'n', 'ń' => 'n', 'Ń' => 'n',
        'ř' => 'r', 'Ř' => 'r', 'ŕ' => 'r', 'Ŕ' => 'r',
        'š' => 's', 'Š' => 's', 'ś' => 's', 'Ś' => 's', 'ş' => 's', 'Ş' => 's', 'ș' => 's', 'Ș' => 's',
        'ť' => 't', 'Ť' => 't', 'ț' => 't', 'Ț' => 't',
        'ž' => 'z', 'Ž' => 'z', 'ź' => 'z', 'Ź' => 'z', 'ż' => 'z', 'Ż' => 'z',
        'ľ' => 'l', 'Ľ' => 'l', 'ĺ' => 'l', 'Ĺ' => 'l', 'ł' => 'l', 'Ł' => 'l',
        'ğ' => 'g', 'Ğ' => 'g',
        'ß' => 'ss', 'æ' => 'ae', 'Æ' => 'ae', 'œ' => 'oe', 'Œ' => 'oe',
    ];

    /**
     * Diacritics folded and lowercased, nothing else: the caller decides
     * which characters its own slug shape keeps.
     */
    public static function fold(string $text): string
    {
        return strtolower(strtr($text, self::DIACRITICS));
    }

    /**
     * A human string as an ASCII slug: `Taxonómia` → `taxonomia`,
     * `schema.org` → `schema-org`.
     */
    public static function of(string $text): string
    {
        $slug = (string) preg_replace('/[^a-z0-9]+/', '-', self::fold($text));

        return trim($slug, '-');
    }

    /**
     * The same slug as a URL path segment, with nothing left to encode.
     */
    public static function segment(string $text): string
    {
        return rawurlencode(self::of($text));
    }
}
