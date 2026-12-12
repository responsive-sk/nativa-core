<?php

declare(strict_types = 1);

namespace Modules\Core\Domain\Contracts;

use Modules\Core\Domain\DiscoveryEntry;

/**
 * DiscoveryContributor — a module's own entries for `/.well-known/ard.json`.
 *
 * The interface deliberately has no request argument: a contributor answers
 * from the artifact it owns and the path that serves it. `DiscoveryManifestAction`
 * owns the absolute URL, the URN publisher segment, the document shape and the
 * response, so a module never assembles a manifest.
 */
interface DiscoveryContributor
{
    /**
     * Every artifact this module publishes that an agent can fetch.
     *
     * @return list<DiscoveryEntry>
     */
    public function entries(): array;
}
