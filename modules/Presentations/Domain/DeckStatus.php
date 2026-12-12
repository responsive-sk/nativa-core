<?php

declare(strict_types = 1);

namespace Modules\Presentations\Domain;

/**
 * DeckStatus — whether a deck is a public page or a draft.
 *
 * A backed enum rather than a constant list, for the reason `SlideLayout`
 * records: its cases own the two words the panel posts and the store holds,
 * and the label map beside them stops being a second spelling of the same
 * tokens.
 */
enum DeckStatus: string
{
    case Draft = 'draft';
    case Published = 'published';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Published => 'Published',
        };
    }
}
