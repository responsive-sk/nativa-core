<?php

declare(strict_types = 1);

namespace Tests\Export;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SampleInstallerTest: the shell installer refuses rather than guesses.
 *
 * The prompts need a TTY and the export needs a commit, so this test drives
 * the modes that do not export: the non-interactive refusal, the conflicting
 * flags, `--print-profile` and `--print-command`. The decisions themselves
 * live in `bin/ops/sample-profile.php`, which
 * `SampleProfileContractTest` drives directly.
 *
 * The script is source-only (the kernel export prunes it), so the test skips
 * where the tree does not carry it. The profile is the second half of the same
 * question: the installer reads `bin/export/<profile>` from the commit, and
 * every export prunes `bin/export`, so a catalogue that still carries `Health`
 * is not enough. That guard is in `setUp()` and not only on the script, because
 * the client export keeps the script and drops the profile, which is how five
 * of these tests failed in the published tree before the guard existed.
 *
 * @internal
 *
 * @coversNothing
 */
final class SampleInstallerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!is_file(self::root() . '/bin/build/install-sample.sh')) {
            self::markTestSkipped('The installer is source-only: this tree does not carry it.');
        }

        if (!file_exists(self::root() . '/.git')) {
            self::markTestSkipped('The installer exports a commit, and this tree carries no git history.');
        }

        $catalogue = json_decode((string) @file_get_contents(self::root() . '/modules/catalogue.json'), true);
        $modules = is_array($catalogue) && isset($catalogue['modules']) && is_array($catalogue['modules'])
            ? $catalogue['modules']
            : null;

        if (null === $modules || !array_key_exists('Health', $modules)) {
            self::markTestSkipped('The catalogue is pruned to another profile and does not carry the measured module.');
        }

        if (!is_file(self::root() . '/bin/export/kernel/prune.installed.txt')) {
            self::markTestSkipped('The installer reads its profile from bin/export, and every export prunes that path.');
        }
    }

    #[Test]
    public function aNonInteractiveRunRefusesWithoutAChoice(): void
    {
        $result = self::execute([]);

        self::assertSame(2, $result['status'], 'A silent pipe is not a module choice.');
        self::assertStringContainsString('--modules', $result['stderr']);
        self::assertStringContainsString('--all', $result['stderr']);
        self::assertStringContainsString('--none', $result['stderr']);
    }

    #[Test]
    public function checkAndToAreRefused(): void
    {
        $result = self::execute(['--modules=Health', '--check', '--to=' . sys_get_temp_dir() . '/nativa-install-check']);

        self::assertSame(2, $result['status']);
        self::assertStringContainsString('--check', $result['stderr']);
        self::assertStringContainsString('--to', $result['stderr']);
    }

    #[Test]
    public function printProfileStopsBeforeTheExport(): void
    {
        $target = sys_get_temp_dir() . '/nativa-install-print-' . bin2hex(random_bytes(4));

        $result = self::execute(['--modules=Health', '--print-profile', '--to=' . $target]);

        self::assertSame(0, $result['status'], $result['stderr']);

        $decoded = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);
        self::assertTrue($decoded['install_modules'] ?? null);
        self::assertIsArray($decoded['modules']);
        self::assertContains('Health', $decoded['modules']);
        self::assertDirectoryDoesNotExist($target, '--print-profile must not export.');
    }

    #[Test]
    public function theThemeSelectionReachesTheOverlay(): void
    {
        $catalogue = json_decode((string) file_get_contents(self::root() . '/modules/catalogue.json'), true);
        $modules = is_array($catalogue) && is_array($catalogue['modules'] ?? null) ? $catalogue['modules'] : [];

        if (!array_key_exists('Boson', $modules) || !array_key_exists('Griffe', $modules)) {
            self::markTestSkipped('This catalogue does not carry both measured themes.');
        }

        $result = self::execute(['--modules=Health', '--themes=boson,griffe', '--theme=griffe', '--print-profile']);

        self::assertSame(0, $result['status'], $result['stderr']);

        $decoded = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);

        if (!is_array($decoded) || !is_array($decoded['modules'] ?? null)) {
            self::fail('The printed overlay carries no modules list.');
        }

        $deploy = $decoded['deploy'] ?? null;

        self::assertContains('Boson', $decoded['modules']);
        self::assertContains('Griffe', $decoded['modules']);
        self::assertSame(['boson', 'griffe'], $decoded['themes'] ?? null, 'The export prunes every theme the list does not name.');
        self::assertSame('griffe', is_array($deploy) ? ($deploy['theme'] ?? null) : null);
    }

    #[Test]
    public function aRunWithoutToUsesTheDistTarget(): void
    {
        // The installer used to resolve its target only when --db was given,
        // while the exporter fell back to the profile's default. The tree
        // landed for both, and the account step read an empty TARGET and
        // created nobody. One resolution, printed before anything is written:
        // now under dist/, named by the profile's slug, which is the tree the
        // deployment artifact is built from.
        $result = self::execute(['--modules=Health', '--print-command']);

        self::assertSame(0, $result['status'], $result['stderr']);

        $profile = json_decode(
            (string) file_get_contents(self::root() . '/bin/export/kernel/profile.json'),
            true,
        );
        $slug = is_array($profile) ? ($profile['slug'] ?? null) : null;
        $expected = is_string($slug) && '' !== $slug ? 'dist/' . $slug : '';

        self::assertNotSame('', $expected, 'The profile carries no slug to name the dist tree by.');
        self::assertStringContainsString('--to', $result['stdout']);
        self::assertStringContainsString($expected, $result['stdout']);
    }

    #[Test]
    public function anExplicitToWinsOverTheProfileDefault(): void
    {
        $result = self::execute([
            '--modules=Health',
            '--to=/tmp/nativa-install-target',
            '--print-command',
        ]);

        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringContainsString('/tmp/nativa-install-target', $result['stdout']);
        self::assertStringNotContainsString(
            'nativa-kernel-sample',
            $result['stdout'],
            'The flag is the answer, not the profile default beside it.',
        );
    }

    #[Test]
    public function forceReachesTheExporter(): void
    {
        // The target may be a tree an earlier run wrote. The exporter owns the
        // replacement rule, so the flag has to arrive there rather than being
        // reimplemented here: `--force` keeps the checkout's `.git` and the
        // runtime state beside it and replaces only what the export owns.
        $result = self::execute(['--modules=Health', '--force', '--print-command']);

        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringContainsString('--force', $result['stdout']);
    }

    #[Test]
    public function forceAndCheckAreRefused(): void
    {
        // `--check` writes into a temporary tree, so there is no target to
        // replace and the flag would describe a write that never happens.
        $result = self::execute(['--modules=Health', '--force', '--check']);

        self::assertSame(2, $result['status']);
        self::assertStringContainsString('--force', $result['stderr']);
    }

    #[Test]
    public function theExporterReceivesTheOverlay(): void
    {
        $result = self::execute(['--modules=Health', '--print-command']);

        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringContainsString('bin/build/export-core.sh', $result['stdout']);
        self::assertStringContainsString('--profile-overlay', $result['stdout']);
    }

    #[Test]
    public function aProfileThatAlreadyInstallsModulesNeedsNoInstalledLists(): void
    {
        // The client profile is authored for a tree with its modules installed:
        // its `prune.txt` and `.gitignore` ARE the installed-state lists. The
        // installer used to ask every profile for the kernel sample's extra
        // pair, so an export of that profile stopped before it resolved
        // anything, though the exporter would have read the files it has.
        $profile = self::root() . '/bin/export/resp';

        if (!is_file($profile . '/profile.json')) {
            self::markTestSkipped('This tree carries no client profile to export from.');
        }

        $decoded = json_decode((string) file_get_contents($profile . '/profile.json'), true);

        if (!is_array($decoded) || true !== ($decoded['install_modules'] ?? false)) {
            self::markTestSkipped('The client profile does not declare an installed tree.');
        }

        $result = self::execute([
            '--profile=bin/export/resp',
            '--modules=Health',
            '--print-command',
        ]);

        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringNotContainsString('prune.installed.txt', $result['stderr']);
        self::assertStringNotContainsString('.gitignore.installed', $result['stderr']);
        self::assertStringContainsString('bin/export/resp', $result['stdout']);
        self::assertStringContainsString('--profile-overlay', $result['stdout']);
    }

    #[Test]
    public function aServerEngineWithoutADsnIsRefused(): void
    {
        $result = self::execute(['--modules=Health', '--db=pgsql', '--print-command']);

        self::assertSame(2, $result['status']);
        self::assertStringContainsString('--db-dsn', $result['stderr']);
    }

    #[Test]
    public function anUnknownEngineIsRefused(): void
    {
        $result = self::execute(['--modules=Health', '--db=postgres', '--print-command']);

        self::assertSame(2, $result['status']);
        self::assertStringContainsString('sqlite', $result['stderr']);
        self::assertStringContainsString('mariadb', $result['stderr']);
    }

    #[Test]
    public function sqliteRefusesADsn(): void
    {
        $result = self::execute([
            '--modules=Health',
            '--db=sqlite',
            '--db-dsn=host=127.0.0.1;port=5432;dbname=nativa',
            '--print-command',
        ]);

        self::assertSame(2, $result['status']);
        self::assertStringContainsString('sqlite', $result['stderr']);
        self::assertStringContainsString('storage/data', $result['stderr']);
    }

    #[Test]
    public function theMysqlAliasNamesMariaDb(): void
    {
        // PDO reports MariaDB as `mysql`, and `Driver::fromName` accepts that
        // spelling. The installer must land on the canonical one, so the alias
        // inherits MariaDB's rules instead of being refused as unknown.
        $result = self::execute(['--modules=Health', '--db=mysql', '--print-command']);

        self::assertSame(2, $result['status'], 'The alias is MariaDB, so it needs a DSN like MariaDB.');
        self::assertStringContainsString('--db-dsn', $result['stderr']);
        self::assertStringNotContainsString('unknown --db', $result['stderr']);

        $accepted = self::execute([
            '--modules=Health',
            '--db=mysql',
            '--db-dsn=host=127.0.0.1;port=3306;dbname=nativa',
            '--print-command',
        ]);

        self::assertSame(0, $accepted['status'], $accepted['stderr']);
    }

    #[Test]
    public function noOperatorAndAPasswordAreRefused(): void
    {
        // The account step is the installer's answer to a panel nobody can
        // enter. `--no-operator` and `--operator-password` ask for opposite
        // trees, so the run stops before the export rather than picking one.
        $result = self::execute([
            '--modules=Health',
            '--no-operator',
            '--operator-password=a-long-enough-one',
            '--print-command',
        ]);

        self::assertSame(2, $result['status']);
        self::assertStringContainsString('--no-operator', $result['stderr']);
        self::assertStringContainsString('--operator-password', $result['stderr']);
    }

    #[Test]
    public function aShortOperatorPasswordIsRefused(): void
    {
        // A generated password is 24 characters; a typed one that cannot pass
        // the cheapest policy is a typo, and the export is minutes long.
        $result = self::execute([
            '--modules=Health',
            '--operator-password=short',
            '--print-command',
        ]);

        self::assertSame(2, $result['status']);
        self::assertStringContainsString('at least 8 characters', $result['stderr']);
    }

    #[Test]
    public function anInvalidPrefixIsRefused(): void
    {
        // The same rule `DatabaseConfigFile` applies at boot: MariaDB names one
        // database per module from this prefix, so a value it cannot spell must
        // fail here rather than in the new tree's first connection.
        foreach (['Nativa', 'nativa-db', '1nativa', 'nativa db'] as $prefix) {
            $result = self::execute([
                '--modules=Health',
                '--db=mariadb',
                '--db-dsn=host=127.0.0.1;port=3306;dbname=nativa',
                '--db-prefix=' . $prefix,
                '--print-command',
            ]);

            self::assertSame(2, $result['status'], sprintf('A prefix of "%s" must be refused.', $prefix));
            self::assertStringContainsString('--db-prefix', $result['stderr']);
            self::assertStringContainsString('lowercase', $result['stderr']);
        }

        $accepted = self::execute([
            '--modules=Health',
            '--db=mariadb',
            '--db-dsn=host=127.0.0.1;port=3306;dbname=nativa',
            '--db-prefix=nativa_2',
            '--print-command',
        ]);

        self::assertSame(0, $accepted['status'], $accepted['stderr']);
    }

    #[Test]
    public function checkRefusesAServerEngine(): void
    {
        $result = self::execute([
            '--modules=Health',
            '--db=pgsql',
            '--db-dsn=host=127.0.0.1;port=5432;dbname=nativa',
            '--check',
        ]);

        self::assertSame(2, $result['status']);
        self::assertStringContainsString('--check', $result['stderr']);
    }

    #[Test]
    public function theFormCarriesTheChosenThemesAndEngine(): void
    {
        // The whole form, answered the way an operator answers it: nothing in
        // the module checklist, two themes, the second one active, PostgreSQL
        // and its DSN box left alone, then the six identity defaults, the
        // operator's default address and a blank password, which is the one
        // the run generates. The run stops at the confirmation, so no tree is
        // written and the summary is the evidence.
        $output = self::driveForm([
            "\r",
            "\r",
            ' ', self::down(), ' ', "\r",
            self::down(), "\r",
            "\r", "\r", "\r", "\r", "\r", "\r", "\r",
            self::down(), "\r",
            "\r",
            "\r",
            'n', "\r",
        ]);

        self::assertStringContainsString('Target directory', $output, 'The target box was drawn first.');
        self::assertStringContainsString('Site name', $output, 'The settings screen was drawn.');
        self::assertStringContainsString('Operator e-mail', $output, 'The account address was asked in the form.');
        self::assertStringContainsString('Space toggles a module', $output, 'The module checklist was drawn.');
        self::assertStringContainsString('Space toggles a theme to ship', $output, 'The theme checklist was drawn.');
        self::assertStringContainsString('shipped theme', $output, 'The active-theme menu listed the checked themes.');
        self::assertStringContainsString('The engine the new tree stores its data in.', $output);
        self::assertStringContainsString('Database DSN', $output, 'The server engine asked for its DSN.');
        self::assertStringContainsString('themes: boson,erik (active: erik)', $output);
        self::assertStringContainsString('database: pgsql', $output);
        self::assertStringContainsString('operator: admin@example.test', $output);
        self::assertStringContainsString('target: ', $output);
        self::assertStringContainsString('Nothing exported.', $output);
    }

    #[Test]
    public function theFormAsksForTheTargetPath(): void
    {
        // The box the dialog used to lack: a run without --to still has a
        // target, because the installer's dist default names one, and the form
        // shows it. The run stops at the confirmation, so nothing is exported.
        $output = self::driveForm([
            "\r",
            "\r",
            "\r",
            "\r",
            "\r", "\r", "\r", "\r", "\r", "\r", "\r",
            "\r",
            "\r",
            'n', "\r",
        ], null, false);

        self::assertStringContainsString('Target directory', $output, 'The form asked where the tree goes.');
        self::assertStringContainsString('dist/kernel', $output, 'The box opened on the dist default.');
        self::assertStringContainsString('target: ', $output, 'The summary named the resolved target.');
        self::assertStringContainsString('Nothing exported.', $output);
    }

    #[Test]
    public function aPrintModeDrawsNoForm(): void
    {
        // The two print modes export nothing, so they ask nothing. `script`
        // gives the run a terminal; without one no form would draw anyway and
        // the assertion would pass for the wrong reason.
        if ('' === trim((string) shell_exec('command -v script 2>/dev/null'))) {
            self::markTestSkipped('No pty helper: `script` is not installed.');
        }

        $result = self::runCommand([
            'script',
            '-q',
            '-e',
            '-c',
            'bash ' . escapeshellarg(self::root() . '/bin/build/install-sample.sh')
                . ' --modules=Health --print-profile --site-name=PrintOnly',
            '/dev/null',
        ]);

        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertStringContainsString(
            '"install_modules"',
            str_replace("\r", '', $result['stdout']),
            'The overlay was printed.',
        );
        self::assertStringNotContainsString('Target directory', $result['stdout']);
        self::assertStringNotContainsString('Space toggles a module', $result['stdout']);
    }

    #[Test]
    public function theFormAsksItsQuestionsInOrder(): void
    {
        // The order is the contract: target, modules, themes, settings, engine.
        // Every box keeps its default, so the run stops at the confirmation and
        // no tree is written.
        $output = self::driveForm([
            "\r",
            "\r",
            "\r",
            "\r",
            "\r", "\r", "\r", "\r", "\r", "\r", "\r",
            "\r",
            "\r",
            'n', "\r",
        ]);

        $order = [
            'Target directory',
            'Space toggles a module',
            'Space toggles a theme to ship',
            'Site name',
            'The engine the new tree stores its data in.',
        ];

        $at = -1;

        foreach ($order as $needle) {
            $position = strpos($output, $needle);

            self::assertIsInt($position, sprintf('The form never drew "%s".', $needle));
            self::assertGreaterThan($at, $position, sprintf('"%s" arrived out of order.', $needle));

            $at = $position;
        }

        // The account address is part of the settings screen, and --no-operator
        // removes it: a run that creates nobody asks nobody.
        $withoutOperator = self::driveForm([
            "\r",
            "\r",
            "\r",
            "\r",
            "\r", "\r", "\r", "\r", "\r", "\r",
            "\r",
            'n', "\r",
        ], null, true, '--no-operator');

        self::assertStringContainsString('Site name', $withoutOperator, 'The settings screen still ran.');
        self::assertStringNotContainsString('Operator e-mail', $withoutOperator, 'No account, no address box.');
    }

    #[Test]
    public function theSummaryNamesTheSettingsItWillWrite(): void
    {
        $output = self::driveForm([
            "\r",
            "\r",
            "\r",
            "\r",
            "\r", "\r", "\r", "\r", "\r", "\r", "\r",
            "\r",
            "\r",
            'n', "\r",
        ], null, true, '--admin-email=admin@klient.test');

        self::assertStringContainsString('site: Nativa Kernel Sample', $output);
        self::assertStringContainsString('locale: sk_SK', $output);
        self::assertStringContainsString('timezone: Europe/Bratislava', $output);
        self::assertStringContainsString('admin: ', $output);
        self::assertStringNotContainsString('password:', $output, 'The summary carries no secret.');
        self::assertStringContainsString('Nothing exported.', $output);
    }

    #[Test]
    public function aCancelledChecklistExportsNothing(): void
    {
        $target = sys_get_temp_dir() . '/nativa-install-cancel-' . bin2hex(random_bytes(4));

        // Accept the target first, then press <Cancel> on the module
        // checklist: `dialog` answers Escape, `whiptail` ignores a lone
        // Escape and reaches the button with two tabs.
        $output = self::driveForm(array_merge(["\r"], self::cancel()), $target);

        self::assertStringContainsString('Space toggles a module', $output, 'The checklist was drawn before the cancel.');
        self::assertStringContainsString('Nothing exported.', $output);
        self::assertStringNotContainsString('Space toggles a theme to ship', $output, 'A cancelled choice asks nothing further.');
        self::assertDirectoryDoesNotExist($target, 'A cancelled checklist exports nothing.');
    }

    #[Test]
    public function theChosenEngineIsWrittenIntoTheNewTree(): void
    {
        $tree = sys_get_temp_dir() . '/nativa-install-engine-' . bin2hex(random_bytes(4));
        mkdir($tree, 0o750, true);

        try {
            $written = self::php([
                self::root() . '/bin/ops/sample-database.php',
                '--root=' . $tree,
                '--driver=pgsql',
                '--dsn=host=127.0.0.1;port=5432;dbname=nativa',
                '--prefix=nativa_test',
            ]);

            self::assertSame(0, $written['status'], $written['stderr']);
            self::assertSame('storage/config/database.json', trim($written['stdout']));

            $path = $tree . '/storage/config/database.json';

            self::assertFileExists($path);

            $config = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

            if (!is_array($config)) {
                self::fail('storage/config/database.json is not a JSON object.');
            }

            self::assertSame('pgsql', $config['driver'] ?? null);
            self::assertSame('host=127.0.0.1;port=5432;dbname=nativa', $config['dsn'] ?? null);
            self::assertSame('nativa_test', $config['prefix'] ?? null);
            self::assertSame(0o600, ((int) fileperms($path)) & 0o777);
        } finally {
            self::removeTree($tree);
        }
    }

    #[Test]
    public function sqliteIsWrittenWithoutADsn(): void
    {
        $tree = sys_get_temp_dir() . '/nativa-install-engine-' . bin2hex(random_bytes(4));
        mkdir($tree, 0o750, true);

        try {
            $written = self::php([
                self::root() . '/bin/ops/sample-database.php',
                '--root=' . $tree,
                '--driver=sqlite',
                '--dsn=',
                '--prefix=nativa',
            ]);

            self::assertSame(0, $written['status'], $written['stderr']);

            $config = json_decode(
                (string) file_get_contents($tree . '/storage/config/database.json'),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );

            if (!is_array($config)) {
                self::fail('storage/config/database.json is not a JSON object.');
            }

            self::assertSame('sqlite', $config['driver'] ?? null);
            self::assertArrayNotHasKey('dsn', $config);
        } finally {
            self::removeTree($tree);
        }
    }

    // The tool the installer picks on this machine, in the same order its
    // `dialog_tool()` uses: `dialog` first, `whiptail` second.
    private static function formTool(): string
    {
        return '' !== trim((string) shell_exec('command -v dialog 2>/dev/null')) ? 'dialog' : 'whiptail';
    }

    // The keys each tool listens for. `dialog` runs ncurses in keypad mode,
    // where a cursor-down arrives as `ESC O B`, and reads `ESC [ B` as Escape,
    // which cancels the box. `whiptail` reads `ESC [ B` as the arrow and
    // ignores a lone Escape, so its <Cancel> is two tabs away.
    private static function down(): string
    {
        return 'dialog' === self::formTool() ? "\x1bOB" : "\x1b[B";
    }

    /** @return list<string> */
    private static function cancel(): array
    {
        return 'dialog' === self::formTool() ? ["\x1b"] : ["\t", "\t", "\r"];
    }

    /**
     * Drive the installer's dialog form on a real terminal.
     *
     * `script` is what gives the child a pty: the installer asks for a form
     * only when its stdin is a terminal, and PHPUnit's is a pipe. Each key is
     * written only after the box it answers has gone quiet, so a key is never
     * lost to the tool's typeahead flush, and the run is killed if the form
     * never returns rather than hanging the suite. The dialog tool and `script`
     * are not everywhere, so the test skips where they are missing; the pin it
     * carries still resolves to this method.
     *
     * @param list<string> $keys
     */
    private static function driveForm(
        array $keys,
        ?string $target = null,
        bool $explicitTo = true,
        string $extra = '',
    ): string {

        if ('' === trim((string) shell_exec('command -v script 2>/dev/null'))) {
            self::markTestSkipped('No pty helper: `script` is not installed.');
        }

        if ('' === trim((string) shell_exec('command -v whiptail 2>/dev/null'))
            && '' === trim((string) shell_exec('command -v dialog 2>/dev/null'))) {
            self::markTestSkipped('No dialog tool: the form is not drawn in this environment.');
        }

        $target ??= sys_get_temp_dir() . '/nativa-install-form-' . bin2hex(random_bytes(4));

        $command = 'stty cols 100 rows 40 2>/dev/null; exec bash '
            . escapeshellarg(self::root() . '/bin/build/install-sample.sh')
            . ($explicitTo ? ' --to=' . escapeshellarg($target) : '')
            . ('' !== $extra ? ' ' . $extra : '');

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        /** @var array<string, string> $environment */
        $environment = array_merge((array) getenv(), [
            'TERM'  => 'xterm',
            'LANG'  => 'C.UTF-8',
            'COLUMNS' => '100',
            'LINES' => '40',
        ]);

        /** @var array<int, resource> $pipes */
        $pipes = [];
        $process = proc_open(
            ['script', '-q', '-e', '-c', $command, '/dev/null'],
            $descriptors,
            $pipes,
            self::root(),
            $environment,
        );

        self::assertIsResource($process, 'The installer did not start on a pty.');

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';

        $drain = static function () use ($pipes): string {
            $chunk = '';

            foreach ([$pipes[1], $pipes[2]] as $stream) {
                $chunk .= (string) stream_get_contents($stream);
            }

            return $chunk;
        };

        // A key sent before its box is drawn is a key nobody reads, so the
        // first one waits for the checklist to appear rather than for a fixed
        // sleep: the catalogue check runs before it and takes a moment.
        $waitFor = static function (string $needle) use (&$output, $pipes, $drain): void {
            $until = microtime(true) + 20;

            while (microtime(true) < $until && !str_contains($output, $needle)) {
                $read = [$pipes[1], $pipes[2]];
                $write = null;
                $except = null;

                if (false === stream_select($read, $write, $except, 0, 200_000)) {
                    return;
                }

                $output .= $drain();
            }
        };

        // A key sent while the next box is still opening is a key `dialog`
        // throws away: it flushes typeahead when a box starts, so a fixed
        // pause loses the answer on a runner slower than the pause. Waiting
        // for the screen to go quiet puts every key after that flush, which
        // is where an operator's typing lands too.
        $settle = static function () use (&$output, $drain): void {
            $deadline = microtime(true) + 20;
            $lastByte = microtime(true);

            while (microtime(true) < $deadline) {
                $chunk = $drain();

                if ('' !== $chunk) {
                    $output .= $chunk;
                    $lastByte = microtime(true);

                    continue;
                }

                if (microtime(true) - $lastByte >= 0.4) {
                    return;
                }

                usleep(50_000);
            }
        };

        $waitFor('Target directory');
        $settle();

        foreach ($keys as $key) {
            @fwrite($pipes[0], $key);
            $settle();
        }

        $deadline = microtime(true) + 60;

        while (microtime(true) < $deadline) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;

            if (false === stream_select($read, $write, $except, 0, 200_000)) {
                break;
            }

            $chunk = '';

            foreach ($read as $stream) {
                $chunk .= (string) stream_get_contents($stream);
            }

            $output .= $chunk;
            $status = proc_get_status($process);

            if (false === $status['running']) {
                $output .= (string) stream_get_contents($pipes[1])
                    . (string) stream_get_contents($pipes[2]);

                break;
            }
        }

        if (proc_get_status($process)['running']) {
            proc_terminate($process);
        }

        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $plain = preg_replace('/\x1b\[[0-9;?]*[A-Za-z]/', '', $output);

        return (string) $plain;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    private static function execute(array $arguments): array
    {
        return self::runCommand(array_merge(
            ['bash', self::root() . '/bin/build/install-sample.sh'],
            $arguments,
        ));
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    private static function php(array $arguments): array
    {
        return self::runCommand(array_merge(['php'], $arguments));
    }

    /**
     * @param list<string> $command
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    private static function runCommand(array $command): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        /** @var array<int, resource> $pipes */
        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes, self::root());

        self::assertIsResource($process, 'The installer did not start.');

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
