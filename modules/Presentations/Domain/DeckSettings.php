<?php

declare(strict_types = 1);

namespace Modules\Presentations\Domain;

/**
 * DeckSettings: the rule a deck's clock follows.
 *
 * The closed sets became enums (`DeckStatus`, `DeckTransition`, `SlideTone`),
 * because the ownership ledger asks for cases rather than a constant list. The
 * interval is a range, not a set, so it stays a rule with one owner: the panel
 * refuses a value here and an import asks the same method, which is what keeps
 * a file the panel accepts from being refused by a file the panel wrote.
 *
 * The bounds are literals inside the class because they are the rule itself;
 * the sentence is a copy in the error text, which is why both the check and
 * the wording live here rather than at the two call sites.
 */
final class DeckSettings
{
    /**
     * Off, or 4 to 30 seconds. A one second clock is a flicker, not a deck.
     */
    public static function isAutoplay(int $seconds): bool
    {
        return 0 === $seconds || ($seconds >= 4 && $seconds <= 30);
    }

    /**
     * The rule as the sentence the panel and an import both print.
     */
    public static function autoplayRule(): string
    {
        return '0 (off) or 4 to 30 seconds';
    }
}
