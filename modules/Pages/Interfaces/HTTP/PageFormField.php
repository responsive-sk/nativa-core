<?php

declare(strict_types = 1);

namespace Modules\Pages\Interfaces\HTTP;

use Modules\Cardboard\Infrastructure\Registry\FieldChoiceRegistry;
use Modules\Cardboard\Interfaces\HTTP\CardboardLayout;

/**
 * PageFormField — the editor's embedded-form control.
 *
 * With Forms installed the slug is picked from the definitions of the page's
 * locale; without it the field stays the text input it always was, so a
 * kernel-only tree still edits a page. A slug the list does not carry is kept
 * as a selected option rather than dropped: the field's job is to survive a
 * save, and an unrelated edit must not unlink the form by quietly choosing
 * something else.
 */
final class PageFormField
{
    public static function render(string $current, string $locale): string
    {
        $choices = FieldChoiceRegistry::forField('form', $locale);

        if (null === $choices) {
            return '<label for="form">Embedded form slug (optional)</label>'
                . '<input type="text" id="form" name="form" value="' . CardboardLayout::e($current) . '" placeholder="contact" maxlength="80">';
        }

        $options = '';
        $known = false;

        foreach ($choices as $choice) {
            $value = $choice['value'];
            $selected = $value === $current;
            $known = $known || $selected;

            $options .= '<option value="' . CardboardLayout::e($value) . '"'
                . ($selected ? ' selected' : '') . '>'
                . CardboardLayout::e($choice['label']) . '</option>';
        }

        if ('' !== $current && !$known) {
            $options .= '<option value="' . CardboardLayout::e($current) . '" selected>'
                . CardboardLayout::e($current) . ' (not in this locale)</option>';
        }

        return '<label for="form">Embedded form</label>'
            . '<select id="form" name="form"><option value="">None</option>' . $options . '</select>';
    }
}
