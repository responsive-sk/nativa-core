<?php

declare(strict_types = 1);

namespace Modules\Glossary\Application\Services;

use Modules\ContentLocale\Interfaces\HTTP\ContentLocaleServices;
use Modules\Core\Infrastructure\Paths\AppPaths;
use Modules\Glossary\Domain\Term;
use Modules\Markdown\Application\Services\MarkdownRenderer;

/**
 * GlossaryCatalog — the terms a glossary surface publishes, and nothing else.
 *
 * The corpus is markdown with front matter in `storage/glossary/` — the same
 * shape the blog uses, parsed by the same `extractFrontMatter()`: the default
 * locale owns the root and every other language a subdirectory
 * (`storage/glossary/en/`), which the ContentLocale mapper decides, not this
 * class.
 *
 * A term's front matter is deliberately thin:
 *
 *     ---
 *     term: "Taxonómia"
 *     aliases: ["taxonomy", "triedenie"]
 *     translation: "taxonomy"
 *     ---
 *
 * `term` is the displayed name (the filename would read as `taxonomia`),
 * `aliases` are the spellings that must not 404, and `translation` is the
 * paired slug in the other language. Everything else the page shows is the
 * body.
 *
 * A missing directory is an empty glossary, not an error: a deployment that
 * copied the module and no terms yet still renders its index.
 */
final readonly class GlossaryCatalog
{
    /** Longest definition the index renders for one term. */
    private const int DEFINITION_LIMIT = 180;

    private string $root;

    private MarkdownRenderer $renderer;

    /**
     * @param string|null $root Directory holding the terms — `storage/glossary`
     *                          by default. The seam exists so a test can read a
     *                          fixture without touching the tree.
     */
    public function __construct(?string $root = null)
    {
        $this->root = $root ?? (string) AppPaths::instance()->storage(GlossaryUrl::FAMILY);
        $this->renderer = new MarkdownRenderer();
    }

    /**
     * Every published term in a locale, ordered by the displayed name.
     *
     * @return list<Term>
     */
    public function all(string $locale): array
    {
        $directory = $this->directory($locale);

        if (!is_dir($directory)) {
            return [];
        }

        $terms = [];

        foreach (glob($directory . DIRECTORY_SEPARATOR . '*.md') ?: [] as $file) {
            $slug = basename($file, '.md');

            if (1 !== preg_match('/^[a-z0-9][a-z0-9_-]*$/', $slug)) {
                continue;
            }

            $term = $this->read($slug, $file);

            if (null !== $term) {
                $terms[] = $term;
            }
        }

        usort(
            $terms,
            static fn (Term $left, Term $right): int => strcasecmp($left->term, $right->term),
        );

        return $terms;
    }

    /**
     * The term a path segment names, by slug or by alias.
     */
    public function find(string $locale, string $segment): ?Term
    {
        foreach ($this->all($locale) as $term) {
            if ($term->answersTo($segment)) {
                return $term;
            }
        }

        return null;
    }

    /**
     * The paired term in the other language, when the content declares one.
     *
     * A pair is `translation:` on one side and its mirror on the other; this
     * reads the declared slug and then resolves it through the same catalog, so
     * a typo in the field is an absent alternate link rather than a 404 link.
     */
    public function translation(Term $term, string $otherLanguage): ?Term
    {
        if (null === $term->translation || '' === $term->translation) {
            return null;
        }

        return $this->find(GlossaryUrl::localeCode($otherLanguage), $term->translation);
    }

    /** Last modification time of the locale's terms, or null when it has none. */
    public function updatedAt(string $locale): ?int
    {
        $directory = $this->directory($locale);

        if (!is_dir($directory)) {
            return null;
        }

        $times = array_filter(array_map(
            static fn (string $file): int|false => filemtime($file),
            glob($directory . DIRECTORY_SEPARATOR . '*.md') ?: [],
        ), static fn (int|false $time): bool => is_int($time));

        return [] === $times ? null : max($times);
    }

    /** Absolute path of one term's file, whether or not it exists yet. */
    public function fileFor(string $locale, string $slug): string
    {
        return $this->directory($locale) . DIRECTORY_SEPARATOR . $slug . '.md';
    }

    /**
     * `storage/glossary` for the default locale, `storage/glossary/en` for the
     * other one — the mapper's rule, read with an empty family name so the
     * subdirectory is the only part this class has to join.
     */
    public function directory(string $locale): string
    {
        $sub = trim(
            str_replace('/', DIRECTORY_SEPARATOR, ContentLocaleServices::mapper()->directory('', $locale)),
            DIRECTORY_SEPARATOR,
        );

        return '' === $sub ? $this->root : $this->root . DIRECTORY_SEPARATOR . $sub;
    }

    private function read(string $slug, string $file): ?Term
    {
        $source = @file_get_contents($file);

        if (false === $source) {
            return null;
        }

        $parsed = $this->renderer->extractFrontMatter($source);
        $meta = $parsed['meta'];
        $body = trim($parsed['body']);

        if ('' === $body) {
            return null;
        }

        $term = is_string($meta['term'] ?? null) && '' !== trim($meta['term'])
            ? trim($meta['term'])
            : ucfirst(str_replace(['-', '_'], ' ', $slug));

        return new Term(
            slug: $slug,
            term: $term,
            body: $body,
            definition: $this->definition($body),
            aliases: $this->aliases($meta['aliases'] ?? null),
            translation: is_string($meta['translation'] ?? null) && '' !== trim($meta['translation'])
                ? trim($meta['translation'])
                : null,
        );
    }

    /**
     * @return list<string>
     */
    private function aliases(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $aliases = [];

        foreach ($raw as $alias) {
            if (is_string($alias) && '' !== trim($alias)) {
                $aliases[] = trim($alias);
            }
        }

        return $aliases;
    }

    /**
     * The opening prose paragraph, as one plain line for the index card.
     *
     * Structure is skipped rather than quoted: a term whose body opens with a
     * heading or a list would otherwise put `##` or `-` on the index.
     */
    private function definition(string $body): string
    {
        foreach (preg_split('/\n\s*\n/', $body) ?: [] as $paragraph) {
            $line = trim($paragraph);

            if ('' === $line || !$this->isProse($line)) {
                continue;
            }

            return $this->shorten($this->plainText($line));
        }

        return '';
    }

    private function isProse(string $text): bool
    {
        foreach (['#', '```', '>', '|', '-', '*', '<', '!'] as $marker) {
            if (str_starts_with($text, $marker)) {
                return false;
            }
        }

        return 1 !== preg_match('/^\d+\./', $text);
    }

    /** Inline markup resolved and whitespace collapsed. */
    private function plainText(string $text): string
    {
        $text = (string) preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $text);
        $text = str_replace(['**', '__', '`'], '', $text);

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    private function shorten(string $text): string
    {
        if (mb_strlen($text) <= self::DEFINITION_LIMIT) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, self::DEFINITION_LIMIT - 1)) . '…';
    }
}
