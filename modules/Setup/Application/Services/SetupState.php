<?php

declare(strict_types = 1);

namespace Modules\Setup\Application\Services;

use Modules\Database\Contracts\ConnectionInterface;
use Throwable;

/**
 * SetupState — the one answer to "is this wizard open".
 *
 * Two facts close it and either is enough: an account exists, or the tree was
 * already claimed. The account is the real guard, because the row is what
 * makes a site a site. The lock is the second lock, so deleting one file
 * cannot reopen a tree somebody already set up.
 *
 * A tree that never answered a request has no `users` table, because the
 * first-request migration has not created it yet. That is the state the wizard
 * exists for, so a missing table reads as no account rather than as an error.
 * A connection that fails for another reason is also reported as no account,
 * and only because `src/http.php` boots migrations before routing: a broken
 * written config fails the request before this service is ever built, so the
 * branch cannot hand an unclaimed form to a tree that cannot use it.
 */
final readonly class SetupState
{
    public function __construct(
        private ConnectionInterface $db,
        private string $basePath,
    ) {
    }

    public function isOpen(): bool
    {
        return !$this->hasAccount() && !is_file($this->lockPath());
    }

    /**
     * Whether the `users` table holds at least one row.
     *
     * Reads one row rather than counting: the question is "any", and a table
     * of ten thousand accounts answers it as fast as an empty one.
     */
    public function hasAccount(): bool
    {
        try {
            return false !== $this->db->query('SELECT 1 FROM users LIMIT 1')->fetchColumn();
        } catch (Throwable) {
            // No schema yet (the first-run case), or a connection this process
            // could not open. Both mean "no account this wizard would replace".
            return false;
        }
    }

    public function lockPath(): string
    {
        return rtrim($this->basePath, '/') . '/storage/data/setup.lock';
    }

    /**
     * Write the lock that records the tree was claimed.
     *
     * Two keys and nothing else: the wizard is not a record of who signed up,
     * and an address or a hash in this file would outlive the form that asked
     * for it. Written through a temp file and renamed, so a reader never sees
     * half an object, and mode 0600 because the file names when the site was
     * claimed, which is not a public fact.
     */
    public function close(string $engine): void
    {
        $path = $this->lockPath();
        $dir = dirname($path);

        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('cannot create %s', $dir));
        }

        $json = json_encode(
            ['created_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM), 'engine' => $engine],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        );

        $tmp = $path . '.tmp';

        if (false === file_put_contents($tmp, $json . "\n", LOCK_EX)) {
            throw new \RuntimeException(sprintf('cannot write %s', $tmp));
        }

        chmod($tmp, 0o600);

        if (!rename($tmp, $path)) {
            throw new \RuntimeException(sprintf('cannot move %s into place', $tmp));
        }
    }
}
