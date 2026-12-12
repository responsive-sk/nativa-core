<?php

declare(strict_types = 1);

namespace Modules\Cardboard\Infrastructure\Registry;

use Modules\Cardboard\Domain\Contracts\FieldChoices;
use Modules\Cardboard\Infrastructure\Attributes\AsFieldChoices;
use Modules\Core\Application\Services\AttributeContributorScan;
use Throwable;

/**
 * FieldChoiceRegistry — which installed module fills which admin field.
 *
 * The walk is `AttributeContributorScan`, the same one the sitemap and the
 * agent manifest read, so a declaration means the same thing here: a class
 * under an installed slice's `Application` or `Interfaces` tree whose file
 * name ends in `ChoiceSource.php`, marked `#[AsFieldChoices]`, implementing
 * `FieldChoices`, with a constructor a registry may call.
 *
 * `forField()` answers null when nothing claims the field, and the editor then
 * keeps its plain input. That is the kernel-only case: a page editor without
 * Forms still edits a page. An empty list is a different answer, and it means
 * the module is there and has nothing to offer in this locale.
 */
final class FieldChoiceRegistry
{
    /** @var list<FieldChoices>|null */
    private static ?array $sources = null;

    /**
     * The choices of a field, or null when no installed module fills it.
     *
     * @return list<array{value: string, label: string}>|null
     */
    public static function forField(string $field, string $locale): ?array
    {
        foreach (self::sources() as $source) {
            if ($source->field() !== $field) {
                continue;
            }

            try {
                return $source->choices($locale);
            } catch (Throwable $exception) {
                // A module whose table is not migrated yet must leave the
                // editor working, not take the page down with it.
                error_log(sprintf(
                    '[cardboard] choices for "%s" skipped: %s: %s',
                    $field,
                    $source::class,
                    $exception->getMessage(),
                ));

                return null;
            }
        }

        return null;
    }

    /**
     * Test seam: answer from a fixed list instead of the installed slices.
     *
     * @param list<FieldChoices>|null $sources
     */
    public static function setSources(?array $sources): void
    {
        self::$sources = $sources;
    }

    /**
     * @return list<FieldChoices>
     */
    private static function sources(): array
    {
        if (null !== self::$sources) {
            return self::$sources;
        }

        return self::$sources = array_map(
            static fn (array $row): FieldChoices => $row[1],
            AttributeContributorScan::discover(
                FieldChoices::class,
                AsFieldChoices::class,
                'ChoiceSource.php',
                'cardboard',
            ),
        );
    }
}
