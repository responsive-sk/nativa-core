<?php

declare(strict_types = 1);

namespace Modules\Core\Domain;

use InvalidArgumentException;

/**
 * DiscoveryEntry — one artifact a module advertises in `/.well-known/ard.json`.
 *
 * An ARD entry is `identifier`, `displayName`, `type` and exactly one of `url`
 * or `data`; `representativeQueries` is the term a registry ranks by, so an
 * entry without one is valid and invisible. The contributor answers with the
 * parts it owns — the name, the display name, the media type, its own path and
 * the queries — and `DiscoveryManifestAction` owns the three it can only build
 * from the request: the `urn:air:` publisher segment, the absolute URL and the
 * JSON shape.
 *
 * The path is relative to the site root, for the same reason a sitemap path is:
 * a contributor answers from its own routes, not from the host it is served on.
 * A path that cannot be trusted is rejected rather than advertised, because an
 * entry that points at an absolute URL, a traversal or a query teaches a
 * registry a defect.
 */
final readonly class DiscoveryEntry
{
    /**
     * @param string       $name        the URN name segment, e.g. `llms-txt`
     * @param string       $displayName the human-readable name
     * @param string       $type        the IANA media type of the artifact
     * @param string       $path        the root-relative path that serves it
     * @param string       $description one line about the artifact
     * @param list<string> $queries     sample queries the artifact can serve
     *
     * @throws InvalidArgumentException when a field cannot be advertised as given
     */
    public function __construct(
        public string $name,
        public string $displayName,
        public string $type,
        public string $path,
        public string $description = '',
        public array $queries = [],
    ) {
        if (1 !== preg_match('/^[a-z0-9][a-z0-9-]*$/', $name)) {
            throw new InvalidArgumentException(sprintf(
                'Discovery entry name must be a lowercase URN segment, got "%s".',
                $name,
            ));
        }

        if (1 !== preg_match('~^[a-z0-9][a-z0-9!#$&^_.+-]*/[a-z0-9][a-z0-9!#$&^_.+-]*$~', $type)) {
            throw new InvalidArgumentException(sprintf(
                'Discovery entry "%s" must carry an IANA media type, got "%s".',
                $name,
                $type,
            ));
        }

        self::assertText($name, 'displayName', $displayName);
        self::assertPath($name, $path);

        if ('' !== $description) {
            self::assertText($name, 'description', $description);
        }

        foreach ($queries as $query) {
            self::assertText($name, 'representativeQueries', $query);
        }
    }

    /**
     * One line, no leading or trailing blank: a display name or a query is
     * copy a registry shows, and a stored newline turns one entry term into
     * two lines a reader parses separately.
     */
    private static function assertText(string $name, string $field, string $value): void
    {
        if ('' === trim($value) || 1 === preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new InvalidArgumentException(sprintf(
                'Discovery entry "%s" needs a single-line %s, got "%s".',
                $name,
                $field,
                addcslashes($value, "\0..\37\177"),
            ));
        }
    }

    private static function assertPath(string $name, string $path): void
    {
        if ('' === $path
            || !str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || str_contains($path, '://')
            || str_contains($path, '..')
            || str_contains($path, '?')
            || str_contains($path, '#')
            || 1 === preg_match('/[\x00-\x20]/', $path)
        ) {
            throw new InvalidArgumentException(sprintf(
                'Discovery entry "%s" needs a safe root-relative path, got "%s".',
                $name,
                $path,
            ));
        }
    }
}
