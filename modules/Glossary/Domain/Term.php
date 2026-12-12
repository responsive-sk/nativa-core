<?php

declare(strict_types = 1);

namespace Modules\Glossary\Domain;

use Modules\Core\Domain\Slug;

/**
 * Term — one glossary entry as the catalog read it.
 *
 * The slug IS the file name (`storage/glossary/taxonomia.md`), which is the
 * same convention the blog uses for an article: one fact, one owner, and the
 * filename is the one that survives a rename of the title. `translation` holds
 * the other language's slug, so the pair is declared in the content and no
 * table has to keep the two files in step.
 */
final readonly class Term
{
    /**
     * @param list<string> $aliases   other spellings that resolve to this term
     * @param string|null  $translation the paired slug in the other language
     */
    public function __construct(
        public string $slug,
        public string $term,
        public string $body,
        public string $definition,
        public array $aliases = [],
        public ?string $translation = null,
    ) {
    }

    /**
     * Does this term answer to the requested path segment? The slug and every
     * alias are compared folded, so `/slovnik/taxonómia` reaches
     * `taxonomia` and a hand-typed spelling is not a 404.
     */
    public function answersTo(string $segment): bool
    {
        if (Slug::of($segment) === Slug::of($this->slug)) {
            return true;
        }

        foreach ($this->aliases as $alias) {
            if (Slug::of($segment) === Slug::of($alias)) {
                return true;
            }
        }

        return false;
    }
}
