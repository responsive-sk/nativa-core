<?php

declare(strict_types = 1);

namespace Modules\Setup\Application\DTOs;

use Modules\Database\Infrastructure\Persistence\Driver;

/**
 * SetupEngineChoice — the engine the wizard validated, before it is written.
 *
 * A value object rather than three strings: the probe, the write and the lock
 * all read the same validated answer, so a driver normalized from the `mysql`
 * alias cannot be spelled one way in the file and another in the lock.
 */
final readonly class SetupEngineChoice
{
    public function __construct(
        public Driver $driver,
        public string $dsn,
        public string $prefix,
    ) {
    }

    /**
     * Whether this engine lives on a server, and therefore has a target to
     * probe and a DSN to write.
     */
    public function isServer(): bool
    {
        return Driver::Sqlite !== $this->driver;
    }
}
