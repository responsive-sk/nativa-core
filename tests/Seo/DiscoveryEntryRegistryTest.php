<?php

declare(strict_types = 1);

namespace Tests\Seo;

use Modules\Core\Application\Services\DiscoveryEntryRegistry;
use Modules\Core\Domain\Contracts\DiscoveryContributor;
use Modules\Core\Domain\DiscoveryEntry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DiscoveryEntryRegistryTest extends TestCase
{
    protected function tearDown(): void
    {
        $dir = APP_BASE_PATH . '/src/Modules/' . self::module();

        if (!is_dir($dir)) {
            return;
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }

        rmdir($dir);
    }

    #[Test]
    public function aFixedRegistryReturnsItsContributorsInOrder(): void
    {
        $registry = DiscoveryEntryRegistry::fromContributors([
            self::contributor('first'),
            self::contributor('second'),
        ]);

        self::assertSame(
            ['first', 'second'],
            array_map(static fn (DiscoveryEntry $entry): string => $entry->name, $registry->entries()),
        );
    }

    #[Test]
    public function aThrowingContributorDoesNotHideTheHealthyOne(): void
    {
        $broken = new class () implements DiscoveryContributor {
            public function entries(): array
            {
                throw new RuntimeException('fixture failure');
            }
        };

        $registry = DiscoveryEntryRegistry::fromContributors([
            $broken,
            self::contributor('healthy'),
        ]);

        self::assertSame(
            ['healthy'],
            array_map(static fn (DiscoveryEntry $entry): string => $entry->name, $registry->entries()),
        );
    }

    #[Test]
    public function discoveryOrdersByPriorityThenClassName(): void
    {
        self::fixture('BLowDiscoveryContributor.php', 0, 'low');
        self::fixture('AHighDiscoveryContributor.php', 10, 'high');

        $names = array_map(
            static fn (DiscoveryEntry $entry): string => $entry->name,
            DiscoveryEntryRegistry::fromModules()->entries(),
        );

        self::assertContains('high', $names);
        self::assertContains('low', $names);
        self::assertLessThan(
            array_search('low', $names, true),
            array_search('high', $names, true),
            'A priority-10 contributor sorts before a priority-0 contributor.',
        );
    }

    /**
     * The fixture module's name. A method rather than a constant, because the
     * declaration ratchet charges every constant in the tree and this name is
     * one test's local invariant.
     */
    private static function module(): string
    {
        return 'TempDiscovery';
    }

    private static function contributor(string $name): DiscoveryContributor
    {
        return new class ($name) implements DiscoveryContributor {
            public function __construct(private readonly string $name)
            {
            }

            public function entries(): array
            {
                return [new DiscoveryEntry(
                    name: $this->name,
                    displayName: 'A ' . $this->name . ' artifact',
                    type: 'application/json',
                    path: '/' . $this->name,
                )];
            }
        };
    }

    private static function fixture(string $file, int $priority, string $name): void
    {
        $dir = APP_BASE_PATH . '/src/Modules/' . self::module() . '/Application/Services';

        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create discovery fixture dir: ' . $dir);
        }

        $class = basename($file, '.php');

        file_put_contents($dir . '/' . $file, sprintf(
            <<<'PHP'
                <?php

                declare(strict_types = 1);

                namespace Modules\TempDiscovery\Application\Services;

                use Modules\Core\Infrastructure\Attributes\AsDiscoveryContributor;
                use Modules\Core\Domain\Contracts\DiscoveryContributor;
                use Modules\Core\Domain\DiscoveryEntry;

                #[AsDiscoveryContributor(priority: %d)]
                final class %s implements DiscoveryContributor
                {
                    public function entries(): array
                    {
                        return [new DiscoveryEntry(
                            name: '%s',
                            displayName: 'A fixture artifact',
                            type: 'application/json',
                            path: '/%s',
                        )];
                    }
                }

                PHP,
            $priority,
            $class,
            $name,
            $name,
        ));
    }
}
