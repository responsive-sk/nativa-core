<?php

declare(strict_types = 1);

namespace Modules\Cardboard\Interfaces\HTTP;

use Modules\Core\Application\Services\View\InlineJs;

use Modules\Core\Application\Services\View\ViewRenderer;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Core\Interfaces\HTTP\Middleware\CsrfMiddleware;
use Modules\Core\Application\Services\ShellContextProviderRegistry;
use Modules\Core\Kernel\Contracts\RouterInterface;

/**
 * CompactLayout — top-menu admin shell (no sidebar).
 *
 * Renders a self-contained HTML page with a horizontal navigation bar
 * at the top instead of a fixed sidebar. Provides more content width
 * for data-heavy pages.
 */
final class CompactLayout
{
    /**
     * @param list<array{label: string, href: string}>               $actions
     * @param list<array{label: string, href: string, icon: string}> $recentItems
     */
    public static function render(
        string $title,
        string $content,
        string $activeSection = '',
        array $actions = [],
        array $recentItems = [],
        ?RouterInterface $router = null,
    ): string {
        $actionsHtml = '';

        foreach ($actions as $action) {
            $label = CardboardLayout::e($action['label']);
            $href = CardboardLayout::e($action['href']);
            $actionsHtml .= "<a class=\"cba__action\" href=\"{$href}\">{$label}</a>";
        }

        $actionsBar = '' !== $actionsHtml
            ? "<div class=\"cba__actions\">{$actionsHtml}</div>"
            : '';

        $titleEscaped = CardboardLayout::e($title);
        $currentUserName = CardboardLayout::e(self::currentUserName());
        $csrf = CardboardLayout::csrfField();

        $navHtml = self::navHtml($activeSection, $router);

        // Recent items for command palette
        $recentJson = json_encode($recentItems, JSON_HEX_TAG | JSON_HEX_AMP) ?: '[]';

        // HTMX opt-in
        $htmxScript = self::htmxScriptTag();
        $htmxConfig = '' !== $htmxScript ? self::htmxConfigScript() : '';

        // Dynamic html lang from the kernel shell port.
        $htmlLang = ShellContextProviderRegistry::htmlLang() ?? 'en';

        // Load admin CSS from the Vite bundle (m-table, m-btn, m-card, …
        // plus the mark-switch entry for the Publish/Draft switch).
        $markCssLinks = CardboardLayout::markCssLinks();

        return ViewRenderer::render('Modules/Cardboard/Interfaces/HTTP/templates/compact.phtml', ['actionsBar' => $actionsBar, 'content' => $content, 'csrf' => $csrf, 'currentUserName' => $currentUserName, 'htmlLang' => $htmlLang, 'htmxConfig' => $htmxConfig, 'htmxScript' => $htmxScript, 'markCssLinks' => $markCssLinks, 'navHtml' => $navHtml, 'recentJson' => $recentJson, 'titleEscaped' => $titleEscaped, 'url' => CardboardLayout::urlBuilder($router)]);
    }

    /**
     * The DB-driven top-menu links, groups and dropdowns.
     *
     * A group is highlighted when it CONTAINS the active section, but its
     * dropdown is never auto-opened: it would stay pinned open on every page
     * inside the group. It opens on hover, focus or click.
     */
    private static function navHtml(string $activeSection, ?RouterInterface $router): string
    {
        try {
            $navItems = CardboardServices::panelNav()->hierarchicalItems(
                $activeSection,
                self::grantedPermissions(),
                CardboardLayout::reachablePaths($router),
            );
        } catch (\Throwable) {
            $navItems = [];
        }
        $html = '';

        foreach ($navItems as $item) {
            $children = $item['children'];

            if ([] === $children) {
                $active = self::linkActive($item, $activeSection);
                $html .= '<a class="m-nav__link' . $active . '" href="' . CardboardLayout::e($item['href']) . '">'
                    . CardboardLayout::e($item['label']) . '</a>';

                continue;
            }

            $html .= self::navGroupHtml($item, $activeSection);
        }

        return $html;
    }

    /**
     * One group and its dropdown. A child that has children
     * of its own is a group again, one level in: recursing is
     * what keeps a nested group reachable instead of dropping
     * its links the way the one-level walk did.
     *
     * @param array{id: string, label: string, href: string, children: list<array{id: string, label: string, href: string, children: array}>, is_expanded: bool} $item
     */
    private static function navGroupHtml(array $item, string $activeSection): string
    {
        $buttonActive = $item['is_expanded'] ? ' m-nav__link--active' : '';
        $html = '<div class="m-nav__group" data-compact-group="' . CardboardLayout::e($item['id']) . '">'
            . '<button type="button" class="m-nav__link m-nav__link--group' . $buttonActive . '"'
            . ' aria-haspopup="true" aria-expanded="false">'
            . CardboardLayout::e($item['label'])
            . '<svg class="m-nav__chevron" xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>'
            . '</button>'
            . '<div class="m-nav__dropdown">';

        foreach ($item['children'] as $child) {
            if ([] !== $child['children']) {
                $html .= self::navGroupHtml($child, $activeSection);

                continue;
            }

            $childActive = self::linkActive($child, $activeSection);
            $html .= '<a class="m-nav__link m-nav__link--child' . $childActive . '" href="' . CardboardLayout::e($child['href']) . '">'
                . CardboardLayout::e($child['label']) . '</a>';
        }

        return $html . '</div></div>';
    }

    /**
     * The active class for one top-menu link.
     *
     * `is_current` is the service's answer, resolved once where the tree is
     * built. Comparing labels here instead marked every row that shares a name,
     * so the top menu pointed at two pages. Hand-built items carry no flag and
     * keep the old comparison.
     *
     * @param array{id: string, label: string, is_current?: bool} $item
     */
    private static function linkActive(array $item, string $activeSection): string
    {
        $isActive = array_key_exists('is_current', $item)
            ? (bool) $item['is_current']
            : (strtolower($item['label']) === $activeSection || $item['id'] === $activeSection);

        return $isActive ? ' m-nav__link--active' : '';
    }

    /**
     * The signed-in user's permission names, for the nav filter.
     *
     * Null when nobody is signed in, which the nav reads as "do not filter" —
     * the gate has already refused such a request, so this only keeps the
     * layout usable from a test or a CLI render.
     *
     * @return list<string>|null
     */
    private static function grantedPermissions(): ?array
    {
        try {
            $userId = CardboardServices::auth()->currentUserId();

            if (null === $userId) {
                return null;
            }

            $user = CardboardServices::users()->findById($userId);

            return null === $user ? null : $user->permissions();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function currentUserName(): string
    {
        try {
            $userId = CardboardServices::auth()->currentUserId();

            if (null === $userId) {
                return 'Guest';
            }

            $user = CardboardServices::users()->findById($userId);

            return null === $user ? 'Guest' : $user->name();
        } catch (\Throwable) {
            return 'Guest';
        }
    }

    private static function htmxScriptTag(): string
    {
        $path = AppPaths::instance()->public('dist/htmx.min.js');

        if (!is_file($path)) {
            return '';
        }

        return '<script src="/dist/htmx.min.js" defer></script>';
    }

    private static function htmxConfigScript(): string
    {
        $token = CsrfMiddleware::token();

        return '<script nonce="__CSP_NONCE_PLACEHOLDER__" data-csrf-token="' . CardboardLayout::e($token) . '">'
            . InlineJs::file('Modules/Cardboard/Interfaces/HTTP/assets/scripts/htmx-config.js')
            . '</script>';
    }
}
