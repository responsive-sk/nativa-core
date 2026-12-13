<?php

declare(strict_types = 1);

namespace Modules\Tooling;

use Modules\Core\Application\Services\DiscoveryCache;
use Modules\Core\Infrastructure\Bootstrap\Bootstrapper;
use Modules\Core\Infrastructure\Paths\AppPaths;
use RuntimeException;
use Throwable;

/**
 * ModuleInstaller — the add/remove half of bin/nativa, as a service.
 *
 * bin/nativa used to own copyTree/deleteTree and every refusal inline, which
 * meant the lifecycle contract (round trip leaves a byte-identical tree, a
 * second add refuses, removal while imported refuses) was only provable by
 * shelling out and eyeballing output. The CLI is now a thin printer over
 * this class; ModuleLifecycleTest drives it in-process instead.
 *
 * Every refusal throws RuntimeException with the exact message bin/nativa
 * prints — one source of truth for the wording, two front-ends (CLI, tests).
 *
 * A slice appears complete or not at all. The copy lands in a sibling staging
 * directory whose name is not a valid module name, and one rename moves it into
 * place; removal renames the slice out of the tree before deleting it. Every
 * operation that changes the tree holds one non-blocking lifecycle lock, and
 * the lock is re-entrant inside a process so the registry can call the
 * installer while it holds the same lock.
 *
 * The class is not `readonly` because PHP refuses a static property there, and
 * the re-entrant lock keeps its depth in one. The service itself is still
 * immutable: the catalogue is `private readonly`.
 */
final class ModuleInstaller
{
    /**
     * How many nested lock holders this process has. Zero means the file lock
     * is not held; a nested call increments it instead of asking `flock()` for
     * the same lock twice, which would deadlock against itself.
     */
    private static int $lockDepth = 0;

    public function __construct(
        private readonly ModuleCatalog $catalog,
    ) {
    }

    public static function fromAppPaths(): self
    {
        return new self(ModuleCatalog::fromAppPaths());
    }

    /**
     * Run one lifecycle transaction under the process-wide module lock.
     *
     * The lock is advisory and non-blocking: a second writer is refused before
     * it copies anything, rather than queued behind an operation that may take
     * seconds. `flock()` is released by the OS when the process exits, so a
     * crashed writer leaves an empty lock file and no stale held lock.
     *
     * A nested call (the registry holding the lock and calling `add()`, or a
     * test calling `add()` inside `withLock()`) proceeds on the depth counter.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @throws RuntimeException when another process holds the lock
     *
     * @return T
     */
    public static function withLock(callable $operation): mixed
    {
        if (self::$lockDepth > 0) {
            self::$lockDepth++;

            try {
                return $operation();
            } finally {
                self::$lockDepth--;
            }
        }

        $path = self::lockPath();
        $directory = dirname($path);

        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Cannot create the module lock directory: %s', $directory));
        }

        $handle = @fopen($path, 'c');

        if (false === $handle) {
            throw new RuntimeException(sprintf('Cannot open the module lock: %s', $path));
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new RuntimeException(sprintf('Another module operation is running (lock: %s).', $path));
        }

        self::$lockDepth = 1;

        try {
            return $operation();
        } finally {
            self::$lockDepth = 0;
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Install a catalogued module: refuse an incomplete closure BEFORE
     * copying anything (a half-installed module answers for dependencies
     * that never arrived), then copy the slice verbatim and flush.
     *
     * @throws RuntimeException on refusal (unknown / invalid / installed / closure)
     *
     * @return array{copied: int, flushed: int}
     */
    public function add(string $name): array
    {
        return self::withLock(fn (): array => $this->addLocked($name));
    }

    /**
     * @throws RuntimeException on refusal (unknown / invalid / installed / closure)
     *
     * @return array{copied: int, flushed: int}
     */
    private function addLocked(string $name): array
    {
        $manifest = $this->catalog->manifest($name);

        if (!ModuleCatalog::isValidName($name)) {
            throw new RuntimeException(sprintf("Invalid module name '%s'.", $name));
        }

        if ($this->catalog->isInstalled($name)) {
            throw new RuntimeException(sprintf("Module '%s' is already installed — refusing to overwrite the installed slice.", $name));
        }

        $missing = $this->catalog->missingDependencies($manifest);

        if ([] !== $missing) {
            throw new RuntimeException(sprintf(
                "Cannot install '%s': missing dependencies: %s. Install them first (or add them to the catalog). Nothing was copied.",
                $name,
                implode(', ', $missing),
            ));
        }

        $this->sweep();

        // The target follows the catalogue's shape: a grouped module installs
        // into `src/Modules/<Group>/<Name>/` with the namespace to match, so
        // `module:add` and `module:remove` never disagree with `catalogued()`.
        $target = $this->catalog->installedPath($name);
        $copied = self::installTree($manifest->sourceDir, $target);

        // The new slice may carry #[AsMigrator] classes, so the first-request
        // marker must not outlive the module set it was written for. The
        // discovery cache records the same module set, so it goes with it.
        Bootstrapper::invalidateMigrations();
        DiscoveryCache::clearCache();

        return ['copied' => $copied, 'flushed' => $this->flushPageCache()];
    }

    /**
     * Install a module and every catalogued dependency it needs, dependencies
     * first.
     *
     * The plan is resolved in full BEFORE the first copy: a cycle or a
     * dependency that is neither installed nor catalogued refuses the whole
     * operation and leaves the tree untouched. Already-installed dependencies
     * are skipped, not reinstalled — this is an install step, not a repair.
     *
     * A failure after the first copy removes the slices this call created, in
     * reverse order, and rethrows the original error. The discovery cache and
     * the migration marker are invalidated once for the whole plan.
     *
     * @throws RuntimeException on refusal (unknown / invalid / installed / closure / cycle)
     *
     * @return array{copied: int, flushed: int, installed: list<string>}
     */
    public function addWithDependencies(string $name): array
    {
        return self::withLock(fn (): array => $this->addWithDependenciesLocked($name));
    }

    /**
     * @throws RuntimeException on refusal (unknown / invalid / installed / closure / cycle)
     *
     * @return array{copied: int, flushed: int, installed: list<string>}
     */
    private function addWithDependenciesLocked(string $name): array
    {
        return $this->applyPlan($this->installPlan($name));
    }

    /**
     * Install several modules and their closure in one plan.
     *
     * The wizard offers a checkbox per catalogue entry, so the set arrives as a
     * LIST rather than as one root. Calling `addWithDependencies()` once per
     * tick would preflight each module separately: a set whose second member
     * has an uncatalogued dependency would install the first one and then
     * refuse the rest, which is the half state this lifecycle exists to avoid.
     * The union is therefore resolved into one plan, preflighted once, copied in
     * dependency order and rolled back as a whole.
     *
     * A ticked name that is already installed is skipped, not refused: the page
     * lists every catalogue entry, so a stale tab or a hand-written POST can
     * name one, and `installPlan()` refuses an installed root because a single
     * install must not overwrite a slice.
     *
     * An empty list returns before the lock: there is nothing to serialise, and
     * a wizard that closes on a tree with no catalogue should not contend with
     * a build for a plan it does not have.
     *
     * @param list<string> $names
     *
     * @throws RuntimeException on refusal (unknown / invalid / closure / cycle)
     *
     * @return array{copied: int, flushed: int, installed: list<string>}
     */
    public function installAll(array $names): array
    {
        if ([] === $names) {
            return ['copied' => 0, 'flushed' => 0, 'installed' => []];
        }

        return self::withLock(fn (): array => $this->applyPlan($this->batchPlan($names)));
    }

    /**
     * Resolve several roots into one plan, in dependency order.
     *
     * `walkDependency()` already carries the cycle detection and the closure
     * rule, so the batch shares them instead of restating them: the plan and the
     * `done` set live across roots, which is what makes a module named by two
     * roots appear once and before both.
     *
     * @param list<string> $names
     *
     * @throws RuntimeException on refusal (unknown / invalid / closure / cycle)
     *
     * @return list<string>
     */
    private function batchPlan(array $names): array
    {
        $plan = [];
        $visiting = [];
        $done = [];

        foreach ($names as $name) {
            if (!ModuleCatalog::isValidName($name)) {
                throw new RuntimeException(sprintf("Invalid module name '%s'.", $name));
            }

            if (in_array($name, ModuleCatalog::KERNEL_MODULES, true) || $this->catalog->isInstalled($name)) {
                continue;
            }

            $this->walkDependency($name, $name, $plan, $visiting, $done);
        }

        return $plan;
    }

    /**
     * Copy a resolved plan, and undo exactly what it created when a copy fails.
     *
     * One implementation for one root and for a batch: the rollback rule (remove
     * in reverse order, invalidate the caches once for the plan, rethrow the
     * original error) is the contract of both entry points, and a second copy of
     * it would be the copy of a fact this class exists to own.
     *
     * @param list<string> $plan
     *
     * @throws Throwable the original copy failure, after the rollback
     *
     * @return array{copied: int, flushed: int, installed: list<string>}
     */
    private function applyPlan(array $plan): array
    {
        $this->sweep();

        $copied = 0;
        /** @var list<string> $installed */
        $installed = [];

        try {
            foreach ($plan as $module) {
                $manifest = $this->catalog->manifest($module);
                $copied += self::installTree($manifest->sourceDir, $this->catalog->installedPath($module));
                $installed[] = $module;
            }
        } catch (Throwable $e) {
            foreach (array_reverse($installed) as $module) {
                $this->removeInstalledQuietly($module);
            }

            // The cache was built for the set this call touched, and the
            // rollback may have left the tree at an intermediate state. One
            // invalidation for the plan, not one per module. A page rendered
            // while the plan was mid-copy belongs to a module set that no
            // longer exists, so the page cache goes with the other two.
            Bootstrapper::invalidateMigrations();
            DiscoveryCache::clearCache();
            $this->flushPageCache();

            throw $e;
        }

        Bootstrapper::invalidateMigrations();
        DiscoveryCache::clearCache();

        return ['copied' => $copied, 'flushed' => $this->flushPageCache(), 'installed' => $plan];
    }

    /**
     * Replace an installed slice with a fresh copy of its catalogue entry, in
     * one visible step.
     *
     * A fresh copy is staged beside the installed slice first; only then is the
     * installed slice renamed aside and the staged copy renamed into place. A
     * failure before the swap leaves the previous slice untouched, and a
     * failure during the swap puts the previous slice back. Importers do not
     * block the operation: the same namespace is being replaced, so a holder
     * never loses its target.
     *
     * The new copy always lands at the path the catalogue's shape prescribes.
     * A slice installed flat before its module was filed into a group is
     * therefore relocated, not refreshed in place: the source declares the
     * grouped namespace, and only the grouped path resolves it.
     *
     * @throws RuntimeException on refusal (invalid / not catalogued / not installed /
     *                              missing dependency) or a failed copy
     *
     * @return array{copied: int, flushed: int, leftovers: list<string>}
     */
    public function reinstall(string $name): array
    {
        return self::withLock(fn (): array => $this->reinstallLocked($name));
    }

    /**
     * @throws RuntimeException on refusal (invalid / not catalogued / not installed /
     *                              missing dependency) or a failed copy
     *
     * @return array{copied: int, flushed: int, leftovers: list<string>}
     */
    private function reinstallLocked(string $name): array
    {
        if (!ModuleCatalog::isValidName($name)) {
            throw new RuntimeException(sprintf("Invalid module name '%s'.", $name));
        }

        $manifest = $this->catalog->manifest($name);
        $target = $this->catalog->existingInstalledPath($name);

        if (null === $target) {
            throw new RuntimeException(sprintf(
                "Cannot reinstall '%s': it is not installed. Use module:add instead.",
                $name,
            ));
        }

        $missing = $this->catalog->missingDependencies($manifest);

        if ([] !== $missing) {
            throw new RuntimeException(sprintf(
                "Cannot reinstall '%s': missing dependencies: %s. The previous slice was restored.",
                $name,
                implode(', ', $missing),
            ));
        }

        $this->sweep();

        // The destination follows the catalogue's shape; `$target` is the
        // slice as it exists, which may be the flat path of a module since
        // filed into a group.
        $destination = $this->catalog->installedPath($name);
        $staging = dirname($destination) . DIRECTORY_SEPARATOR . self::siblingPrefix('install', $name)
            . bin2hex(random_bytes(6));

        try {
            $copied = self::copyTree($manifest->sourceDir, $staging);
        } catch (Throwable $e) {
            self::removeQuietly($staging);

            throw new RuntimeException(sprintf(
                "Cannot reinstall '%s': the previous slice was restored: %s",
                $name,
                $e->getMessage(),
            ), 0, $e);
        }

        // The backup is named `.reinstall-`, not `.trash-`, because the two
        // need opposite recovery: a trash left by a removal is gone on
        // purpose, while a backup left by a crashed reinstall is the only
        // copy of a module whose target is missing. `sweep()` restores the
        // second and deletes the first.
        $backup = dirname($target) . DIRECTORY_SEPARATOR . self::siblingPrefix('reinstall', $name)
            . bin2hex(random_bytes(6));

        if (!@rename($target, $backup)) {
            self::removeQuietly($staging);

            throw new RuntimeException(sprintf(
                "Cannot reinstall '%s': the previous slice was restored: it could not be moved aside.",
                $name,
            ));
        }

        if (!@rename($staging, $destination)) {
            $restored = @rename($backup, $target);
            self::removeQuietly($staging);

            if ($restored) {
                throw new RuntimeException(sprintf(
                    "Cannot reinstall '%s': the previous slice was restored: the staged copy could not be moved into place.",
                    $name,
                ));
            }

            throw new RuntimeException(sprintf(
                "Cannot reinstall '%s': the staged copy could not be moved into place and the previous slice could not be restored from %s.",
                $name,
                $backup,
            ));
        }

        $leftovers = [];

        // The swap completed, so the backup is now an ordinary leftover. It is
        // renamed to `.trash-` before the delete for one reason: a
        // `.reinstall-` sibling is restored by `sweep()` when its target is
        // missing, and a backup that outlived a completed reinstall would
        // resurrect the module after an operator later removes it.
        $trash = dirname($backup) . DIRECTORY_SEPARATOR . self::siblingPrefix('trash', $name)
            . bin2hex(random_bytes(6));
        $settled = @rename($backup, $trash) ? $trash : $backup;

        try {
            self::deleteTree($settled);
        } catch (Throwable $e) {
            // The module is installed; failing now would report a state that is
            // not true. The leftover is named and swept by the next operation.
            error_log(sprintf('[modules] could not delete %s: %s', $settled, $e->getMessage()));
            $leftovers[] = $settled . ' (trash — could not be deleted)';
        }

        // A copy in the other shape would survive a refresh of the canonical
        // slice and keep answering its old namespace. The swap is complete, so
        // the stray is an ordinary leftover.
        foreach ($this->catalog->installedCopies($name) as $stray) {
            if ($stray === $destination) {
                continue;
            }

            $strayTrash = self::removeTree($stray);

            if (null !== $strayTrash) {
                $leftovers[] = $strayTrash . ' (trash — could not be deleted)';
            }
        }

        Bootstrapper::invalidateMigrations();
        DiscoveryCache::clearCache();

        return ['copied' => $copied, 'flushed' => $this->flushPageCache(), 'leftovers' => $leftovers];
    }

    /**
     * Dependencies in install order, the requested module last.
     *
     * @throws RuntimeException on refusal (unknown / invalid / installed / closure / cycle)
     *
     * @return list<string>
     */
    private function installPlan(string $name): array
    {
        if (!ModuleCatalog::isValidName($name)) {
            throw new RuntimeException(sprintf("Invalid module name '%s'.", $name));
        }

        if ($this->catalog->isInstalled($name)) {
            throw new RuntimeException(sprintf("Module '%s' is already installed — refusing to overwrite the installed slice.", $name));
        }

        $plan = [];
        $visiting = [];
        $done = [];

        $this->walkDependency($name, $name, $plan, $visiting, $done);

        return $plan;
    }

    /**
     * Post-order walk: every dependency is appended before the module that
     * imports it. The visiting set is what turns a cycle into a refusal rather
     * than infinite recursion, and it names the cycle in the message.
     *
     * @param list<string>        $plan
     * @param array<string, true> $visiting
     * @param array<string, true> $done
     *
     * @throws RuntimeException on refusal (unknown / closure / cycle)
     */
    private function walkDependency(
        string $module,
        string $root,
        array &$plan,
        array &$visiting,
        array &$done,
    ): void {
        if (in_array($module, ModuleCatalog::KERNEL_MODULES, true) || isset($done[$module])) {
            return;
        }

        if (isset($visiting[$module])) {
            $path = array_keys($visiting);
            $start = array_search($module, $path, true);
            $cycle = false === $start ? [$module] : array_slice($path, $start);
            $cycle[] = $module;

            throw new RuntimeException(sprintf(
                "Cannot install '%s': dependency cycle: %s. Nothing was copied.",
                $root,
                implode(' -> ', $cycle),
            ));
        }

        $visiting[$module] = true;

        try {
            $manifest = $this->catalog->manifest($module);

            foreach ($manifest->closure() as $dependency) {
                if (in_array($dependency, ModuleCatalog::KERNEL_MODULES, true)
                    || $this->catalog->isInstalled($dependency)
                ) {
                    continue;
                }

                if (!$this->catalog->isCatalogued($dependency)) {
                    throw new RuntimeException(sprintf(
                        "Cannot install '%s': missing dependencies: %s (not in the catalog). Nothing was copied.",
                        $root,
                        $dependency,
                    ));
                }

                $this->walkDependency($dependency, $root, $plan, $visiting, $done);
            }
        } finally {
            unset($visiting[$module]);
        }

        $done[$module] = true;

        if (!$this->catalog->isInstalled($module)) {
            $plan[] = $module;
        }
    }

    /**
     * Remove an installed slice. Refuses while another installed module
     * imports it (unless forced), and never touches module data: the code
     * is not the data, so leftovers are reported, not deleted.
     *
     * Three shapes are kept and named: the module database and its sqlite
     * journals under `storage/data`, a module-scoped uploads directory under
     * `storage/uploads`, and a workspace package under `Frontend/packages`.
     * The uploads root itself is shared, so only the directory named after the
     * module is attributable to it.
     *
     * The slice leaves the tree in one rename. If deleting the renamed tree
     * fails, the module is still gone: the trash path is reported as a leftover
     * and the removal does not fail for a state that is already true.
     *
     * @throws RuntimeException on refusal (invalid / kernel / missing / imported)
     *
     * @return array{flushed: int, leftovers: list<string>, holders: list<string>}
     */
    public function remove(string $name, bool $force = false): array
    {
        return self::withLock(fn (): array => $this->removeLocked($name, $force));
    }

    /**
     * @throws RuntimeException on refusal (invalid / kernel / missing / imported)
     *
     * @return array{flushed: int, leftovers: list<string>, holders: list<string>}
     */
    private function removeLocked(string $name, bool $force): array
    {
        if (!ModuleCatalog::isValidName($name)) {
            throw new RuntimeException(sprintf("Invalid module name '%s'.", $name));
        }

        if (in_array($name, ModuleCatalog::KERNEL_MODULES, true)) {
            throw new RuntimeException(sprintf("Module '%s' is the kernel itself — it cannot be removed.", $name));
        }

        $copies = $this->catalog->installedCopies($name);

        if ([] === $copies) {
            throw new RuntimeException(sprintf("Module '%s' is not installed.", $name));
        }

        $holders = $this->catalog->importedBy($name);

        if ([] !== $holders && !$force) {
            throw new RuntimeException(sprintf(
                "Cannot remove '%s': still imported by:%s%s\nRemove those first, or pass --force (the only way past a refusal). The slice is untouched.",
                $name,
                PHP_EOL . '  - ',
                implode(PHP_EOL . '  - ', $holders),
            ));
        }

        $this->sweep();

        // The sweep can restore a crashed reinstall backup, so the copies are
        // read again rather than reused. Both shapes can be present at once,
        // and the non-canonical one still answers a namespace the autoloader
        // resolves; deleting only the canonical path would report a removal
        // the tree does not have.
        $copies = $this->catalog->installedCopies($name);
        $trashes = [];

        foreach ($copies as $copy) {
            $trash = self::removeTree($copy);

            if (null !== $trash) {
                $trashes[] = $trash;
            }
        }

        // The remaining module set may differ from the one the marker was
        // written for — let the next request re-derive it. Same for the
        // discovery cache, which fingerprints that module set.
        Bootstrapper::invalidateMigrations();
        DiscoveryCache::clearCache();

        $flushed = $this->flushPageCache();

        $leftovers = [];

        foreach ($trashes as $trash) {
            $leftovers[] = $trash . ' (trash — could not be deleted)';
        }

        $db = AppPaths::instance()->storage('data' . DIRECTORY_SEPARATOR . strtolower($name) . '.db');

        foreach ([$db, $db . '-wal', $db . '-shm', $db . '-journal'] as $file) {
            if (is_file($file)) {
                $leftovers[] = $file . ' (module database — kept)';
            }
        }

        $uploads = AppPaths::instance()->storage('uploads' . DIRECTORY_SEPARATOR . strtolower($name));

        if (is_dir($uploads)) {
            $leftovers[] = $uploads . ' (module uploads — kept)';
        }

        $package = APP_BASE_PATH . '/Frontend/packages/' . strtolower($name);

        if (is_dir($package)) {
            $leftovers[] = $package . ' (frontend package — kept)';
        }

        return ['flushed' => $flushed, 'leftovers' => $leftovers, 'holders' => $force ? $holders : []];
    }

    public function flushPageCache(): int
    {
        // The page cache owns `PageCacheService::DEFAULT_DIR`, but Tooling ships
        // in the kernel-only export while that module does not. The path is
        // base-relative ('storage/cache/pages'), not relative to the storage
        // root: composing it with `AppPaths::storage()` prepends a second
        // `storage/`, which is the defect PageCacheDirectoryTest pins. Keep the
        // same glob shape the service's `flush()` uses.
        $dir = APP_BASE_PATH . '/storage/cache/pages';
        $files = glob($dir . '/*.json');

        if (!is_array($files)) {
            return 0;
        }

        $count = 0;

        foreach ($files as $file) {
            if (is_file($file) && @unlink($file)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Copy a catalogue tree into a staging sibling and move it into place with
     * one rename.
     *
     * The target must be absent: the caller has proven so, and proving it again
     * here keeps a file or a leftover from being silently replaced. The staging
     * name starts with a dot, so `ModuleCatalog::isValidName()` rejects it and
     * no listing reports a copy that is still in progress.
     *
     * @throws RuntimeException when the copy fails or the target already exists
     */
    public static function installTree(string $from, string $target): int
    {
        if (file_exists($target) || is_link($target)) {
            throw new RuntimeException(sprintf(
                "Cannot install '%s': %s already exists.",
                basename($target),
                $target,
            ));
        }

        $staging = dirname($target) . DIRECTORY_SEPARATOR . self::siblingPrefix('install', basename($target))
            . bin2hex(random_bytes(6));

        try {
            $copied = self::copyTree($from, $staging);

            if (!@rename($staging, $target)) {
                throw new RuntimeException(sprintf('Cannot move the staged copy into place: %s', $target));
            }
        } catch (Throwable $e) {
            self::removeQuietly($staging);

            throw new RuntimeException(sprintf(
                "Cannot install '%s': the copy failed and nothing was installed: %s",
                basename($target),
                $e->getMessage(),
            ), 0, $e);
        }

        return $copied;
    }

    /**
     * Rename a tree out of its parent, then delete it.
     *
     * The rename is the visible step: the tree leaves the module set before a
     * single file is deleted, so a visitor never sees a half-removed slice. A
     * failed delete returns the trash path instead of throwing, because the
     * module is already gone and a throw would describe a state that is not
     * true. The next locked operation sweeps stale trash.
     *
     * @return string|null the trash path when the delete failed
     *
     * @throws RuntimeException when the tree cannot be moved aside
     */
    public static function removeTree(string $path): ?string
    {
        $trash = dirname($path) . DIRECTORY_SEPARATOR . self::siblingPrefix('trash', basename($path))
            . bin2hex(random_bytes(6));

        if (!@rename($path, $trash)) {
            throw new RuntimeException(sprintf("Cannot move '%s' out of the tree: %s", $path, $trash));
        }

        try {
            self::deleteTree($trash);

            return null;
        } catch (Throwable $e) {
            error_log(sprintf('[modules] could not delete %s: %s', $trash, $e->getMessage()));

            return $trash;
        }
    }

    /**
     * Copy a directory tree (every file, not just PHP — assets travel too).
     *
     * @throws RuntimeException
     */
    public static function copyTree(string $from, string $to): int
    {
        // The destination root first, and it is not a detail: the iterator
        // below yields the source's CONTENTS in readdir order, so a slice whose
        // root holds a file before any directory hands us that file while `$to`
        // does not exist yet, and `copy()` fails. Measured on Boot 19 in a fresh
        // checkout: `module:add` died with
        // `Cannot copy .../TempHolder/module.json` — the lifecycle fixture, whose
        // slice root holds `module.json` beside `src/`. It is intermittent by
        // construction (the outcome depends on the filesystem's ordering, so the
        // same test passed on the workstation and failed in CI), and no shipped
        // catalogue entry triggers it today: all sixteen hold directories only.
        // The contract is what is fixed here — `copyTree` must not depend on
        // readdir order for a slice that carries a root file.
        if (!is_dir($to) && !@mkdir($to, 0o775, true) && !is_dir($to)) {
            throw new RuntimeException(sprintf('Cannot create directory: %s', $to));
        }

        $source = realpath($from);

        if (false === $source) {
            throw new RuntimeException(sprintf('Cannot read the source tree: %s', $from));
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        $count = 0;
        /** @var list<array{path: string, mode: int}> $directories */
        $directories = [];

        /** @var \SplFileInfo $entry */
        foreach ($iterator as $entry) {
            $target = $to . DIRECTORY_SEPARATOR . $iterator->getSubPathname();

            // A symlink is recreated, never followed. Following a directory
            // link would either duplicate its contents or, because the
            // recursive iterator does not follow links, install an empty
            // directory while silently dropping every file in it.
            if ($entry->isLink()) {
                self::copyLink($entry->getPathname(), $target, $source);
                $count++;

                continue;
            }

            if ($entry->isDir()) {
                if (!is_dir($target) && !@mkdir($target, 0o775, true) && !is_dir($target)) {
                    throw new RuntimeException(sprintf('Cannot create directory: %s', $target));
                }

                $directories[] = ['path' => $target, 'mode' => $entry->getPerms() & 0o777];

                continue;
            }

            if (!@copy($entry->getPathname(), $target)) {
                throw new RuntimeException(sprintf('Cannot copy %s to %s.', $entry->getPathname(), $target));
            }

            // `copy()` writes a new file with the process umask, so an
            // executable bit the slice ships would be lost without this.
            if (!@chmod($target, $entry->getPerms() & 0o777)) {
                throw new RuntimeException(sprintf('Cannot set the mode of %s.', $target));
            }

            $count++;
        }

        // Directory modes are applied after their children: a read-only source
        // directory would otherwise refuse the files copied into it.
        foreach ($directories as $directory) {
            if (!@chmod($directory['path'], $directory['mode'])) {
                throw new RuntimeException(sprintf('Cannot set the mode of %s.', $directory['path']));
            }
        }

        return $count;
    }

    /**
     * Recreate a slice's symlink instead of following it.
     *
     * A slice may link one of its own files (`../assets/x.css`), and that link
     * is part of the tree, so it is recreated with the target it declares. An
     * absolute target would point the installed copy back at the catalogue, and
     * a target outside the slice is not the slice's to copy; both are refused.
     * A dangling link is refused as well, which is the failure the atomic
     * install fixture relies on.
     */
    private static function copyLink(string $path, string $target, string $source): void
    {
        $link = readlink($path);

        if (false === $link) {
            throw new RuntimeException(sprintf('Cannot read the symlink: %s', $path));
        }

        if (str_starts_with($link, '/') || str_starts_with($link, '\\')
            || 1 === preg_match('#^[A-Za-z]:[\\\\/]#', $link)
        ) {
            throw new RuntimeException(sprintf(
                'Cannot copy the absolute symlink %s -> %s: a slice may only link inside itself.',
                $path,
                $link,
            ));
        }

        $resolved = realpath(dirname($path) . DIRECTORY_SEPARATOR . $link);

        if (false === $resolved) {
            throw new RuntimeException(sprintf('Cannot copy the dangling symlink %s -> %s.', $path, $link));
        }

        if ($resolved !== $source && !str_starts_with($resolved, $source . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException(sprintf(
                'Cannot copy the symlink %s -> %s: its target is outside the slice.',
                $path,
                $link,
            ));
        }

        if (!@symlink($link, $target)) {
            throw new RuntimeException(sprintf('Cannot create the symlink %s -> %s.', $target, $link));
        }
    }

    /**
     * Delete a directory tree.
     *
     * @throws RuntimeException
     */
    public static function deleteTree(string $dir): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var \SplFileInfo $entry */
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                if (!@rmdir($entry->getPathname())) {
                    throw new RuntimeException(sprintf('Cannot remove directory: %s', $entry->getPathname()));
                }
            } elseif (!@unlink($entry->getPathname())) {
                throw new RuntimeException(sprintf('Cannot remove file: %s', $entry->getPathname()));
            }
        }

        if (!@rmdir($dir)) {
            throw new RuntimeException(sprintf('Cannot remove directory: %s', $dir));
        }
    }

    private static function lockPath(): string
    {
        return AppPaths::instance()->storage('cache' . DIRECTORY_SEPARATOR . 'module-lifecycle.lock');
    }

    /**
     * The prefix every staging and trash sibling starts with. The leading dot
     * is what `ModuleCatalog::isValidName()` rejects, so the listing filter
     * needs no second rule.
     */
    private static function siblingPrefix(string $kind, string $name): string
    {
        return '.' . $kind . '-' . $name . '-';
    }

    /**
     * Remove a tree best-effort, logging instead of throwing.
     */
    private static function removeQuietly(string $path): void
    {
        if (!is_dir($path) && !is_file($path) && !is_link($path)) {
            return;
        }

        try {
            if (is_dir($path) && !is_link($path)) {
                self::deleteTree($path);

                return;
            }

            @unlink($path);
        } catch (Throwable $e) {
            error_log(sprintf('[modules] could not clean %s: %s', $path, $e->getMessage()));
        }
    }

    /**
     * Remove a slice this install call created, after a later copy failed.
     */
    private function removeInstalledQuietly(string $name): void
    {
        $path = $this->catalog->existingInstalledPath($name);

        if (null === $path) {
            return;
        }

        try {
            $leftover = self::removeTree($path);

            if (null !== $leftover) {
                error_log(sprintf('[modules] rollback could not delete %s', $leftover));
            }
        } catch (Throwable $e) {
            error_log(sprintf('[modules] rollback could not remove the slice of %s: %s', $name, $e->getMessage()));
        }
    }

    /**
     * Delete staging and trash siblings left behind by a crashed process.
     *
     * Both trees are swept. The installed tree carries the installer's own
     * siblings, and the catalogue root carries the same names written by a
     * registry update or rollback (`ModuleRegistry::replaceCatalogue()`). A
     * crashed registry swap leaves them in `modules/`, where the installer
     * never looked, and a second registry swap would then stage beside them.
     *
     * The caller holds the lock, which is the proof that no other lifecycle
     * writer owns them.
     */
    private function sweep(): void
    {
        $roots = [
            $this->catalog->installedRoot(),
            $this->catalog->catalogueRoot(),
        ];

        foreach (ModuleCatalog::catalogueGroups() as $group) {
            $roots[] = $this->catalog->installedRoot() . DIRECTORY_SEPARATOR . $group;
            $roots[] = $this->catalog->catalogueRoot() . DIRECTORY_SEPARATOR . $group;
        }

        foreach ($roots as $root) {
            if (!is_dir($root)) {
                continue;
            }

            foreach (scandir($root) ?: [] as $entry) {
                if (str_starts_with($entry, '.reinstall-')) {
                    self::recoverReinstallBackup($root, $entry);

                    continue;
                }

                if (!str_starts_with($entry, '.install-') && !str_starts_with($entry, '.trash-')) {
                    continue;
                }

                self::removeQuietly($root . DIRECTORY_SEPARATOR . $entry);
            }
        }
    }

    /**
     * Settle a `.reinstall-` backup left by a crashed reinstall.
     *
     * A reinstall renames the installed slice aside before the staged copy is
     * moved in. A crash between those two renames leaves the module absent and
     * its only copy under the backup name. Restoring the backup is the same
     * outcome the failure path promises, so the next locked operation does it
     * instead of sweeping the copy away. When the target exists the swap
     * completed and the backup is an ordinary leftover.
     */
    private static function recoverReinstallBackup(string $root, string $entry): void
    {
        $path = $root . DIRECTORY_SEPARATOR . $entry;

        if (1 !== preg_match('/^\.reinstall-([A-Z][A-Za-z0-9]*)-[0-9a-f]{12}$/', $entry, $match)
            || !ModuleCatalog::isValidName($match[1])
        ) {
            self::removeQuietly($path);

            return;
        }

        $target = $root . DIRECTORY_SEPARATOR . $match[1];

        if (file_exists($target) || is_link($target)) {
            self::removeQuietly($path);

            return;
        }

        if (!@rename($path, $target)) {
            error_log(sprintf('[modules] could not restore the reinstall backup %s', $path));

            return;
        }

        error_log(sprintf('[modules] restored %s from a reinstall backup', $target));
    }
}
