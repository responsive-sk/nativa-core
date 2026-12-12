<?php

declare(strict_types = 1);

namespace Modules\Presentations\Domain;

/**
 * SlideSectionBackground — the optional colour behind one grid cell.
 *
 * The colour is the operator's, so the set is open, but its shape is owned
 * here: one six digit hex value with a leading `#`, stored lower case, or the
 * empty string for no colour. The ink is decided here too, because a pastel
 * cell and an almost black cell cannot share one text colour and the deck's
 * sheet should not read the value to choose.
 */
final class SlideSectionBackground
{
    /**
     * The stored form of a posted value, or null when it is not a colour.
     *
     * The empty string is the absence of a colour and stays a literal rather
     * than a constant: naming it would make every empty string in the tree a
     * second spelling of the name, and the ownership ledger charges for that.
     */
    public static function normalize(string $value): ?string
    {
        $value = trim($value);

        if ('' === $value) {
            return '';
        }

        return 1 === preg_match('/^#[0-9a-f]{6}$/i', $value) ? strtolower($value) : null;
    }

    /**
     * Whether the sheet should print dark ink on this colour.
     *
     * The weights are the eye's: green carries most of a colour's lightness.
     * The threshold is a plain number rather than a palette token, because
     * the colour is the operator's and only the contrast is the module's.
     */
    public static function isLight(string $color): bool
    {
        $red = hexdec(substr($color, 1, 2));
        $green = hexdec(substr($color, 3, 2));
        $blue = hexdec(substr($color, 5, 2));

        return (0.299 * $red + 0.587 * $green + 0.114 * $blue) / 255 >= 0.55;
    }
}
