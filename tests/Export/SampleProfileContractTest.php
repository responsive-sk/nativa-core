<?php

declare(strict_types = 1);

namespace Tests\Export;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SampleProfileContractTest: the installer's brain answers with one closure.
 *
 * `bin/ops/sample-profile.php` reads `modules/catalogue.json`, adds the
 * theme module and Settings when they are needed, and prints the overlay the
 * exporter merges. This test drives the script as a process, so it also proves
 * the CLI the installer calls: the arguments, the refusals and the JSON shape.
 *
 * The script is source-only (the kernel export prunes it), so the test skips
 * where the tree does not carry it.
 *
 * @internal
 *
 * @coversNothing
 */
final class SampleProfileContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!is_file(self::root() . '/bin/ops/sample-profile.php')) {
            self::markTestSkipped('The installer helper is source-only: this tree does not carry it.');
        }

        $catalogue = json_decode((string) @file_get_contents(self::root() . '/modules/catalogue.json'), true);
        $modules = is_array($catalogue) && isset($catalogue['modules']) && is_array($catalogue['modules'])
            ? $catalogue['modules']
            : null;

        if (null === $modules || !array_key_exists('Health', $modules)) {
            self::markTestSkipped('The catalogue is pruned to another profile and does not carry the measured modules.');
        }
    }

    #[Test]
    public function theClosureIsExpanded(): void
    {
        if (!self::moduleIsPresent('Blog')) {
            self::markTestSkipped('This catalogue does not carry Blog, so its closure is not measurable here.');
        }

        $overlay = self::overlay(['--modules=Blog']);

        self::assertTrue($overlay['install_modules']);
        self::assertIsArray($overlay['modules']);
        self::assertContains('Blog', $overlay['modules']);
        self::assertContains('Settings', $overlay['modules']);
        self::assertContains('Audit', $overlay['modules']);
        self::assertContains('Markdown', $overlay['modules']);

        $names = [];

        foreach ($overlay['modules'] as $name) {
            self::assertIsString($name, 'The module list carries names only.');
            $names[] = $name;
        }

        $sorted = $names;
        sort($sorted);

        self::assertSame($sorted, $names, 'The module list is sorted so two runs of one choice are equal.');
        self::assertSame(array_values(array_unique($sorted)), $sorted, 'The closure names a module once.');
    }

    #[Test]
    public function anUnknownModuleIsRefused(): void
    {
        $result = self::execute(['--modules=Nope']);

        self::assertSame(1, $result['status']);
        self::assertStringContainsString('Nope', $result['stderr']);
        self::assertSame('', $result['stdout']);
    }

    #[Test]
    public function theFixtureIsNotOffered(): void
    {
        if (!self::moduleIsPresent('Scratch')) {
            self::markTestSkipped('This catalogue does not carry the Scratch fixture.');
        }

        $refused = self::execute(['--modules=Scratch']);

        self::assertSame(1, $refused['status']);
        self::assertStringContainsString('fixture', $refused['stderr']);

        $menu = self::execute(['--list']);

        self::assertSame(0, $menu['status']);
        self::assertStringNotContainsString("Scratch\t", $menu['stdout']);
    }

    #[Test]
    public function aThemeChoiceAddsTheThemeModule(): void
    {
        if (!self::moduleIsPresent('Boson')) {
            self::markTestSkipped('This catalogue does not carry the Boson theme.');
        }

        $overlay = self::overlay(['--modules=Health', '--theme=boson']);

        self::assertIsArray($overlay['modules']);
        self::assertContains('Boson', $overlay['modules']);
        self::assertContains('ContentLocale', $overlay['modules']);
        self::assertContains('Settings', $overlay['modules']);
        self::assertSame(['boson'], $overlay['themes'] ?? null, 'A single chosen theme is a one-name list.');
        self::assertIsArray($overlay['deploy']);
        self::assertSame('boson', $overlay['deploy']['theme'] ?? null);
    }

    #[Test]
    public function theThemeSelectionShipsEachTheme(): void
    {
        if (!self::moduleIsPresent('Boson') || !self::moduleIsPresent('Griffe')) {
            self::markTestSkipped('This catalogue does not carry both measured themes.');
        }

        $overlay = self::overlay(['--modules=Health', '--themes=boson,griffe', '--theme=griffe']);

        self::assertIsArray($overlay['modules']);
        self::assertContains('Boson', $overlay['modules'], 'Every shipped theme is a module in the set.');
        self::assertContains('Griffe', $overlay['modules']);
        self::assertContains('ContentLocale', $overlay['modules'], 'A theme brings its closure with it.');
        self::assertSame(['boson', 'griffe'], $overlay['themes'] ?? null, 'The shipped list travels so the export can prune the rest.');
        self::assertIsArray($overlay['deploy']);
        self::assertSame('griffe', $overlay['deploy']['theme'] ?? null, 'One shipped theme is the one the site boots with.');
    }

    #[Test]
    public function theFirstShippedThemeIsActive(): void
    {
        if (!self::moduleIsPresent('Boson') || !self::moduleIsPresent('Griffe')) {
            self::markTestSkipped('This catalogue does not carry both measured themes.');
        }

        $overlay = self::overlay(['--modules=Health', '--themes=griffe,boson']);

        self::assertIsArray($overlay['deploy']);
        self::assertSame('griffe', $overlay['deploy']['theme'] ?? null, 'Without --theme the first shipped theme is active.');
    }

    #[Test]
    public function theActiveThemeHasToBeShipped(): void
    {
        if (!self::moduleIsPresent('Boson') || !self::moduleIsPresent('Griffe')) {
            self::markTestSkipped('This catalogue does not carry both measured themes.');
        }

        $result = self::execute(['--modules=Health', '--themes=boson,griffe', '--theme=mono']);

        self::assertSame(1, $result['status'], 'A theme the export does not carry cannot be the one it boots with.');
        self::assertStringContainsString('--themes', $result['stderr']);
        self::assertStringContainsString('boson, griffe', $result['stderr']);
        self::assertSame('', $result['stdout']);
    }

    #[Test]
    public function anUnknownShippedThemeIsRefused(): void
    {
        $result = self::execute(['--modules=Health', '--themes=nope']);

        self::assertSame(1, $result['status']);
        self::assertStringContainsString('nope', $result['stderr']);
        self::assertSame('', $result['stdout']);
    }

    #[Test]
    public function identityAddsSettingsAndItsClosure(): void
    {
        $overlay = self::overlay(['--modules=Health', '--site-name=Kernel Sample']);

        self::assertIsArray($overlay['modules']);
        self::assertContains('Settings', $overlay['modules']);
        self::assertContains('Markdown', $overlay['modules']);
        self::assertContains('Navigation', $overlay['modules']);
        self::assertTrue($overlay['migrate_before_tests']);
    }

    #[Test]
    public function aMalformedLocaleIsRefused(): void
    {
        $result = self::execute(['--modules=Health', '--locale=sk']);

        self::assertSame(1, $result['status']);
        self::assertStringContainsString('ll_CC', $result['stderr']);
    }

    #[Test]
    public function aMalformedTimezoneIsRefused(): void
    {
        $result = self::execute(['--modules=Health', '--timezone=Nowhere/Zone']);

        self::assertSame(1, $result['status']);
        self::assertStringContainsString('timezone', $result['stderr']);
    }

    #[Test]
    public function settingsPresenceDecidesMigration(): void
    {
        $none = self::overlay(['--modules=Health']);

        self::assertFalse($none['migrate_before_tests'], 'Health has no Settings in its closure.');

        $settings = self::overlay(['--modules=Health', '--site-name=Kernel Sample']);

        self::assertTrue($settings['migrate_before_tests'], 'The identity adds Settings, and Settings is migrated for.');
    }

    #[Test]
    public function theWizardTravelsWithTheAccountOwner(): void
    {
        if (!self::moduleIsPresent('Setup') || !self::moduleIsPresent('Users')) {
            self::markTestSkipped('This catalogue does not carry both the wizard and the account owner.');
        }

        // The wizard without Users cannot create anything, and a panel with
        // Users and no wizard cannot be entered where there is no shell.
        $withUsers = self::overlay(['--modules=Users']);

        self::assertIsArray($withUsers['modules']);
        self::assertContains('Setup', $withUsers['modules']);

        $without = self::overlay(['--modules=Health']);

        self::assertIsArray($without['modules']);
        self::assertNotContains('Setup', $without['modules'], 'Health carries no account owner, so the wizard has nothing to do.');
    }

    private static function moduleIsPresent(string $name): bool
    {
        $catalogue = json_decode((string) @file_get_contents(self::root() . '/modules/catalogue.json'), true);
        $modules = is_array($catalogue) && isset($catalogue['modules']) && is_array($catalogue['modules'])
            ? $catalogue['modules']
            : [];

        return array_key_exists($name, $modules);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array<string, mixed>
     */
    private static function overlay(array $arguments): array
    {
        $result = self::execute($arguments);

        self::assertSame(0, $result['status'], $result['stderr']);

        $decoded = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded, 'The helper must print one JSON object.');

        return $decoded;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    private static function execute(array $arguments): array
    {
        $command = array_merge(
            [PHP_BINARY, self::root() . '/bin/ops/sample-profile.php'],
            $arguments,
        );

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        /** @var array<int, resource> $pipes */
        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes, self::root());

        self::assertIsResource($process, 'The helper did not start.');

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'status' => proc_close($process),
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
