<?php

declare(strict_types = 1);

namespace Modules\Media\Domain\Model;

/**
 * MediaGallery — one named, ordered selection of image references.
 *
 * A gallery is a fact about the library, not a page: it has a slug so a
 * Markdown block can name it, and a title an editor reads. The items live in
 * `media_gallery_items` and are read through the repository, because a list
 * page only needs the count.
 *
 * `slug` is stored as given after trimming. It is validated by the service
 * against `[a-z0-9][a-z0-9-]{0,79}` rather than normalised, so a title typed
 * with an uppercase letter is refused instead of silently becoming another
 * slug than the editor asked for.
 */
final readonly class MediaGallery
{
    public function __construct(
        private string $id,
        private string $slug,
        private string $title,
        private int $itemCount = 0,
        private string $createdAt = '',
        private string $updatedAt = '',
    ) {
    }

    public static function create(string $slug, string $title): self
    {
        $now = gmdate('Y-m-d H:i:s');

        return new self(
            id: bin2hex(random_bytes(16)),
            slug: $slug,
            title: $title,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: self::s($row['id'] ?? ''),
            slug: self::s($row['slug'] ?? ''),
            title: self::s($row['title'] ?? ''),
            itemCount: self::i($row['item_count'] ?? 0),
            createdAt: self::s($row['created_at'] ?? ''),
            updatedAt: self::s($row['updated_at'] ?? ''),
        );
    }

    private static function s(mixed $value): string
    {
        return is_string($value) ? $value : (is_scalar($value) ? (string) $value : '');
    }

    private static function i(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }

    public function id(): string
    {
        return $this->id;
    }

    public function slug(): string
    {
        return $this->slug;
    }

    public function title(): string
    {
        return $this->title;
    }

    /**
     * How many items the gallery holds, when the query asked for the count.
     */
    public function itemCount(): int
    {
        return $this->itemCount;
    }

    public function createdAt(): string
    {
        return $this->createdAt;
    }

    public function updatedAt(): string
    {
        return $this->updatedAt;
    }
}
