<?php

declare(strict_types = 1);

namespace Tests\Export;

use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * DevBootstrapSeedTest: the bootstrap decides from the seed it was given.
 *
 * The client profile ships one database, the decks, and no `config` snapshot.
 * The marker used to look only for `config`, fall out of its loop and answer
 * "seeded", so a fresh checkout of that tree was never imported and its landing
 * came up without a hero. Measured 2026-12-14 on the export of `1b82a1d3`: the
 * imported site carried three tables and 75 rows only after the fallback named
 * the first database the seed actually has.
 *
 * The decision is a shell script, so the test builds the tree it runs in: a
 * copy of the script, a seed with one named database and a front end that
 * records the commands it was asked to run. The real `bin/nativa` needs a
 * migrated application and would test the importer, not this choice.
 *
 * The script is source-only, so the test skips in a tree that does not carry
 * it. That guard is in `setUp()` and not only on the copy, because PHPUnit runs
 * `tearDown()` after a skipped `setUp()`.
 *
 * @internal
 *
 * @coversNothing
 */
final class DevBootstrapSeedTest extends TestCase
{
    private string $tree = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (!is_file(self::root() . '/bin/build/dev-bootstrap.sh')) {
            self::markTestSkipped('The bootstrap is source-only: this tree does not carry it.');
        }

        $this->tree = sys_get_temp_dir() . '/nativa-bootstrap-' . bin2hex(random_bytes(6));

        foreach (['bin/build', 'config/seed', 'storage/data'] as $directory) {
            mkdir($this->tree . '/' . $directory, 0o750, true);
        }

        copy(self::root() . '/bin/build/dev-bootstrap.sh', $this->tree . '/bin/build/dev-bootstrap.sh');

        file_put_contents(
            $this->tree . '/bin/nativa',
            "<?php\n\nfile_put_contents(__DIR__ . '/../calls.log', implode(' ', array_slice(\$argv, 1)) . \"\\n\", FILE_APPEND);\n",
        );
    }

    protected function tearDown(): void
    {
        if ('' !== $this->tree) {
            self::removeTree($this->tree);
        }

        parent::tearDown();
    }

    #[Test]
    public function aSeedWithoutAConfigDatabaseIsImported(): void
    {
        self::writeSeed($this->tree, 'presentations', 7);

        $result = self::runBootstrap($this->tree);

        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringContainsString(
            'seeding a fresh site',
            $result['stdout'],
            'A seed the site has never seen is imported, even without a config snapshot.',
        );
        self::assertStringContainsString('migrate', $this->calls($this->tree));
        self::assertStringContainsString('db:import config/seed --force', $this->calls($this->tree));
    }

    #[Test]
    public function aSeedTheSiteAlreadyHoldsIsNotImportedAgain(): void
    {
        self::writeSeed($this->tree, 'presentations', 7);

        $pdo = new PDO('sqlite:' . $this->tree . '/storage/data/presentations.db');
        $pdo->exec('CREATE TABLE presentations (id INTEGER PRIMARY KEY)');
        $pdo->exec('INSERT INTO presentations (id) VALUES (7)');

        $result = self::runBootstrap($this->tree);

        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringContainsString(
            'already seeded',
            $result['stdout'],
            'The marker reads the seed database it has, not a fixed config one.',
        );
        self::assertSame('', $this->calls($this->tree), 'A seeded site is not migrated or imported again.');
    }

    /**
     * Write the smallest seed the bootstrap reads: a manifest that names one
     * database and a snapshot whose first row carries the marker id.
     */
    private static function writeSeed(string $tree, string $database, int $id): void
    {
        $row = json_encode(['id' => $id], JSON_THROW_ON_ERROR) . "\n";

        file_put_contents($tree . '/config/seed/' . $database . '.ndjson', $row);

        file_put_contents(
            $tree . '/config/seed/manifest.json',
            json_encode([
                'format' => 1,
                'source_driver' => 'sqlite',
                'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'databases' => [[
                    'name' => $database,
                    'driver' => 'sqlite',
                    'file' => $database . '.ndjson',
                    'sha256' => hash('sha256', $row),
                    'tables' => [['name' => $database, 'columns' => ['id']]],
                ]],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );
    }

    /**
     * @return array{status: int, stdout: string, stderr: string}
     */
    private static function runBootstrap(string $tree): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        /** @var array<int, resource> $pipes */
        $pipes = [];
        $process = proc_open(['bash', $tree . '/bin/build/dev-bootstrap.sh'], $descriptors, $pipes, $tree);

        if (!is_resource($process)) {
            self::fail('The bootstrap did not start.');
        }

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

    private function calls(string $tree): string
    {
        $path = $tree . '/calls.log';

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    private static function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $path = $directory . '/' . $entry;

            if (is_dir($path)) {
                self::removeTree($path);

                continue;
            }

            unlink($path);
        }

        rmdir($directory);
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
