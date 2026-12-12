<?php

declare(strict_types = 1);

namespace Modules\Presentations\Tests;

use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Presentations\Application\Services\PresentationService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SqliteDatabase;

/**
 * PresentationOrderTest — a whole slide list, written or refused, at the seam.
 *
 * The route and its 400 answer are `PresentationMarkTest`'s; what belongs here
 * is the rule the route leans on: a list is written only when it is exactly
 * the deck's own slides, in any order and in no other shape. The service is
 * the one writer of a position, so a refusal that let one row through would
 * be a deck no screen could repair.
 */
final class PresentationOrderTest extends TestCase
{
    use SqliteDatabase;

    /** @var list<int> */
    private array $ids = [];

    private ?string $database = null;

    protected function setUp(): void
    {
        if (!class_exists(PresentationService::class)) {
            $this->markTestSkipped('Presentations is not installed — this order lives in this module.');
        }

        $this->pinSqliteDatabase();

        $file = tempnam(sys_get_temp_dir(), 'pr-order-');

        self::assertIsString($file, 'the order needs a presentations database of its own.');

        $this->database = $file;
        putenv('DB_PRESENTATIONS=' . $file);
        DatabaseConnectionManager::resetInstance();
    }

    protected function tearDown(): void
    {
        if (class_exists(PresentationService::class)) {
            $service = new PresentationService();

            foreach ($this->ids as $id) {
                $service->delete($id);
            }
        }

        $this->ids = [];

        putenv('DB_PRESENTATIONS');
        DatabaseConnectionManager::resetInstance();

        if (null !== $this->database && is_file($this->database)) {
            unlink($this->database);
        }

        $this->database = null;

        $this->restoreDatabaseEnvironment();
    }

    #[Test]
    public function theReorderWritesTheOrderItWasGiven(): void
    {
        $id = $this->deck(5);
        $service = new PresentationService();
        $ids = self::slideIds($service, $id);
        $reversed = array_reverse($ids);

        self::assertTrue($service->reorderSlides($id, $reversed), 'The deck\'s own list is written.');

        $stored = $service->slides($id);

        self::assertSame([1, 2, 3, 4, 5], array_column($stored, 'position'), 'The rows renumber from one, without a hole.');
        self::assertSame($reversed, array_column($stored, 'id'), 'The stored order is the order that was posted.');
    }

    #[Test]
    public function aReorderWithAForeignSlideIsRefused(): void
    {
        $id = $this->deck(3);
        $other = $this->deck(2);
        $service = new PresentationService();
        $ids = self::slideIds($service, $id);
        $foreign = self::slideIds($service, $other)[0];

        self::assertFalse(
            $service->reorderSlides($id, [$foreign, $ids[1], $ids[2]]),
            'Another deck\'s slide is not this deck\'s list.',
        );

        self::assertSame($ids, self::slideIds($service, $id), 'A refused list moves nothing.');
        self::assertSame([1, 2, 3], array_column($service->slides($id), 'position'));
        self::assertSame([1, 2], array_column($service->slides($other), 'position'), 'The other deck is untouched.');
    }

    #[Test]
    public function aReorderWithADuplicateOrMissingSlideIsRefused(): void
    {
        $id = $this->deck(3);
        $service = new PresentationService();
        $ids = self::slideIds($service, $id);

        self::assertFalse(
            $service->reorderSlides($id, [$ids[0], $ids[0], $ids[2]]),
            'A repeated id is not a permutation of the deck.',
        );
        self::assertFalse(
            $service->reorderSlides($id, [$ids[0], $ids[1]]),
            'A list one short leaves a slide out, which is not an order.',
        );

        self::assertSame($ids, self::slideIds($service, $id), 'Both refusals leave the stored order alone.');
        self::assertSame([1, 2, 3], array_column($service->slides($id), 'position'), 'The deck still numbers from one without a hole.');
    }

    /**
     * A deck with `$count` slides, titled in the order they were added.
     */
    private function deck(int $count): int
    {
        $slug = 'test-order-' . bin2hex(random_bytes(5));
        $service = new PresentationService();
        $id = $service->create([
            'locale' => 'sk_SK',
            'slug' => $slug,
            'title' => 'Order deck ' . $slug,
            'eyebrow' => 'Eyebrow',
            'summary' => 'Summary',
            'cta_label' => 'Open',
            'hero_media' => '',
            'status' => 'published',
        ]);
        $this->ids[] = $id;

        for ($index = 1; $index <= $count; $index++) {
            $service->addSlide($id, [
                'eyebrow' => '',
                'title' => 'Slide ' . $index,
                'body' => 'One sentence.',
                'media' => '',
                'media_alt' => '',
                'tone' => 'dark',
                'notes' => '',
            ]);
        }

        return $id;
    }

    /**
     * @return list<int>
     */
    private static function slideIds(PresentationService $service, int $id): array
    {
        return array_map(
            static fn (array $slide): int => (int) $slide['id'],
            $service->slides($id),
        );
    }
}
