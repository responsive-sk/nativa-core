<?php

declare(strict_types = 1);

namespace Modules\Site\Application;

use Modules\Core\Application\Services\AssetManager;
use Modules\Core\Application\Services\View\InlineCss;
use Modules\Core\Application\Services\View\InlineJs;

/**
 * SiteAssets — the landing's two assets, compiled when the build exists.
 *
 * The landing sheet and the diagram loader used to be inlined from
 * `modules/Site/`. With `Frontend/packages/site` built, the same page carries
 * the minified bytes instead. The choice lives here and not at the two call
 * sites, because a page that asked the manifest on its own could disagree with
 * the rest of the module about whether the build exists.
 *
 * The fallback is the authored file byte for byte: a tree without
 * `public/dist/site` renders the document it rendered before the package
 * existed. The loader stays inline because it is a few lines that run on the
 * landing, and the sheet stays inline because it styles the first viewport.
 */
final readonly class SiteAssets
{
    /** The landing's sheet: compiled bytes when the build has them. */
    public function homepageCss(): string
    {
        $url = $this->reader()->entryCssUrls('homepage')[0] ?? null;

        if (null === $url) {
            return InlineCss::file('Modules/Site/Interfaces/HTTP/assets/styles/homepage.css');
        }

        $css = InlineCss::urls([$url]);

        return '' === $css
            ? InlineCss::file('Modules/Site/Interfaces/HTTP/assets/styles/homepage.css')
            : $css;
    }

    /**
     * The diagram loader: compiled bytes when the build has them.
     *
     * The loader's dynamic `import()` keeps a runtime target, so the page tags
     * it as a module script; the compiled chunk may not carry any other module
     * syntax, which the module's own test holds.
     */
    public function diagramScript(): string
    {
        $url = $this->reader()->jsUrl('diagram');

        return (null === $url ? null : InlineJs::url($url))
            ?? InlineJs::file('Modules/Site/Interfaces/HTTP/assets/scripts/homepage-diagram.js');
    }

    private function reader(): AssetManager
    {
        return (new AssetManager())->forBundle('site');
    }
}
