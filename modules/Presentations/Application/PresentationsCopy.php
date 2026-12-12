<?php

declare(strict_types = 1);

namespace Modules\Presentations\Application;

use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;

/**
 * PresentationsCopy — the module's own UI words, one array per locale.
 *
 * A deck's content is authored per locale; the controls, the index and the
 * help are the module's, and they belong here rather than in the deck rows.
 * The deck's fields never carry an em dash, and neither does this file: the
 * rule has one owner and it covers the whole module.
 */
final class PresentationsCopy
{
    /**
     * The module's two languages, keyed by canonical code. A bare `sk` or `en`
     * in a URL resolves through the mapper, so the copy is chosen by data rather
     * than by a prefix test that spells the language it looks for.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function copies(): array
    {
        return [
        'en_US' => [
                'index_title' => 'Presentations',
                'index_lead' => 'Decks we send when the page is not enough. Open one fullscreen, or read it as a page.',
                'index_empty' => 'No published deck yet.',
                'index_meta_one' => '1 slide',
                'index_meta_many' => '%d slides',
                'open' => 'Open the deck',
                'back' => 'All presentations',
                'deck_controls' => 'Presentation controls',
                'prev' => 'Previous slide',
                'next' => 'Next slide',
                'fullscreen' => 'Fullscreen',
                'pause' => 'Pause',
                'play' => 'Play',
                'scroll' => 'Scroll down',
                'notes' => 'Speaker notes',
                'close' => 'Close',
                'notes_title' => 'Speaker notes',
                'notes_empty' => 'No notes for this slide.',
                'help' => 'Keyboard help',
                'help_title' => 'Keyboard',
                'help_keys' => ['Next: right arrow, space or page down', 'Previous: left arrow, page up', 'First and last: Home and End', 'Fullscreen: F', 'Play and pause: P', 'Notes: N', 'This help: ?'],
                'no_slides' => 'This deck has no slides yet.',
                'not_found_title' => 'Deck not found',
                'not_found_text' => 'The presentation you are looking for does not exist or is not published.',
                'slides' => 'slides',
                'slide' => 'Slide',
        ],
        'sk_SK' => [
            'index_title' => 'Prezentácie',
            'index_lead' => 'Decky, ktoré posielame, keď stránka nestačí. Otvoríte ich na celú obrazovku alebo si ich prečítate ako stránku.',
            'index_empty' => 'Zatiaľ nie je publikovaný žiadny deck.',
            'index_meta_one' => '1 slide',
            'index_meta_many' => '%d slidov',
            'open' => 'Otvoriť prezentáciu',
            'back' => 'Všetky prezentácie',
            'deck_controls' => 'Ovládanie prezentácie',
            'prev' => 'Predchádzajúci slide',
            'next' => 'Ďalší slide',
            'fullscreen' => 'Celá obrazovka',
            'pause' => 'Pozastaviť',
            'play' => 'Prehrať',
            'scroll' => 'Posunúť nižšie',
            'notes' => 'Poznámky rečníka',
            'close' => 'Zavrieť',
            'notes_title' => 'Poznámky rečníka',
            'notes_empty' => 'K tomuto slidu nie sú poznámky.',
            'help' => 'Klávesové skratky',
            'help_title' => 'Klávesy',
            'help_keys' => ['Ďalej: šípka vpravo, medzerník alebo Page Down', 'Späť: šípka vľavo, Page Up', 'Prvý a posledný: Home a End', 'Celá obrazovka: F', 'Prehrávanie a pauza: P', 'Poznámky: N', 'Táto nápoveda: ?'],
            'no_slides' => 'Tento deck zatiaľ nemá žiadne slidy.',
            'not_found_title' => 'Prezentácia neexistuje',
            'not_found_text' => 'Prezentácia, ktorú hľadáte, neexistuje alebo nie je publikovaná.',
            'slides' => 'slidov',
            'slide' => 'Slide',
        ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function for(string $locale): array
    {
        $mapper = ContentLocaleServices::mapper();
        $copies = self::copies();

        return $copies[$mapper->code($locale)] ?? $copies[$mapper->defaultLocale()];
    }

    /**
     * One UI string, or '' when the locale does not have the key.
     *
     * @param array<string, mixed> $copy
     */
    public static function text(array $copy, string $key): string
    {
        $value = $copy[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * @param array<string, mixed> $copy
     */
    public static function slideCount(array $copy, int $count): string
    {
        $many = self::text($copy, 'index_meta_many');

        return 1 === $count ? self::text($copy, 'index_meta_one') : sprintf($many, $count);
    }
}
