<?php

declare(strict_types = 1);

namespace Tests\Support;

use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * OperatorStateExtension — tells the guard which test is running.
 *
 * `tests/bootstrap.php` fails a run that changed the install's storage, but
 * the shutdown function knows only that SOMETHING changed. This extension
 * subscribes to the one event that names the next test, so the failure can
 * print the test whose `setUp()`, body or `tearDown()` wrote. The subscriber
 * is registered by `phpunit.xml`, which keeps the hook in the runner rather
 * than in a base class every test would have to extend.
 */
final class OperatorStateExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscribers(
            new class () implements PreparationStartedSubscriber {
                public function notify(PreparationStarted $event): void
                {
                    OperatorState::running($event->test()->id());
                }
            },
        );
    }
}
