<?php

declare(strict_types = 1);

namespace Modules\Cardboard\Interfaces\HTTP;

use Modules\Core\Application\Services\View\InlineJs;

/**
 * MarkTabs — a panel form split into tabs, with every field still in the document.
 *
 * The shape is the one the slide editor measured (Boot 88): the bar is buttons,
 * not links, because the panels are one form and a navigation would throw away
 * what the operator typed; each panel is a section the script hides, so a page
 * whose script did not run shows them stacked and the POST reads the same
 * fields either way; `?stage=` names the panel a reload comes back to.
 *
 * One owner for that pattern: an editor passes its tabs and its opening tab,
 * and nothing else in the tree re-spells the bar or the panel.
 */
final class MarkTabs
{
    /**
     * The bar and its panels, in the order the work is read.
     *
     * @param list<array{key: string, title: string, body: string, class?: string}> $tabs
     * @param string                                                               $active the key of the panel the page opens on
     * @param string                                                               $label  the bar's accessible name
     */
    public static function render(array $tabs, string $active, string $label): string
    {
        $buttons = '';
        $panels = '';

        foreach ($tabs as $tab) {
            $on = $tab['key'] === $active;
            $key = CardboardLayout::e($tab['key']);

            $buttons .= '<button type="button" class="m-tabs__btn' . ($on ? ' m-tabs__btn--active' : '') . '"'
                . ' id="tab-' . $key . '" data-tab="' . $key . '"'
                . ' role="tab" aria-controls="panel-' . $key . '"'
                . ' aria-selected="' . ($on ? 'true' : 'false') . '"'
                . ' tabindex="' . ($on ? '0' : '-1') . '">'
                . CardboardLayout::e($tab['title']) . '</button>';

            // Not `m-tab-panel`: the theme hides that class until its own
            // script adds `--active`, which would make a no-script page show
            // nothing. The panel is a plain section, and the script is what
            // hides the ones behind the open tab.
            $panels .= '<section class="' . CardboardLayout::e($tab['class'] ?? 'mark-tab-panel') . '"'
                . ' id="panel-' . $key . '" data-tab-panel="' . $key . '" role="tabpanel"'
                . ' aria-labelledby="tab-' . $key . '">' . $tab['body'] . '</section>';
        }

        return '<div class="m-tabs" data-mark-tabs>'
            . '<div class="m-tabs__bar" role="tablist" aria-label="' . CardboardLayout::e($label) . '">'
            . $buttons
            . '</div>'
            . $panels
            . '</div>';
    }

    /**
     * The panel a page opens on.
     *
     * A refused save names the tab that holds the refused field, so the message
     * and the control it names share one view. A key the form does not render
     * falls back to the editor's own opening tab, never to a blank page.
     *
     * @param list<array{key: string, title: string, body: string, class?: string}> $tabs
     */
    public static function active(array $tabs, ?string $refused, string $fallback): string
    {
        foreach ($tabs as $tab) {
            if ($tab['key'] === $refused) {
                return $tab['key'];
            }
        }

        foreach ($tabs as $tab) {
            if ($tab['key'] === $fallback) {
                return $tab['key'];
            }
        }

        return $tabs[0]['key'] ?? $fallback;
    }

    /**
     * The switch script, inline like every other panel script (CSP nonce).
     */
    public static function script(): string
    {
        return CardboardLayout::script(
            InlineJs::file('Modules/Cardboard/Interfaces/HTTP/assets/scripts/mark-tabs.js'),
        );
    }
}
