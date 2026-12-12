<?php

declare(strict_types = 1);

namespace Modules\Core\Application\Services;

use Modules\Core\Domain\Contracts\SitemapContributor;
use Modules\Core\Domain\SitemapEntry;
use Modules\Core\Infrastructure\Attributes\AsSitemapContributor;
use Throwable;

/**
 * SitemapContributorRegistry — discovers `#[AsSitemapContributor]` classes in
 * the installed module slices and answers their rows.
 *
 * The walk itself is `AttributeContributorScan`, which the agent manifest's
 * registry also reads: both surfaces ask the installed modules for rows and
 * both must agree on what a declaration is and on what a failure costs. This
 * class owns only the sitemap's half — the port, the marker and the log
 * prefix — and never names a module class.
 */
final class SitemapContributorRegistry
{
    /**
     * @param list<SitemapContributor>|null $contributors null means discover from installed modules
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
     * @param list<SitemapContributor> $contributors
     */
    public static function fromContributors(array $contributors): self
    {
        return new self($contributors);
    }

    /**
     * @return list<SitemapEntry>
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
     * @return list<SitemapContributor>
     */
    private function contributors(): array
    {
        if (null !== $this->contributors) {
            return $this->contributors;
        }

        return $this->contributors = array_map(
            static fn (array $entry): SitemapContributor => $entry[1],
            AttributeContributorScan::discover(
                SitemapContributor::class,
                AsSitemapContributor::class,
                'SitemapContributor.php',
                'seo',
            ),
        );
    }

    private static function logSkipped(string $class, string $reason): void
    {
        error_log(sprintf('[seo] sitemap contributor skipped: %s: %s', $class, $reason));
    }
}
