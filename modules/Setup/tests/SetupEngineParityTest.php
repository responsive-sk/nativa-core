<?php

declare(strict_types = 1);

namespace Modules\Setup\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SetupEngineParityTest — the bash copy of the engine rules still refuses what
 * the wizard refuses.
 *
 * The two copies exist because the runtime is PHP and the build-time installer
 * is bash, and neither can call the other without a bridge nobody wants. So the
 * rules are spelled twice on purpose, and this test is the price: the same five
 * refusals, run through `--print-profile`, must come back with the same answer.
 * The script validates before it reads the catalogue, so each run costs one
 * process and no export.
 *
 * The installer is pruned from exported trees, so a tree without it skips.
 */
final class SetupEngineParityTest extends TestCase
{
    protected function setUp(): void
    {
        if (!is_dir(APP_BASE_PATH . '/src/Modules/Setup')) {
            $this->markTestSkipped('Setup is not installed — its classes autoload from src/Modules/ only.');
        }

        if (!is_file(APP_BASE_PATH . '/bin/build/install-sample.sh')) {
            $this->markTestSkipped('the installer is pruned from this tree, so there is no second copy to compare.');
        }
    }

    /**
     * @return array<string, array{list<string>, string}>
     */
    public static function refusals(): array
    {
        return [
            'an unknown engine' => [
                ['--db=mysqlcheck'],
                'unknown --db=mysqlcheck',
            ],
            'a server engine without its DSN' => [
                ['--db=pgsql'],
                'needs --db-dsn',
            ],
            'sqlite with a DSN' => [
                ['--db=sqlite', '--db-dsn=host=127.0.0.1'],
                'takes no --db-dsn',
            ],
            'a malformed prefix' => [
                ['--db=mariadb', '--db-dsn=host=127.0.0.1;dbname=nativa', '--db-prefix=Nativa-1'],
                'must start with a lowercase letter',
            ],
            'the mysql alias naming MariaDB' => [
                ['--db=mysql'],
                'mariadb needs --db-dsn',
            ],
        ];
    }

    /**
     * @param list<string> $flags
     */
    #[Test]
    #[DataProvider('refusals')]
    public function theInstallerRefusesTheSameEngine(array $flags, string $expected): void
    {
        $command = sprintf(
            'bash %s --modules=Health --theme=kernel --print-profile 2>&1',
            escapeshellarg(APP_BASE_PATH . '/bin/build/install-sample.sh'),
        );

        foreach ($flags as $flag) {
            $command .= ' ' . escapeshellarg($flag);
        }

        $output = [];
        $exit = 0;
        exec($command, $output, $exit);

        $text = implode("\n", $output);

        self::assertSame(2, $exit, 'the installer refuses bad input with exit 2: ' . $text);
        self::assertStringContainsString($expected, $text);
    }
}
