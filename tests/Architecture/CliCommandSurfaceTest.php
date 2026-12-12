<?php

declare(strict_types = 1);

namespace Tests\Architecture;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * CliCommandSurfaceTest — the console has no hot-swap command.
 *
 * The article's claim is one sentence: a module is added or removed and the
 * next request renders the new set, so there is nothing to reload and nothing
 * to restart. The negative half of that claim is this file. A `reload` or
 * `restart` command is how an operator would look for the step the tree says
 * does not exist, and a command that quietly appeared would make the article
 * wrong without breaking a test.
 *
 * The dispatch table is the surface, not the help text: `bin/nativa` already
 * has a contract that the dispatch, the options table and the usage lines
 * cannot drift apart, so a command absent from the switch cannot be offered
 * by the help alone. Reading source rather than running the CLI keeps the test
 * true for a checkout with no database and no installed module.
 */
final class CliCommandSurfaceTest extends TestCase
{
    #[Test]
    public function theConsoleDispatchesNoReloadOrRestartCommand(): void
    {
        $source = file_get_contents(APP_BASE_PATH . '/bin/nativa');

        self::assertIsString($source, 'bin/nativa could not be read, so the command surface was not checked.');

        self::assertMatchesRegularExpression(
            "/^\s*case '([a-z][a-z0-9:-]*)':/m",
            $source,
            'the dispatch table did not match: the case labels moved and this test would assert nothing.',
        );

        preg_match_all("/^\s*case '([a-z][a-z0-9:-]*)':/m", $source, $matches);

        /** @var list<string> $commands */
        $commands = $matches[1];

        // The positive control: you cannot prove the absence of two names in a
        // list you failed to read. `module:remove` is the command whose effect
        // replaces a restart, so the same surface carries both facts.
        self::assertContains('module:remove', $commands);

        foreach (['reload', 'restart', 'hot-swap'] as $forbidden) {
            self::assertNotContains(
                $forbidden,
                $commands,
                'bin/nativa dispatches `' . $forbidden . '`, a step the article says does not exist.',
            );
        }
    }
}
