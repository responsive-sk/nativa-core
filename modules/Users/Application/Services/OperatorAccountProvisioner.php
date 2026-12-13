<?php

declare(strict_types = 1);

namespace Modules\Users\Application\Services;

use Modules\Core\Domain\Permissions;
use Modules\Database\Contracts\ConnectionInterface;
use Modules\Database\Infrastructure\Persistence\UnitOfWork;
use Modules\Security\Application\Services\PasswordHasher;
use Modules\Users\Infrastructure\Persistence\Repositories\RoleRepository;
use Modules\Users\Infrastructure\Persistence\Repositories\UserRepository;

/**
 * OperatorAccountProvisioner — the rows behind the first operator.
 *
 * `bin/nativa user:operator` was the only way to create one, which made the
 * panel's first-run wizard impossible without a shell. The rows are the same
 * whichever surface asks for them, so the rows live here and both callers read
 * this class: the CLI keeps its parsing, messages and exit codes, and the
 * wizard keeps its form.
 *
 * The transaction is part of the promise, not an implementation detail. An
 * account without its role is a locked door, so the account, the `operator`
 * role, the whole `Permissions::all()` vocabulary and the assignment either
 * all land or none does.
 *
 * The role name stays a literal here, as it was in the command: nothing in the
 * tree owns the string, and a lone constant would make every other spelling
 * look like a second owner (see `docs/name-ownership.md`).
 */
final readonly class OperatorAccountProvisioner
{
    public function __construct(private ConnectionInterface $db)
    {
    }

    /**
     * Create or repair the account, and return what changed.
     *
     * An e-mail that already exists is promoted and reactivated rather than
     * duplicated, because a freshly registered user is the common starting
     * point on a site somebody already touched. The password is re-hashed only
     * when the stored hash no longer verifies it, so a second run does not
     * rewrite a working hash.
     *
     * @param string $email    already validated and lower-cased by the caller
     * @param string $password the plain password to hash, never stored
     * @param string $name     the display name for a new account
     *
     * @return array{state: string, changes: list<string>, role: string}
     *         `state` is `created`, `updated` or `unchanged`
     */
    public function provision(
        string $email,
        #[\SensitiveParameter]
        string $password,
        string $name = 'Admin',
    ): array {
        return (new UnitOfWork($this->db))->transaction(
            fn (ConnectionInterface $db): array => $this->ensure($db, $email, $password, $name),
        );
    }

    /**
     * @return array{state: string, changes: list<string>, role: string}
     */
    private function ensure(ConnectionInterface $db, string $email, #[\SensitiveParameter] string $password, string $name): array
    {
        $role = 'operator';
        $roles = new RoleRepository($db);
        $users = new UserRepository($db);
        $hasher = new PasswordHasher();
        $changes = [];

        $roleId = $roles->ensureRole(
            self::id('role', $role),
            $role,
            'Full access to every permission in the admin area.',
        );

        foreach (Permissions::all() as $permission) {
            $permissionId = $roles->ensurePermission(
                self::id('permission', $permission),
                $permission,
                $permission,
                'general',
            );
            $roles->assignPermission($roleId, $permissionId);
        }

        $user = $users->findByEmail($email);
        $state = 'unchanged';

        if (null === $user) {
            $user = $users->insert([
                'id'       => bin2hex(random_bytes(16)),
                'name'     => $name,
                'email'    => $email,
                'password' => $hasher->hash($password),
            ]);
            $state = 'created';
            $changes[] = 'account created';
        } else {
            if (!$hasher->verify($password, $user->password())) {
                $users->updatePassword($user->id(), $hasher->hash($password));
                $changes[] = 'password set';
            }

            if (!$user->isActive()) {
                $users->update($user->id(), $user->name(), $user->email(), true);
                $changes[] = 'account reactivated';
            }
        }

        $currentRoleIds = $roles->roleIdsForUser($user->id());
        $users->assignRole($user->id(), $roleId);

        if (!\in_array($roleId, $currentRoleIds, true)) {
            $changes[] = 'role assigned';
        }

        if ('created' !== $state && [] !== $changes) {
            $state = 'updated';
        }

        return ['state' => $state, 'changes' => $changes, 'role' => $role];
    }

    /**
     * Deterministic ids for the rows this provisioner creates, so a re-run that
     * races another one cannot insert two roles with the same name.
     */
    private static function id(string $kind, string $name): string
    {
        return substr(hash('sha256', $kind . ':' . $name), 0, 32);
    }
}
