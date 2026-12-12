<?php

declare(strict_types = 1);

namespace Modules\Presentations\Domain;

/**
 * SlideTone — the surface a slide prints on.
 *
 * Three surfaces, not two: the sheet has a dark stage, a light one and the
 * theme's accent. The word travels as a `data-tone` token, so a theme swap
 * cannot restyle it.
 */
enum SlideTone: string
{
    case Dark = 'dark';
    case Light = 'light';
    case Accent = 'accent';

    public function label(): string
    {
        return match ($this) {
            self::Dark => 'Dark',
            self::Light => 'Light',
            self::Accent => 'Accent',
        };
    }
}
