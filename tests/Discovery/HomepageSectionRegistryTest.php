<?php

declare(strict_types = 1);

namespace Tests\Discovery;

use Modules\Core\Application\Services\HomepageSectionRegistry;
use Modules\Core\Domain\Contracts\HomepageSection;
use Modules\Tooling\ModuleInstaller;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * HomepageSectionRegistryTest — which module fills which band of the landing.
 *
 * The registry is reflection over installed files, so its failure mode is not
 * an exception: it is a band that quietly belongs to the wrong module, or a
 * claim that is skipped with no log line. Three ways that happens:
 *
 *   1. priority ignored — the section that asked to lose wins;
 *   2. a tie decided by `glob()` order — the owner of a name depends on the
 *      filesystem the deployment happens to have;
 *   3. a class the tree cannot instantiate being used anyway.
 *
 * The fixture is a throwaway module under `src/Modules/TempSection`, created
 * and deleted the way `HomepageSurfaceRegistryTest` builds its surfaces.
 * Assertions are on class names: the question is WHICH section answers a name,
 * not what it renders.
 */
final class HomepageSectionRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        HomepageSectionRegistry::reset();
    }

    protected function tearDown(): void
    {
        self::deleteFixture();
        HomepageSectionRegistry::reset();

        parent::tearDown();
    }

    #[Test]
    public function aSectionAnswersOnlyItsOwnName(): void
    {
        try {
            self::createFixture();
            HomepageSectionRegistry::reset();

            $hero = HomepageSectionRegistry::first('hero');
            $other = HomepageSectionRegistry::first('other');
            $missing = HomepageSectionRegistry::first('missing');
        } finally {
            self::deleteFixture();
            HomepageSectionRegistry::reset();
        }

        self::assertInstanceOf(HomepageSection::class, $hero);
        self::assertSame(self::fqcn('Low'), $hero::class, 'The section that claims `hero` answers it.');
        self::assertInstanceOf(HomepageSection::class, $other);
        self::assertSame(self::fqcn('Other'), $other::class, 'A section claiming another name must not answer `hero`.');
        self::assertNull($missing, 'A name nothing claims answers null, not an error.');
    }

    #[Test]
    public function theLowestPriorityWinsTheName(): void
    {
        try {
            self::createFixture();
            HomepageSectionRegistry::reset();

            $first = HomepageSectionRegistry::first('hero');
            $rows = HomepageSectionRegistry::all();
        } finally {
            self::deleteFixture();
            HomepageSectionRegistry::reset();
        }

        self::assertSame(self::fqcn('Low'), null === $first ? '' : $first::class, 'The lower priority must own the band.');
        // The fixture module sits beside any installed section, so the order
        // is asserted on the fixture's own rows: an installed hero between the
        // two priorities is not the fixture's answer.
        $heroRows = array_values(array_filter(
            $rows,
            static fn (array $row): bool => 'hero' === $row['name']
                && str_starts_with($row['section']::class, 'Modules\\TempSection\\'),
        ));

        self::assertSame(
            [self::fqcn('Low'), self::fqcn('High')],
            array_map(static fn (array $row): string => $row['section']::class, $heroRows),
            'Sections must answer in ascending priority order.',
        );
    }

    /**
     * Two modules can pick the same priority by accident. The answer must not
     * then depend on the order `glob()` returned the files in.
     */
    #[Test]
    public function aTieIsBrokenByClassName(): void
    {
        try {
            self::createFixture();
            HomepageSectionRegistry::reset();
            $first = HomepageSectionRegistry::first('tie');

            HomepageSectionRegistry::reset();
            $second = HomepageSectionRegistry::first('tie');
        } finally {
            self::deleteFixture();
            HomepageSectionRegistry::reset();
        }

        self::assertSame(self::fqcn('TieAlpha'), null === $first ? '' : $first::class, 'Equal priority must break by class name, alphabetically.');
        self::assertSame(
            null === $first ? '' : $first::class,
            null === $second ? '' : $second::class,
            'Two scans of the same tree must answer the same.',
        );
    }

    #[Test]
    public function aClassTheTreeCannotUseIsSkipped(): void
    {
        try {
            self::createFixture();
            HomepageSectionRegistry::reset();

            $classes = array_map(
                static fn (array $row): string => $row['section']::class,
                HomepageSectionRegistry::all(),
            );
        } finally {
            self::deleteFixture();
            HomepageSectionRegistry::reset();
        }

        foreach (['NoAttribute', 'NeedsArgument', 'NotASection'] as $skipped) {
            self::assertNotContains(
                self::fqcn($skipped),
                $classes,
                $skipped . ' cannot answer a band and must not appear among the sections.',
            );
        }

        self::assertContains(self::fqcn('Low'), $classes, 'A usable section in the same slice must still be found.');
    }

    #[Test]
    public function heroIsTheOneNameTheLandingAsksFor(): void
    {
        try {
            self::createFixture();
            HomepageSectionRegistry::reset();

            $hero = HomepageSectionRegistry::hero();
        } finally {
            self::deleteFixture();
            HomepageSectionRegistry::reset();
        }

        self::assertSame(
            self::fqcn('Low'),
            null === $hero ? '' : $hero::class,
            '`hero()` must resolve the section that claims the landing band.',
        );
    }

    private static function fqcn(string $short): string
    {
        return 'Modules\\TempSection\\Interfaces\\HTTP\\' . self::className($short);
    }

    private static function className(string $short): string
    {
        return 'TempSection' . $short . 'Section';
    }

    private static function createFixture(): void
    {
        $dir = APP_BASE_PATH . '/src/Modules/TempSection/Interfaces/HTTP';

        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create homepage-section fixture dir: ' . $dir);
        }

        self::writeSection($dir, 'Low', name: 'hero', priority: -20);
        self::writeSection($dir, 'High', name: 'hero', priority: 20);
        self::writeSection($dir, 'Other', name: 'other', priority: -50);
        self::writeSection($dir, 'TieAlpha', name: 'tie', priority: 5);
        self::writeSection($dir, 'TieBeta', name: 'tie', priority: 5);

        file_put_contents($dir . '/' . self::className('NoAttribute') . '.php', self::sectionSource(
            class: self::className('NoAttribute'),
            attribute: null,
        ));

        file_put_contents($dir . '/' . self::className('NeedsArgument') . '.php', self::sectionSource(
            class: self::className('NeedsArgument'),
            attribute: "#[AsHomepageSection(name: 'hero')]",
            constructor: "public function __construct(private string \$required)\n    {\n    }\n",
        ));

        file_put_contents($dir . '/' . self::className('NotASection') . '.php', <<<'PHP'
            <?php

            declare(strict_types = 1);

            namespace Modules\TempSection\Interfaces\HTTP;

            use Modules\Core\Infrastructure\Attributes\AsHomepageSection;

            /** Fixture: named like a section, marked like one, and not one. */
            #[AsHomepageSection(name: 'hero')]
            final class TempSectionNotASectionSection
            {
            }

            PHP);
    }

    private static function writeSection(string $dir, string $short, string $name, int $priority): void
    {
        $class = self::className($short);

        file_put_contents(
            $dir . '/' . $class . '.php',
            self::sectionSource(
                class: $class,
                attribute: "#[AsHomepageSection(name: '" . $name . "', priority: " . $priority . ')]',
            ),
        );
    }

    private static function sectionSource(string $class, ?string $attribute, string $constructor = ''): string
    {
        $attributeLine = null === $attribute ? '' : $attribute . "\n";

        return <<<PHP
            <?php

            declare(strict_types = 1);

            namespace Modules\TempSection\Interfaces\HTTP;

            use Modules\Core\Domain\Contracts\HomepageSection;
            use Modules\Core\Infrastructure\Attributes\AsHomepageSection;
            use Modules\Core\Interfaces\HTTP\PageContext;

            /** Fixture: answers a marker string, so the assertion is about choice, not rendering. */
            {$attributeLine}final class {$class} implements HomepageSection
            {
                {$constructor}
                public function render(PageContext \$context): ?string
                {
                    return '{$class}';
                }
            }

            PHP;
    }

    private static function deleteFixture(): void
    {
        $dir = APP_BASE_PATH . '/src/Modules/TempSection';

        if (is_dir($dir)) {
            ModuleInstaller::deleteTree($dir);
        }
    }
}
