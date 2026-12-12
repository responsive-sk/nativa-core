<?php

declare(strict_types = 1);

namespace Modules\Glossary\Application\Services;

/**
 * GlossaryWriter — the panel's write half of the glossary.
 *
 * The catalog reads; this saves and deletes. A term's slug is its file name
 * (`storage/glossary/taxonomia.md`), so a rename is a delete plus a save and
 * the caller decides when that is right. The front matter shape is the one
 * `GlossaryCatalog` reads: `term`, `aliases`, `translation`, nothing else, so
 * the file the panel writes and the file a person edits by hand cannot drift.
 */
final readonly class GlossaryWriter
{
    public function __construct(private GlossaryCatalog $catalog = new GlossaryCatalog())
    {
    }

    /**
     * Write one term, replacing whatever stood at the slug before.
     *
     * @param array{slug: string, term: string, body: string, aliases: list<string>, translation: string} $fields
     *
     * @return string|null the written slug, or null when the input is refused
     */
    public function save(string $locale, array $fields): ?string
    {
        $slug = trim($fields['slug']);
        $term = trim($fields['term']);
        $body = trim($fields['body']);

        if (!$this->isSafeSlug($slug) || '' === $term || '' === $body) {
            return null;
        }

        $directory = $this->catalog->directory($locale);

        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            return null;
        }

        $contents = $this->serialize($term, $fields['aliases'], trim($fields['translation']), $body);

        return false === file_put_contents($this->catalog->fileFor($locale, $slug), $contents, LOCK_EX)
            ? null
            : $slug;
    }

    /**
     * Remove one term. An absent file is not an error: the panel asked for the
     * term to be gone, and it is.
     */
    public function delete(string $locale, string $slug): bool
    {
        if (!$this->isSafeSlug($slug)) {
            return false;
        }

        $file = $this->catalog->fileFor($locale, $slug);

        if (!is_file($file)) {
            return true;
        }

        return @unlink($file);
    }

    /**
     * Would a rename land on a term that is already there?
     */
    public function taken(string $locale, string $slug, ?string $except = null): bool
    {
        if ($slug === $except) {
            return false;
        }

        return null !== $this->catalog->find($locale, $slug)
            || is_file($this->catalog->fileFor($locale, $slug));
    }

    /** A slug is a file name and a URL segment: lowercase, ASCII, dashes. */
    public function isSafeSlug(string $slug): bool
    {
        return 1 === preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug);
    }

    /**
     * @param list<string> $aliases
     */
    private function serialize(string $term, array $aliases, string $translation, string $body): string
    {
        $lines = ["---"];

        $lines[] = 'term: ' . $this->quoted($term);

        $aliases = array_values(array_filter(
            array_map(static fn (string $alias): string => trim($alias), $aliases),
            static fn (string $alias): bool => '' !== $alias && $alias !== $term,
        ));

        if ([] !== $aliases) {
            $lines[] = 'aliases: [' . implode(', ', array_map($this->quoted(...), array_unique($aliases))) . ']';
        }

        if ('' !== $translation) {
            $lines[] = 'translation: ' . $this->quoted($translation);
        }

        $lines[] = '---';

        return implode("\n", $lines) . "\n\n" . $body . "\n";
    }

    private function quoted(string $value): string
    {
        return '"' . addcslashes($value, "\\\"") . '"';
    }
}
