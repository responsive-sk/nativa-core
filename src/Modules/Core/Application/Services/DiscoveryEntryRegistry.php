<?php

declare(strict_types = 1);

namespace Modules\Core\Application\Services;

use Modules\Core\Domain\Contracts\DiscoveryContributor;
use Modules\Core\Domain\DiscoveryEntry;
use Modules\Core\Infrastructure\Attributes\AsDiscoveryContributor;
use Throwable;

/**
 * DiscoveryEntryRegistry — discovers `#[AsDiscoveryContributor]` classes in the
 * installed module slices and answers their manifest entries.
 *
 * `/sitemap.xml` and the agent manifest ask the installed modules the same
 * question, so the walk is `AttributeContributorScan` and only the port, the
 * marker and the log prefix differ. The scan is lazy and request-scoped: it
 * runs only when the manifest is requested, and a contributor that cannot be
 * loaded, does not implement the port or throws is skipped with a bounded log
 * line. The registry knows no module class by name, so the kernel can serve a
 * manifest for a tree whose modules it has never heard of.
 */
final class DiscoveryEntryRegistry
{
    /**
     * @param list<DiscoveryContributor>|null $contributors null means discover from installed modules
     */
    private function __construct(private ?array $contributors = null)
    {
    }

    public static function fromModules(): self
    {
        return new self();
    }

    /**
     * A fixed registry for tests and explicit wiring. An empty list proves the
     * kernel-only fallback without writing a module to disk.
     *
     * @param list<DiscoveryContributor> $contributors
     */
    public static function fromContributors(array $contributors): self
    {
        return new self($contributors);
    }

    /**
     * @return list<DiscoveryEntry>
     */
    public function entries(): array
    {
        $entries = [];

        foreach ($this->contributors() as $contributor) {
            try {
                $produced = $contributor->entries();
            } catch (Throwable $exception) {
                self::logSkipped($contributor::class, $exception->getMessage());

                continue;
            }

            foreach ($produced as $entry) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @return list<DiscoveryContributor>
     */
    private function contributors(): array
    {
        if (null !== $this->contributors) {
            return $this->contributors;
        }

        return $this->contributors = array_map(
            static fn (array $entry): DiscoveryContributor => $entry[1],
            AttributeContributorScan::discover(
                DiscoveryContributor::class,
                AsDiscoveryContributor::class,
                'DiscoveryContributor.php',
                'discovery',
            ),
        );
    }

    private static function logSkipped(string $class, string $reason): void
    {
        error_log(sprintf('[discovery] contributor skipped: %s: %s', $class, $reason));
    }
}
