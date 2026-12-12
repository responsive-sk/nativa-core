<?php

declare(strict_types = 1);

namespace Modules\Presentations\Infrastructure\Persistence\Migrations;

use Modules\Core\Infrastructure\Attributes\AsMigrator;
use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Core\Interfaces\CLI\MigratorInterface;
use Modules\Presentations\Infrastructure\Persistence\PresentationsSchema;

/**
 * PresentationsDatabaseMigrator — creates presentations.db.
 *
 * The DDL lives in `PresentationsSchema`, the same class the service calls when
 * a request reaches the module before the migration marker did. Two owners of
 * the schema would be two schemas.
 */
#[AsMigrator(module: 'presentations', table: 'presentations')]
final readonly class PresentationsDatabaseMigrator implements MigratorInterface
{
    public function __construct(private \PDO $pdo)
    {
    }

    public function run(CliOutput $output): void
    {
        $output->writeln('<info>Migrating presentations.db...</info>');

        PresentationsSchema::install($this->pdo);

        $output->writeln('<info>  ✓ Created tables: presentations, presentation_slides, presentation_slide_sections</info>');
    }
}
