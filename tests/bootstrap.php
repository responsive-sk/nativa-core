<?php

declare(strict_types = 1);

/*
 * tests/bootstrap.php — the harness boots the REAL kernel init, not a
 * fixture. A fixture init that drifts from src/init.php is exactly the
 * staleness this harness exists to catch: what the tests dispatch through
 * is what :8000 serves.
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/src/init.php';

/*
 * The run may not write the install's own storage. The suite gives every test
 * that needs a database a temporary one; a test that skipped that is a write
 * the operator keeps, so the snapshot is taken here and the difference fails
 * the process at shutdown. `logs` and `sessions` are left out on purpose:
 * both move during an ordinary request (see Tests\Support\OperatorState).
 *
 * The test name comes from OperatorStateExtension, which `phpunit.xml`
 * registers: the shutdown function runs after the runner, when only that
 * subscriber still knows which test was last prepared.
 */
\Tests\Support\OperatorState::watch();

register_shutdown_function(static function (): void {
    $changes = \Tests\Support\OperatorState::leaked();

    if ([] === $changes) {
        return;
    }

    $test = \Tests\Support\OperatorState::current();

    fwrite(STDERR, "\nOperator state changed during the test run:\n  "
        . implode("\n  ", $changes)
        . (null === $test ? '' : "\nLast test started: " . $test)
        . "\nA test wrote the install's storage; give it a temporary database"
        . " (Tests\Support\SqliteDatabase) or remove its write.\n\n");

    exit(1);
});
