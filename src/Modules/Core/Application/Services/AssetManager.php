<?php

declare(strict_types = 1);

namespace Modules\Core\Application\Services;

use Modules\Core\Domain\PageSurface;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Core\Interfaces\HTTP\ThemeKernel;
use Modules\Core\Interfaces\HTTP\ThemeRegistry;
use Modules\Core\Interfaces\HTTP\ThemeResolver;

/**
 * AssetManager — asset manifest reader for PHP templates (task 10.5).
 *
 * Resolves hashed JS/CSS URLs from the Vite manifest of the requested theme
 * bundle (public/dist/<bundle>/manifest.json), built from the
 * `Frontend/packages` pnpm workspace where every theme is its own package.
 * Returns null / empty arrays when the manifest is missing so templates
 * degrade gracefully before a build has run.
 *
 * Usage:
 *   $assets = new AssetManager('kernel');
 *   $jsUrl  = $assets->jsUrl('main');      // '/dist/kernel/assets/main-xxx.js'
 *   $cssUrls = $assets->cssUrls('main');   // ['/dist/kernel/assets/main-xxx.css']
 *
 * (Both null here — the kernel ships no build. The example shows the shape,
 * not a bundle this tree has.)
 */
final class AssetManager
{
    /**
     * Known bundles — one per theme package under `Frontend/packages/`.
     * Anything outside the list falls back to `kernel` so a stale or
     * hand-written bundle name still resolves to the theme this tree has.
     *
     * The list is DERIVED from the runtime theme set, not written out here.
     * It used to be a literal, and that literal was the fourth place a theme
     * has to be registered: a theme wired into `ThemeResolver`,
     * `ThemeKernel`, the Vite factory and every parity guard still rendered
     * the DEFAULT theme's stylesheet and script, because this one missed it.
     * Nothing errored and nothing was logged — a theme whose entire CSS was
     * another theme's is indistinguishable from a theme that works, right up
     * until a reader opens the page. `ThemeBundleDiscoveryTest` now fails when
     * a discovered theme's bundle is missing from this list, and
     * `ErikThemeTest` pins the page it produces.
     *
     * `minimal` is in the set and not in the public whitelist on purpose: it
     * ships no markup and no route can name it, but its package still builds
     * and `BuildCssAuditTest` audits its token family.
     *
     * @return list<string>
     */
    public static function knownBundles(): array
    {
        return array_values(array_unique([
            ThemeResolver::ADMIN_THEME,
            ...ThemeResolver::PUBLIC_WHITELIST,
            'minimal',
            // A theme that arrives with a module brings its bundle with it, so
            // the bundles this tree has are discovered the same way its themes
            // are. Without this the list is a statement about the KERNEL's own
            // themes, and every module-carried one resolves to the kernel
            // bundle: the manifest under public/dist/kernel/ does not exist, so
            // the built stylesheet is never inlined and the page renders with
            // the critical subset only. Measured on the `erik` theme — 706
            // chars of CSS inlined where its build has 35 258.
            ...ThemeRegistry::bundles(),
        ]));
    }

    private string $bundlePrefix;

    /** @var array<string, array{file?: string, css?: list<string>, imports?: list<string>}> */
    private array $manifest;

    public function __construct(?string $bundle = 'kernel')
    {
        $resolved = (null === $bundle || '' === $bundle) ? 'kernel' : $bundle;
        // Every theme package builds into its own dist directory, so the
        // bundle name maps straight onto the manifest path. Unknown names
        // fall back to the kernel: the one theme this tree always has.
        $this->load(in_array($resolved, self::knownBundles(), true) ? $resolved : 'kernel');
    }

    /**
     * A reader for a bundle the caller itself owns — a module's, not a theme's.
     *
     * The constructor answers theme names and keeps its fallback to `kernel`,
     * because a theme route that names a retired theme must still render. A
     * module naming its own bundle is a different claim: it knows the bundle
     * exists, and a missing manifest means the build has not run. So the
     * whitelist is skipped here and there is no fallback — answering another
     * bundle's files would inline bytes the page never asked for, which a
     * missing build makes indistinguishable from a working one.
     *
     * `knownBundles()` is untouched: a module bundle is not a theme, and
     * widening the theme list would make the theme fallback answer for it.
     */
    public function forBundle(string $bundle): self
    {
        $this->load($bundle);

        return $this;
    }

    /**
     * Point this reader at one bundle's manifest, or at no manifest at all.
     *
     * The one loader the constructor and `forBundle()` share: the fallback is
     * decided by the caller, because the two answers differ (kernel for an
     * unknown theme, empty for an unknown module bundle).
     */
    private function load(string $bundle): void
    {
        $this->bundlePrefix = '/dist/' . $bundle . '/';

        $manifestPath = AppPaths::instance()->public('dist/' . $bundle . '/manifest.json');

        /** @var array<string, array{file?: string, css?: list<string>, imports?: list<string>}> $decoded */
        $decoded = [];

        if (is_file($manifestPath)) {
            $content = file_get_contents($manifestPath);
            if (false !== $content) {
                $parsed = json_decode($content, true);
                if (is_array($parsed)) {
                    /** @var array<string, array{file?: string, css?: list<string>, imports?: list<string>}> $decoded */
                    $decoded = $parsed;
                }
            }
        }

        $this->manifest = $decoded;
    }

    /**
     * Resolve the hashed JS file URL for a manifest entry key.
     */
    public function jsUrl(string $key): ?string
    {
        $entry = $this->manifestEntry($key);
        $file = $entry['file'] ?? null;

        return is_string($file) && '' !== $file ? $this->bundlePrefix . $file : null;
    }

    /**
     * Resolve the hashed CSS file URLs for a manifest entry key.
     *
     * @return list<string>
     */
    public function cssUrls(string $key): array
    {
        $css = $this->manifestEntry($key)['css'] ?? [];

        $urls = [];
        foreach ($css as $file) {
            if ('' !== $file) {
                $urls[] = $this->bundlePrefix . $file;
            }
        }

        return $urls;
    }

    /**
     * The CSS URLs of one named entry, in manifest order.
     *
     * A reserved entry (the compiled `critical` one) is not a page surface, so
     * it answers on its own: the row's `css` list, or the row's `file` when it
     * names a stylesheet directly (the shape a CSS-only input has, measured
     * 2026-11-24).
     *
     * A row whose file is gone answers `[]` rather than a URL the caller cannot
     * read: a half-written bundle (manifest written, assets pruned) degrades to
     * the authored files instead of inlining an empty block.
     *
     * @return list<string>
     */
    public function entryCssUrls(string $key): array
    {
        $entry = $this->manifestEntry($key);
        $files = $entry['css'] ?? [];

        if ([] === $files) {
            $file = $entry['file'] ?? null;

            if (is_string($file) && str_ends_with($file, '.css')) {
                $files = [$file];
            }
        }

        $urls = [];
        foreach ($files as $file) {
            if ('' === $file || !is_file($this->bundlePath($file))) {
                continue;
            }

            $urls[] = $this->bundlePrefix . $file;
        }

        return $urls;
    }

    /**
     * The bytes of one named entry's script, `null` when it has none.
     *
     * One reader for the compiled pre-paint chunk: the row's `file` must be a
     * `.js` (a CSS-only entry answers `null`), and the file must be on disk, so
     * a pruned asset falls back to the authored script instead of inlining an
     * empty `<script>`. It caches nothing: the layout inlines the chunk once
     * per response, and `InlineJs` already owns the per-request cache for the
     * authored files.
     */
    public function entryScript(string $key): ?string
    {
        $file = $this->manifestEntry($key)['file'] ?? null;

        if (!is_string($file) || !str_ends_with($file, '.js')) {
            return null;
        }

        $path = $this->bundlePath($file);

        if (!is_file($path)) {
            return null;
        }

        $bytes = file_get_contents($path);

        return is_string($bytes) ? $bytes : null;
    }

    /**
     * The absolute path of one file the manifest names inside this bundle.
     */
    private function bundlePath(string $file): string
    {
        return AppPaths::instance()->public(ltrim($this->bundlePrefix . $file, '/'));
    }

    /**
     * The CSS a page of one surface carries: the base entry first, then the
     * surface entry when the build emitted one.
     *
     * A surface entry is an ordinary input named `<key>-<surface>`
     * (`src/boson-article.css`), and the spike of 2026-11-24 measured that a
     * CSS-only input appears in the manifest with its file in `file` and NO
     * `css` array. Both shapes resolve here, because the caller wants bytes on
     * a page and not a manifest term.
     *
     * The answer is the base entry alone when the surface is unknown or its
     * build is absent: a page whose theme cannot narrow keeps exactly the bytes
     * it had, which is the fallback the spec asks for.
     *
     * @return list<string>
     */
    public function cssUrlsForSurface(string $key, ?string $surface): array
    {
        return [...$this->cssUrls($key), ...$this->surfaceCssUrls($key, $surface)];
    }

    /**
     * The JS a page of one surface tags: the base script, then the surface
     * script when the build emitted one.
     *
     * Same rule as CSS, and the same fallback: a page without a surface script
     * tags one deferred `<script>`, as every page did before surfaces existed.
     * A CSS-only surface entry is skipped here by construction: its `file` ends
     * in `.css`, so it is a stylesheet and not a script tag.
     *
     * @return list<string>
     */
    public function jsUrlsForSurface(string $key, ?string $surface): array
    {
        $urls = [];
        $base = $this->jsUrl($key);

        if (null !== $base) {
            $urls[] = $base;
        }

        if (null === $surface || PageSurface::PAGE === $surface || !PageSurface::isKnown($surface)) {
            return $urls;
        }

        $entry = $this->manifestEntry($key . '-' . $surface);
        $file = $entry['file'] ?? null;

        if (is_string($file) && str_ends_with($file, '.js')) {
            $urls[] = $this->bundlePrefix . $file;
        }

        return $urls;
    }

    /**
     * CSS files of the surface entry alone — the half a page adds to its base.
     *
     * @return list<string>
     */
    private function surfaceCssUrls(string $key, ?string $surface): array
    {
        if (null === $surface || PageSurface::PAGE === $surface || !PageSurface::isKnown($surface)) {
            return [];
        }

        $entry = $this->manifestEntry($key . '-' . $surface);
        $files = $entry['css'] ?? [];

        // A CSS-only entry names its stylesheet in `file`, measured 2026-11-24:
        // the manifest row is `{"file":"assets/x-*.css"}` with no `css` array.
        if ([] === $files) {
            $file = $entry['file'] ?? null;

            if (is_string($file) && str_ends_with($file, '.css')) {
                $files = [$file];
            }
        }

        $urls = [];
        foreach ($files as $file) {
            if ('' !== $file) {
                $urls[] = $this->bundlePrefix . $file;
            }
        }

        return $urls;
    }

    /**
     * Manifest entry for a logical entry key ('main', 'mark', 'erik', …).
     *
     * Vite 8 keys the manifest by the resolved source path
     * ('src/main.ts', 'src/magazine.ts', 'src/mark/index.css', …) rather than
     * the rollupOptions input key ('main', …). Look up both forms so the
     * templates can keep the short logical key regardless of the Vite version
     * — and whether the entry is a single file or a split section chain.
     *
     * @return array{file?: string, css?: list<string>, imports?: list<string>}
     */
    private function manifestEntry(string $key): array
    {
        $candidates = [$key, 'src/' . $key . '.ts', 'src/' . $key . '.css', 'src/' . $key . '/index.css'];

        foreach ($candidates as $candidate) {
            $entry = $this->manifest[$candidate] ?? null;

            if (is_array($entry)) {
                return $entry;
            }
        }

        return [];
    }

    /**
     * Whether the manifest for this bundle is available (build has run).
     */
    public function isAvailable(): bool
    {
        return [] !== $this->manifest;
    }
}
