<?php

declare(strict_types = 1);

namespace Modules\Setup\Application\Services;

use Modules\Database\Contracts\ConnectionInterface;
use Modules\Settings\Infrastructure\Persistence\Repositories\SettingsRepository;
use Throwable;

/**
 * SetupDefaults — what the account step proposes before anything is typed.
 *
 * Two sources, and neither is a copy of the other:
 *
 *  - **The seed.** The `settings` rows the migrator writes are the vocabulary
 *    the wizard's six keys come from, and they carry the default a site with
 *    no profile starts as. `locale` is one of them (`sk_SK`), which is why the
 *    profile does not need to spell it.
 *  - **The deployment profile.** `config/deploy.php` is the identity a BUILD
 *    starts with, applied by `settings:profile`; the exporter generates it from
 *    the tree's profile, so it is the same file a responsive.sk artifact boots
 *    with. A key the profile names wins over the seed.
 *
 * The proposal is only a proposal: the operator edits every field before the
 * wizard writes anything, and `SetupIdentity` validates the submitted values,
 * not these.
 *
 * A tree that never answered a request has no `settings` table yet, and a tree
 * built for a deployment has no reason to keep a profile forever. Both answer
 * with whatever they do have, and a missing source is an empty proposal rather
 * than a failure: the wizard must still render its form.
 */
final readonly class SetupDefaults
{
    public function __construct(
        private ConnectionInterface $db,
        private string $basePath,
    ) {
    }

    /**
     * The six identity values, in the order the form asks for them.
     *
     * @return array<string, string>
     */
    public function identity(): array
    {
        $values = $this->stored();

        foreach ($this->profile() as $key => $value) {
            $values[$key] = $value;
        }

        return $values;
    }

    /**
     * What the settings table already holds, filtered to the wizard's keys.
     *
     * @return array<string, string>
     */
    private function stored(): array
    {
        try {
            $settings = (new SettingsRepository($this->db))->all();
        } catch (Throwable) {
            // No schema yet: the first-run case this wizard exists for.
            return [];
        }

        $values = [];

        foreach (SetupIdentity::keys() as $key) {
            if (isset($settings[$key]) && is_scalar($settings[$key])) {
                $values[$key] = trim((string) $settings[$key]);
            }
        }

        return $values;
    }

    /**
     * The identity a build of this tree starts with, filtered to the same keys.
     *
     * Read with `require`, the way `settings:profile` reads it, and restricted
     * to the six keys the wizard writes: a profile that also names `theme` or a
     * mail transport does not get to put those values into this form.
     *
     * @return array<string, string>
     */
    private function profile(): array
    {
        $file = rtrim($this->basePath, '/') . '/config/deploy.php';

        if (!is_file($file) || !is_readable($file)) {
            return [];
        }

        try {
            $profile = require $file;
        } catch (Throwable) {
            // A profile this process cannot read leaves the seed in place; the
            // build that ships it reports the refusal where it is applied.
            return [];
        }

        if (!is_array($profile)) {
            return [];
        }

        $values = [];

        foreach (SetupIdentity::keys() as $key) {
            if (array_key_exists($key, $profile) && is_scalar($profile[$key])) {
                $values[$key] = trim((string) $profile[$key]);
            }
        }

        return $values;
    }
}
