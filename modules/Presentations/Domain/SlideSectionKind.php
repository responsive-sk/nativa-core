<?php

declare(strict_types = 1);

namespace Modules\Presentations\Domain;

/**
 * SlideSectionKind — the closed set of things one grid cell may hold.
 *
 * The renderer switches on these cases, so a kind outside the set has no
 * branch to fall into: the panel refuses it and the renderer drops the row
 * rather than printing its words unstyled. A heading is a word, not a
 * document, so it is escaped and not passed through Markdown.
 */
enum SlideSectionKind: string
{
    case Heading = 'heading';
    case Text = 'text';
    case Quote = 'quote';
    case Media = 'media';

    public function label(): string
    {
        return match ($this) {
            self::Heading => 'Heading',
            self::Text => 'Text',
            self::Quote => 'Quote',
            self::Media => 'Media',
        };
    }
}
