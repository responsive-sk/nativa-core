<?php

declare(strict_types = 1);

namespace Modules\Media\Application\Services;

use Modules\Core\Domain\SubmitResult;
use Modules\Database\Contracts\ConnectionInterface;
use Modules\Database\Infrastructure\Persistence\UnitOfWork;
use Modules\Media\Domain\Model\MediaGallery;
use Modules\Media\Domain\Model\MediaGalleryItem;
use Modules\Media\Infrastructure\Persistence\MediaGalleryRepository;

/**
 * MediaGalleryService — the decisions a gallery operation makes.
 *
 * ## Refuse, never coerce
 *
 * A slug is a piece of a public placeholder. `Galashow` or `..` is refused
 * with a message rather than lowercased or stripped into a different slug
 * than the editor asked for: the same rule `MediaFolderService` applies to a
 * folder path. A title is trimmed because leading and trailing spaces are not
 * a title anyone means, then bounded at 160.
 *
 * ## The edit form cannot invent a row
 *
 * `update()` only updates or removes rows that already belong to the gallery.
 * A row id from another gallery refuses the whole save before a single write,
 * and an id the form made up is refused the same way. That is what keeps the
 * media grid the only entrance: a crafted POST cannot add a URL to a gallery.
 *
 * ## Ordering is a number, not a position in the POST
 *
 * Every row carries its own position, saved as given. New items appended from
 * the grid take `MAX(position) + 10`, leaving room for a later renumber. A tie
 * is allowed; the repository's `position ASC, id ASC` keeps it stable.
 *
 * ## What runs in a transaction
 *
 * The row diff and the deletion run inside `UnitOfWork`, because a half-saved
 * order is observable: a reader would see one row at its new position and the
 * next at its old one. The creation insert is one statement and needs no
 * wrapper; its uniqueness race is caught and turned into a refusal.
 */
final readonly class MediaGalleryService
{
    public const int MAX_TITLE_LENGTH = 160;

    public const int MAX_ALT_LENGTH = 512;

    public const int POSITION_STEP = 10;

    private const string SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{0,79}$/';

    public function __construct(
        private MediaGalleryRepository $galleries,
        private ConnectionInterface $db,
    ) {
    }

    /**
     * @return list<MediaGallery>
     */
    public function all(): array
    {
        return $this->galleries->all();
    }

    public function findById(string $id): ?MediaGallery
    {
        return $this->galleries->findById($id);
    }

    public function findBySlug(string $slug): ?MediaGallery
    {
        return $this->galleries->findBySlug($slug);
    }

    /**
     * @return list<MediaGalleryItem>
     */
    public function itemsFor(string $galleryId): array
    {
        return $this->galleries->itemsFor($galleryId);
    }

    /**
     * @return SubmitResult<array{id: string, slug: string, title: string}>
     */
    public function create(string $title, string $slug): SubmitResult
    {
        $slug = trim($slug);
        $title = trim($title);

        $error = self::slugError($slug) ?? self::titleError($title);

        if (null !== $error) {
            return SubmitResult::failure($error, ['id' => '', 'slug' => $slug, 'title' => $title]);
        }

        if (null !== $this->galleries->findBySlug($slug)) {
            return SubmitResult::failure(
                'A gallery with the slug "' . $slug . '" already exists.',
                ['id' => '', 'slug' => $slug, 'title' => $title],
            );
        }

        $gallery = MediaGallery::create($slug, $title);

        try {
            $this->galleries->insert($gallery);
        } catch (\PDOException $exception) {
            // Two editors can pass the lookup above at the same time. The
            // unique index is the real owner of the rule; the loser gets a
            // message, not a 500.
            if (self::isUniqueViolation($exception)) {
                return SubmitResult::failure(
                    'A gallery with the slug "' . $slug . '" already exists.',
                    ['id' => '', 'slug' => $slug, 'title' => $title],
                );
            }

            throw $exception;
        }

        return SubmitResult::success([
            'id'    => $gallery->id(),
            'slug'  => $gallery->slug(),
            'title' => $gallery->title(),
        ]);
    }

    /**
     * Save a gallery's title and its row list.
     *
     * @param array<int|string, mixed> $rows
     *
     * @return SubmitResult<array{slug: string, items: int, removed: int}>
     */
    public function update(string $id, string $title, array $rows): SubmitResult
    {
        $gallery = $this->galleries->findById($id);

        if (null === $gallery) {
            return self::updateFailure('No gallery was found.');
        }

        $title = trim($title);
        $error = self::titleError($title);

        if (null !== $error) {
            return self::updateFailure($error);
        }

        $clean = [];
        $seen = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                return self::updateFailure('The row list is malformed.');
            }

            $itemId = $row['id'] ?? null;

            if (!is_string($itemId) || '' === $itemId) {
                return self::updateFailure('Every row needs an item id.');
            }

            $item = $this->galleries->findItem($itemId);

            if (null === $item || $item->galleryId() !== $gallery->id()) {
                return self::updateFailure('That row does not belong to this gallery.');
            }

            $alt = $row['alt'] ?? '';

            if (!is_string($alt)) {
                return self::updateFailure('The alt text is malformed.');
            }

            if (mb_strlen($alt) > self::MAX_ALT_LENGTH) {
                return self::updateFailure(sprintf(
                    'Alt text may be at most %d characters.',
                    self::MAX_ALT_LENGTH,
                ));
            }

            $rawPosition = $row['position'] ?? 0;
            $position = filter_var($rawPosition, FILTER_VALIDATE_INT);

            if (false === $position) {
                return self::updateFailure('A position must be a whole number.');
            }

            $remove = $row['remove'] ?? null;

            if (isset($seen[$itemId])) {
                // Two rows claiming one item would make the saved position
                // depend on which one the loop happened to read last.
                return self::updateFailure('A row appears more than once.');
            }

            $seen[$itemId] = true;
            $clean[] = [
                'id'       => $itemId,
                'alt'      => $alt,
                'position' => $position,
                'remove'   => in_array($remove, ['1', 1, true], true),
            ];
        }

        $updated = 0;
        $removed = 0;

        (new UnitOfWork($this->db))->transaction(function () use ($gallery, $title, $clean, &$updated, &$removed): void {
            $this->galleries->updateTitle($gallery->id(), $title);

            foreach ($clean as $row) {
                if ($row['remove']) {
                    if ($this->galleries->deleteItem($row['id'], $gallery->id())) {
                        $removed++;
                    }

                    continue;
                }

                if ($this->galleries->updateItem($row['id'], $gallery->id(), $row['alt'], $row['position'])) {
                    $updated++;
                }
            }
        });

        return SubmitResult::success([
            'slug'    => $gallery->slug(),
            'items'   => $updated,
            'removed' => $removed,
        ]);
    }

    /**
     * @return SubmitResult<array{slug: string, items: int}>
     */
    public function delete(string $id): SubmitResult
    {
        $gallery = $this->galleries->findById($id);

        if (null === $gallery) {
            return SubmitResult::failure('No gallery was found.', ['slug' => '', 'items' => 0]);
        }

        $removed = (new UnitOfWork($this->db))->transaction(
            fn (): int => $this->galleries->deleteWithItems($gallery->id()),
        );

        return SubmitResult::success([
            'slug'  => $gallery->slug(),
            'items' => $removed,
        ]);
    }

    /**
     * Append resolved assets to a gallery, skipping a URL it already holds.
     *
     * @param list<array{url: string, alt: string}> $assets
     *
     * @return SubmitResult<array{slug: string, added: int, skipped: int}>
     */
    public function addAssets(string $galleryId, array $assets): SubmitResult
    {
        $gallery = $this->galleries->findById($galleryId);

        if (null === $gallery) {
            return SubmitResult::failure('No gallery was found.', ['slug' => '', 'added' => 0, 'skipped' => 0]);
        }

        $added = 0;
        $skipped = 0;

        (new UnitOfWork($this->db))->transaction(function () use ($gallery, $assets, &$added, &$skipped): void {
            $position = $this->galleries->nextPosition($gallery->id());

            foreach ($assets as $asset) {
                $url = trim($asset['url']);

                // An asset whose provider cannot be built here has no URL.
                // Storing an empty one would render a broken image, so it is
                // counted and left out, exactly as the grid itself does.
                if ('' === $url || $this->galleries->hasUrl($gallery->id(), $url)) {
                    $skipped++;

                    continue;
                }

                $this->galleries->insertItem(MediaGalleryItem::create(
                    $gallery->id(),
                    $url,
                    $asset['alt'],
                    $position,
                ));

                $position += self::POSITION_STEP;
                $added++;
            }
        });

        return SubmitResult::success([
            'slug'    => $gallery->slug(),
            'added'   => $added,
            'skipped' => $skipped,
        ]);
    }

    /**
     * The first reason a slug must be refused, or null when it is valid.
     */
    public static function slugError(string $slug): ?string
    {
        if ('' === $slug) {
            return 'Enter a slug.';
        }

        if (1 !== preg_match(self::SLUG_PATTERN, $slug)) {
            return 'A slug may use lowercase letters, digits and dashes, and must start with a letter or digit.';
        }

        return null;
    }

    /**
     * The first reason a title must be refused, or null when it is valid.
     */
    public static function titleError(string $title): ?string
    {
        if ('' === $title) {
            return 'Enter a title.';
        }

        if (mb_strlen($title) > self::MAX_TITLE_LENGTH) {
            return sprintf('A title may be at most %d characters.', self::MAX_TITLE_LENGTH);
        }

        return null;
    }

    private static function isUniqueViolation(\PDOException $exception): bool
    {
        return '23000' === (string) $exception->getCode()
            || str_contains($exception->getMessage(), 'UNIQUE constraint failed');
    }

    /**
     * @return SubmitResult<array{slug: string, items: int, removed: int}>
     */
    private static function updateFailure(string $error): SubmitResult
    {
        return SubmitResult::failure($error, ['slug' => '', 'items' => 0, 'removed' => 0]);
    }
}
