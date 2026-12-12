<?php

declare(strict_types = 1);

namespace Tests\Support;

use RuntimeException;

/**
 * CacheState — the parts of `storage/cache` a test may delete, put back after.
 *
 * The operator-state guard treats `storage/cache` as the install's state, and
 * rightly: a discovery cache or a migration marker a test deletes is a file
 * the next request has to rebuild. The tests below must delete them, because
 * installing a module invalidates both, so each captures the named entries
 * before it starts and restores them when it ends. A warm workstation then
 * ends a run with the cache it started with, which is what the guard compares.
 *
 * Only the named entries are read: `storage/cache/` also holds the pinned
 * mago and lekalo binaries (122 MB on a workstation), and a snapshot of the
 * whole directory is an OOM rather than a restore. Bytes, not mtimes: the
 * guard hashes contents, and a cache's validity is its source fingerprint,
 * not its own timestamp.
 */
final class CacheState
{
    /** @var array<string, string> absolute path => bytes */
    private array $files = [];

    /**
     * @param list<string> $paths files or directories, relative to $root
     */
    public function __construct(
        private readonly string $root,
        private readonly array $paths,
    ) {
    }

    public function capture(): void
    {
        $this->files = [];

        foreach ($this->paths as $relative) {
            $target = $this->root . '/' . $relative;

            if (is_file($target)) {
                $this->files[$target] = (string) file_get_contents($target);

                continue;
            }

            if (!is_dir($target)) {
                continue;
            }

            foreach ($this->walk($target) as $file) {
                $this->files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
        }
    }

    public function restore(): void
    {
        foreach ($this->paths as $relative) {
            $target = $this->root . '/' . $relative;

            if (is_file($target) && !isset($this->files[$target])) {
                unlink($target);

                continue;
            }

            if (!is_dir($target)) {
                continue;
            }

            foreach ($this->walk($target) as $file) {
                $path = $file->getPathname();

                if (!isset($this->files[$path]) && is_file($path)) {
                    unlink($path);
                }
            }
        }

        foreach ($this->files as $path => $bytes) {
            $dir = dirname($path);

            if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
                throw new RuntimeException('Cannot recreate ' . $dir);
            }

            file_put_contents($path, $bytes);
        }
    }

    /**
     * @return iterable<\SplFileInfo>
     */
    private function walk(string $dir): iterable
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($entries as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->isFile()) {
                yield $entry;
            }
        }
    }
}
