<?php

declare(strict_types = 1);

namespace Modules\Presentations\Interfaces\CLI\Command;

use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Core\Interfaces\CLI\CommandOptions;
use Modules\Presentations\Application\Port\DeckMarkdown;
use Modules\Presentations\Application\Services\PresentationService;
use RuntimeException;

/**
 * bin/nativa presentations:export — every deck as one Markdown file.
 *
 * The command owns the directory walk and the file writes; the codec owns the
 * bytes, and `PresentationService::portable()` owns how a row, its slides and
 * their cells become one document. Three queries per deck rather than one per slide,
 * because a deck's cells are one map and a loop would ask the store the same
 * question once per slide.
 *
 * A file it wrote before is overwritten: an export is a snapshot of the tree
 * as it is now, not an archive. The directory is `<dir>/<locale>/<slug>.md`,
 * the same identity the import reads back.
 */
final class ExportPresentationsCommand
{
    private readonly PresentationService $service;

    private readonly DeckMarkdown $codec;

    public function __construct(?PresentationService $service = null, ?DeckMarkdown $codec = null)
    {
        $this->service = $service ?? new PresentationService();
        $this->codec = $codec ?? new DeckMarkdown();
    }

    /**
     * @param list<string> $argv the command's own arguments, index 0 being the
     *                           command name
     *
     * @return int 0 when every deck was written, 1 on a bad argument or a
     *             failed write
     */
    public function run(array $argv, CliOutput $output): int
    {
        try {
            $parsed = CommandOptions::parse(array_slice($argv, 1), ['locale', 'slug']);
        } catch (RuntimeException $e) {
            $output->writeln('presentations:export: ' . $e->getMessage());

            return 1;
        }

        if ([] === $parsed['positional']) {
            $output->writeln('presentations:export: a directory is required.');

            return 1;
        }

        if (count($parsed['positional']) > 1) {
            $output->writeln(sprintf('presentations:export: unexpected argument "%s".', $parsed['positional'][1]));

            return 1;
        }

        $locale = null;
        $localeOption = CommandOptions::value($parsed['options'], 'locale');

        if (null !== $localeOption) {
            $locale = $this->locale($localeOption);

            if (null === $locale) {
                $output->writeln(sprintf(
                    'presentations:export: unknown locale "%s"; known: %s',
                    $localeOption,
                    implode(', ', ContentLocaleServices::mapper()->locales()),
                ));

                return 1;
            }
        }

        $slug = CommandOptions::value($parsed['options'], 'slug') ?? '';
        $directory = rtrim($parsed['positional'][0], '/');
        $decks = $this->service->all($locale);

        if ('' !== $slug) {
            $decks = array_values(array_filter(
                $decks,
                static fn (array $deck): bool => $deck['slug'] === $slug,
            ));
        }

        if ([] === $decks) {
            $output->writeln(sprintf(
                'presentations:export: no deck matches %s.',
                '' === $slug ? 'this tree' : 'slug "' . $slug . '"',
            ));

            return 1;
        }

        $written = 0;
        $failed = 0;

        foreach ($decks as $deck) {
            $path = $directory . '/' . $deck['locale'] . '/' . $deck['slug'] . '.md';
            $folder = dirname($path);

            if (!is_dir($folder) && !mkdir($folder, 0o775, true) && !is_dir($folder)) {
                $output->writeln('Failed to create ' . $folder);

                $failed++;

                continue;
            }

            if (false === file_put_contents($path, $this->codec->write($this->service->portable($deck)))) {
                $output->writeln('Failed to write ' . $path);

                $failed++;

                continue;
            }

            $output->writeln('Wrote ' . $path);

            $written++;
        }

        $output->writeln(sprintf('Exported %d deck(s) to %s.', $written, $directory));

        return 0 === $failed ? 0 : 1;
    }

    /**
     * The canonical locale of an option, or null when the site does not speak
     * it. `ContentLocaleMapper::code()` answers the default for an unknown
     * value, so the check is what keeps a typo from exporting every deck.
     */
    private function locale(string $raw): ?string
    {
        $mapper = ContentLocaleServices::mapper();
        $code = $mapper->code($raw);

        return $raw === $code || $raw === $mapper->languageCode($code) ? $code : null;
    }
}
