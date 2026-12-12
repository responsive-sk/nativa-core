<?php

declare(strict_types = 1);

namespace Modules\Core\Application\Services\View;

use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Core\Interfaces\HTTP\FrontendLayout;

/**
 * InlineJs — reads runtime JavaScript assets from src/ and returns their bytes.
 *
 * Static inline <script> blocks live as real .js files under
 * src/**\/assets/scripts/ and are inlined by the shells/layouts through this
 * loader; the nonce-carrying <script> tag stays in PHP (CSP contract). The
 * FrontendLayout theme-init script deliberately does NOT go through here —
 * it must run before first paint and stays inline by documented contract.
 */
final class InlineJs
{
    /** @var array<string, string> per-request cache, keyed by absolute path */
    private static array $cache = [];

    /**
     * The bytes of one built script, named by its same-origin URL under
     * public/dist — the reader a module's compiled entry needs.
     *
     * `null` when the file is missing or blank: a bundle whose script was
     * pruned (or never built) falls back to the authored block instead of
     * inlining an empty <script>. It caches like `file()`, so a page that
     * reads the same chunk twice reads the disk once.
     */
    public static function url(string $url): ?string
    {
        $path = AppPaths::instance()->public(ltrim($url, '/'));

        if (\array_key_exists($path, self::$cache)) {
            return '' === self::$cache[$path] ? null : self::$cache[$path];
        }

        $js = '';
        if (is_file($path)) {
            $content = file_get_contents($path);
            if (is_string($content)) {
                $js = $content;
            }
        }

        self::$cache[$path] = $js;

        return '' === trim($js) ? null : $js;
    }

    /**
     * Read a JS asset path relative to src/ (e.g.
     * 'Modules/Users/Interfaces/HTTP/assets/scripts/auth.js'). '' when the
     * file is missing (dev-tree tolerance; committed files are always present).
     */
    public static function file(string $srcRelative): string
    {
        $path = Paths::moduleFile($srcRelative);

        if (\array_key_exists($path, self::$cache)) {
            return self::$cache[$path];
        }

        $js = '';
        if (is_file($path)) {
            $content = file_get_contents($path);
            if (is_string($content)) {
                $js = $content;
            }
        }

        return self::$cache[$path] = $js;
    }
}
