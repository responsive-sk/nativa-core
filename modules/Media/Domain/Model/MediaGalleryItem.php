<?php

declare(strict_types = 1);

namespace Modules\Media\Domain\Model;

/**
 * MediaGalleryItem — one image reference inside a gallery.
 *
 * The reference is a URL, not an asset id: Blog and Pages already store a
 * picked image as a URL, and the client's 23 gallery photos are served by the
 * blog-image route rather than by the upload route. A stored URL is what lets
 * both sources sit in one gallery.
 *
 * `position` is an integer the editor controls. It is not an array index:
 * positions may tie, and the repository breaks a tie by id so the order is
 * stable even when two rows were saved with the same number.
 */
final readonly class MediaGalleryItem
{
    public function __construct(
        private string $id,
        private string $galleryId,
        private string $url,
        private string $alt,
        private int $position,
        private string $createdAt = '',
    ) {
    }

    public static function create(string $galleryId, string $url, string $alt, int $position): self
    {
        return new self(
            id: bin2hex(random_bytes(16)),
            galleryId: $galleryId,
            url: $url,
            alt: $alt,
            position: $position,
            createdAt: gmdate('Y-m-d H:i:s'),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: self::s($row['id'] ?? ''),
            galleryId: self::s($row['gallery_id'] ?? ''),
            url: self::s($row['url'] ?? ''),
            alt: self::s($row['alt'] ?? ''),
            position: self::i($row['position'] ?? 0),
            createdAt: self::s($row['created_at'] ?? ''),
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

    public function galleryId(): string
    {
        return $this->galleryId;
    }

    public function url(): string
    {
        return $this->url;
    }

    public function alt(): string
    {
        return $this->alt;
    }

    public function position(): int
    {
        return $this->position;
    }

    public function createdAt(): string
    {
        return $this->createdAt;
    }
}
