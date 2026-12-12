<?php

declare(strict_types = 1);

namespace Modules\Presentations\Application;

use Modules\Core\Application\Services\AssetManager;
use Modules\Core\Application\Services\View\InlineCss;
use Modules\Core\Application\Services\View\InlineJs;

/**
 * PresentationAssets — the three surfaces and their build, in one place.
 *
 * The hero band, the deck document and the deck index each used to inline an
 * authored file. Once `Frontend/packages/presentations` builds, the same three
 * have compiled bytes and hashed URLs, and the choice between the two must not
 * live at three call sites: a page that asked the manifest on its own could
 * disagree with the next one about whether the build exists.
 *
 * The fallback is by construction: every method answers the authored file when
 * the bundle row, its file or the whole build is missing. That is what keeps a
 * tree without `public/dist/presentations` byte-identical to the document it
 * rendered before the package existed.
 *
 * The hero stays inline because it is the first viewport and a linked sheet
 * would wait a request for the band's own geometry. The deck is a standalone
 * document, so it links its hashed pair. The index rides the site shell, so it
 * hands one URL to `FrontendLayout::render()` and keeps its inline block only
 * when there is no build.
 */
final readonly class PresentationAssets
{
    /** The band's sheet: compiled bytes when the build has them, authored otherwise. */
    public function heroCss(): string
    {
        return $this->compiledCss('hero') ?? InlineCss::file('Modules/Presentations/Interfaces/HTTP/assets/styles/hero.css');
    }

    /** The band's motion: compiled bytes when the build has them, authored otherwise. */
    public function heroScript(): string
    {
        return $this->compiledScript('hero') ?? InlineJs::file('Modules/Presentations/Interfaces/HTTP/assets/scripts/hero.js');
    }

    /** The deck's hashed sheet, or null when the page must keep the inline block. */
    public function deckCssUrl(): ?string
    {
        return $this->reader()->entryCssUrls('deck')[0] ?? null;
    }

    /** The deck's hashed script, or null when the page must keep the inline block. */
    public function deckScriptUrl(): ?string
    {
        return $this->reader()->jsUrl('deck');
    }

    /**
     * The index's hashed sheet, or null when the page must keep the inline
     * block.
     *
     * The index build also emits an empty `index-*.js` (measured 2026-12-09).
     * That file is a build artifact of a stylesheet entry, not a script the
     * page wants, so no accessor offers it: a caller cannot tag a resource
     * that does nothing.
     */
    public function indexCssUrl(): ?string
    {
        return $this->reader()->entryCssUrls('index')[0] ?? null;
    }

    private function reader(): AssetManager
    {
        return (new AssetManager())->forBundle(self::bundle());
    }

    private static function bundle(): string
    {
        return 'presentations';
    }

    private function compiledCss(string $key): ?string
    {
        $url = $this->reader()->entryCssUrls($key)[0] ?? null;

        if (null === $url) {
            return null;
        }

        $css = InlineCss::urls([$url]);

        return '' === $css ? null : $css;
    }

    private function compiledScript(string $key): ?string
    {
        $url = $this->reader()->jsUrl($key);

        return null === $url ? null : InlineJs::url($url);
    }
}
