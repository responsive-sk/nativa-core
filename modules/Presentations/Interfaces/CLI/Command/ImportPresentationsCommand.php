<?php

declare(strict_types = 1);

namespace Modules\Presentations\Interfaces\CLI\Command;

use InvalidArgumentException;
use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Core\Interfaces\CLI\CommandOptions;
use Modules\Presentations\Application\Port\DeckMarkdown;
use Modules\Presentations\Application\Services\PresentationPageCache;
use Modules\Presentations\Application\Services\PresentationService;
use RuntimeException;

/**
 * bin/nativa presentations:import — decks from a directory of Markdown.
 *
 * Two passes, and the order is the contract. The first parses and validates
 * every file, so a directory with one bad file changes nothing; the second
 * writes deck by deck, each through `writeDeck()` and therefore in one
 * transaction. A refused file is named with its line, never guessed at.
 *
 * A deck is matched by locale and slug, the pair the file's path carries,
 * never by a row id: an export from another tree has no ids to trust. An
 * existing deck is replaced only with `--force`, and `--dry-run` runs the
 * first pass plus the collision report and writes nothing.
 */
final class ImportPresentationsCommand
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
     * @return int 0 when every file landed, 1 on a refused file or a skipped
     *             deck that needed `--force`
     */
    public function run(array $argv, CliOutput $output): int
    {
        try {
            $parsed = CommandOptions::parse(array_slice($argv, 1), [], ['force', 'dry-run']);
        } catch (RuntimeException $e) {
            $output->writeln('presentations:import: ' . $e->getMessage());

            return 1;
        }

        if ([] === $parsed['positional']) {
            $output->writeln('presentations:import: a directory is required.');

            return 1;
        }

        if (count($parsed['positional']) > 1) {
            $output->writeln(sprintf('presentations:import: unexpected argument "%s".', $parsed['positional'][1]));

            return 1;
        }

        $directory = rtrim($parsed['positional'][0], '/');

        if (!is_dir($directory)) {
            $output->writeln('presentations:import: not a directory: ' . $directory);

            return 1;
        }

        $files = $this->files($directory);

        if ([] === $files) {
            $output->writeln('No Markdown files under ' . $directory);

            return 1;
        }

        $force = array_key_exists('force', $parsed['options']);
        $dryRun = array_key_exists('dry-run', $parsed['options']);

        // Pass one: parse and validate the whole directory before the first
        // write, so one refused file cannot leave half a tree imported.
        $decks = [];
        $refused = [];

        foreach ($files as $path) {
            $markdown = file_get_contents($path);

            if (!is_string($markdown)) {
                $refused[] = $path . ': the file could not be read';

                continue;
            }

            try {
                $decks[] = ['path' => $path, 'file' => $this->codec->read($markdown, $path)];
            } catch (InvalidArgumentException $e) {
                $refused[] = $e->getMessage();
            }
        }

        if ([] !== $refused) {
            foreach ($refused as $message) {
                $output->writeln('Refused: ' . $message);
            }

            $output->writeln(sprintf('%d file(s) refused; nothing was written.', count($refused)));

            return 1;
        }

        // Pass two: write. A collision without --force is reported and left
        // alone, and it is a failure, because the operator asked for a file to
        // land and it did not.
        $created = 0;
        $replaced = 0;
        $skipped = 0;
        $written = false;

        foreach ($decks as $entry) {
            $file = $entry['file'];
            $existing = $this->service->findBySlug($file['slug'], $file['locale'], false);

            if (null !== $existing && !$force) {
                $skipped++;
                $output->writeln(sprintf('Skipped %s: the deck exists; --force replaces it.', $entry['path']));

                continue;
            }

            if ($dryRun) {
                $output->writeln(sprintf(
                    'Would write %s (%s).',
                    $entry['path'],
                    null === $existing ? 'a new deck' : 'over an existing deck',
                ));

                if (null === $existing) {
                    $created++;
                } else {
                    $replaced++;
                }

                continue;
            }

            $id = $this->service->writeDeck(
                null === $existing ? null : (int) $existing['id'],
                $this->codec->deck($file),
                $this->codec->slides($file),
            );

            if ($this->codec->hero($file)) {
                $this->service->setHero($id, true);
            }

            foreach ($this->codec->droppedMedia($file) as $media) {
                $output->writeln('Kept a media path the deck cannot draw: ' . $media);
            }

            if (null === $existing) {
                $created++;
            } else {
                $replaced++;
            }

            $written = true;
        }

        if ($written) {
            PresentationPageCache::invalidate();
        }

        $output->writeln($dryRun
            ? sprintf('Dry run: would create %d deck(s), replace %d, skip %d.', $created, $replaced, $skipped)
            : sprintf('Imported %d deck(s), replaced %d, skipped %d.', $created, $replaced, $skipped));

        return 0 === $skipped ? 0 : 1;
    }

    /**
     * Every `*.md` below the directory, recursively and in path order, so two
     * runs over the same tree write the same decks in the same sequence.
     *
     * @return list<string>
     */
    private function files(string $directory): array
    {
        $found = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile() && 'md' === $item->getExtension()) {
                $found[] = $item->getPathname();
            }
        }

        sort($found);

        return $found;
    }
}
