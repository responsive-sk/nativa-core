<?php

declare(strict_types = 1);

namespace Modules\Media\Infrastructure\Persistence;

use Modules\Database\Contracts\ConnectionInterface;
use Modules\Media\Domain\Model\MediaGallery;
use Modules\Media\Domain\Model\MediaGalleryItem;

/**
 * MediaGalleryRepository — SQL for `media_galleries` and its items.
 *
 * The two tables are one aggregate: a gallery row without its items is a
 * selection with nothing in it, and an item without its gallery is a row the
 * panel can never reach. Deletion therefore lives in one method that removes
 * both, inside whatever transaction the service opened.
 *
 * Items are ordered by `position ASC, id ASC`. The second key is not
 * decoration: positions are edited by hand and may tie, and without it SQLite
 * is free to return the tied rows in any order, which would make a saved
 * gallery look different on two requests.
 */
final readonly class MediaGalleryRepository
{
    private const string SELECT_GALLERY = 'SELECT g.*,'
        . ' (SELECT COUNT(*) FROM media_gallery_items i WHERE i.gallery_id = g.id) AS item_count'
        . ' FROM media_galleries g';

    public function __construct(private ConnectionInterface $connection)
    {
    }

    /**
     * @return list<MediaGallery>
     */
    public function all(): array
    {
        $stmt = Statement::query(
            $this->connection,
            self::SELECT_GALLERY . ' ORDER BY g.title ASC, g.slug ASC',
        );

        $galleries = [];
        while (false !== ($row = $stmt->fetch(\PDO::FETCH_ASSOC))) {
            /** @var array<string, mixed> $row */
            $galleries[] = MediaGallery::fromRow($row);
        }

        return $galleries;
    }

    public function findById(string $id): ?MediaGallery
    {
        return $this->findOne('g.id = :value', $id);
    }

    public function findBySlug(string $slug): ?MediaGallery
    {
        return $this->findOne('g.slug = :value', $slug);
    }

    public function insert(MediaGallery $gallery): void
    {
        $stmt = Statement::prepare($this->connection, <<<'SQL'
                INSERT INTO media_galleries (id, slug, title, created_at, updated_at)
                VALUES (:id, :slug, :title, :created_at, :updated_at)
            SQL);

        $stmt->execute([
            ':id'         => $gallery->id(),
            ':slug'       => $gallery->slug(),
            ':title'      => $gallery->title(),
            ':created_at' => $gallery->createdAt(),
            ':updated_at' => $gallery->updatedAt(),
        ]);
    }

    public function updateTitle(string $id, string $title): bool
    {
        $stmt = Statement::prepare(
            $this->connection,
            'UPDATE media_galleries SET title = :title, updated_at = :updated_at WHERE id = :id',
        );
        $stmt->execute([
            ':title'      => $title,
            ':updated_at' => gmdate('Y-m-d H:i:s'),
            ':id'         => $id,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Delete a gallery and its items. Returns how many item rows were removed.
     *
     * The caller owns the transaction: a gallery row that vanished while its
     * items stayed would be an orphan no screen can reach.
     */
    public function deleteWithItems(string $id): int
    {
        $items = Statement::prepare(
            $this->connection,
            'DELETE FROM media_gallery_items WHERE gallery_id = :id',
        );
        $items->execute([':id' => $id]);

        $gallery = Statement::prepare(
            $this->connection,
            'DELETE FROM media_galleries WHERE id = :id',
        );
        $gallery->execute([':id' => $id]);

        return $items->rowCount();
    }

    /**
     * @return list<MediaGalleryItem>
     */
    public function itemsFor(string $galleryId): array
    {
        $stmt = Statement::prepare(
            $this->connection,
            'SELECT * FROM media_gallery_items WHERE gallery_id = :gallery_id'
            . ' ORDER BY position ASC, id ASC',
        );
        $stmt->execute([':gallery_id' => $galleryId]);

        $items = [];
        while (false !== ($row = $stmt->fetch(\PDO::FETCH_ASSOC))) {
            /** @var array<string, mixed> $row */
            $items[] = MediaGalleryItem::fromRow($row);
        }

        return $items;
    }

    public function findItem(string $id): ?MediaGalleryItem
    {
        $stmt = Statement::prepare(
            $this->connection,
            'SELECT * FROM media_gallery_items WHERE id = :id LIMIT 1',
        );
        $stmt->execute([':id' => $id]);

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? MediaGalleryItem::fromRow($row) : null;
    }

    public function insertItem(MediaGalleryItem $item): void
    {
        $stmt = Statement::prepare($this->connection, <<<'SQL'
                INSERT INTO media_gallery_items (id, gallery_id, url, alt, position, created_at)
                VALUES (:id, :gallery_id, :url, :alt, :position, :created_at)
            SQL);

        $stmt->execute([
            ':id'         => $item->id(),
            ':gallery_id' => $item->galleryId(),
            ':url'        => $item->url(),
            ':alt'        => $item->alt(),
            ':position'   => $item->position(),
            ':created_at' => $item->createdAt(),
        ]);
    }

    /**
     * The gallery id is part of the WHERE, not only of the check the service
     * already made: a row id and its owner travel together in every statement
     * that can change it.
     */
    public function updateItem(string $id, string $galleryId, string $alt, int $position): bool
    {
        $stmt = Statement::prepare(
            $this->connection,
            'UPDATE media_gallery_items SET alt = :alt, position = :position'
            . ' WHERE id = :id AND gallery_id = :gallery_id',
        );
        $stmt->execute([
            ':alt'        => $alt,
            ':position'   => $position,
            ':id'         => $id,
            ':gallery_id' => $galleryId,
        ]);

        return $stmt->rowCount() > 0;
    }

    public function deleteItem(string $id, string $galleryId): bool
    {
        $stmt = Statement::prepare(
            $this->connection,
            'DELETE FROM media_gallery_items WHERE id = :id AND gallery_id = :gallery_id',
        );
        $stmt->execute([':id' => $id, ':gallery_id' => $galleryId]);

        return $stmt->rowCount() > 0;
    }

    public function hasUrl(string $galleryId, string $url): bool
    {
        $stmt = Statement::prepare(
            $this->connection,
            'SELECT 1 FROM media_gallery_items WHERE gallery_id = :gallery_id AND url = :url LIMIT 1',
        );
        $stmt->execute([':gallery_id' => $galleryId, ':url' => $url]);

        return false !== $stmt->fetchColumn();
    }

    /**
     * The position a new item takes: ten past the current maximum.
     *
     * The gap is deliberate. A later hand renumber (10, 20, 30) can insert
     * between two items without rewriting every other row, and a tie is still
     * readable because the order falls back to id.
     */
    public function nextPosition(string $galleryId): int
    {
        $stmt = Statement::prepare(
            $this->connection,
            'SELECT COALESCE(MAX(position), 0) FROM media_gallery_items WHERE gallery_id = :gallery_id',
        );
        $stmt->execute([':gallery_id' => $galleryId]);
        $max = $stmt->fetchColumn();

        return (is_numeric($max) ? (int) $max : 0) + 10;
    }

    private function findOne(string $condition, string $value): ?MediaGallery
    {
        $stmt = Statement::prepare(
            $this->connection,
            self::SELECT_GALLERY . ' WHERE ' . $condition . ' LIMIT 1',
        );
        $stmt->execute([':value' => $value]);

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? MediaGallery::fromRow($row) : null;
    }
}
