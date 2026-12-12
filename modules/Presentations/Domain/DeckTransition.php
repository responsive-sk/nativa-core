<?php

declare(strict_types = 1);

namespace Modules\Presentations\Domain;

/**
 * DeckTransition — how one slide replaces the one before it.
 *
 * `none` cuts rather than composites, which is what a deck with a video or a
 * low powered projector needs, so it is a case of its own and the default.
 */
enum DeckTransition: string
{
    case None = 'none';
    case Fade = 'fade';
    case Rise = 'rise';

    public function label(): string
    {
        return match ($this) {
            self::None => 'None',
            self::Fade => 'Crossfade',
            self::Rise => 'Rise',
        };
    }
}
