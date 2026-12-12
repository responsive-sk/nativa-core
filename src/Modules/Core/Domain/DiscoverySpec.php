<?php

declare(strict_types = 1);

namespace Modules\Core\Domain;

/**
 * DiscoverySpec: the version the agent manifest declares.
 *
 * An enum rather than a class constant because the value is a version string,
 * not a name the rest of the tree spells; the case keeps it in one place
 * without adding a declaration to the name-ownership ledger.
 */
enum DiscoverySpec: string
{
    case AiCatalog = '1.0';
}
