<?php

declare(strict_types = 1);

namespace Modules\Setup\Application\Services;

use Modules\Tooling\ModuleCatalog;
use Modules\Tooling\ModuleInstaller;
use Modules\Tooling\ModuleManifest;
use Throwable;

/**
 * SetupModules: the module step of the first-run wizard.
 *
 * The wizard is a third front end over one lifecycle, not a fourth one: this
 * class reads `ModuleCatalog`, writes through `ModuleInstaller::installAll()`,
 * and copies nothing itself. Everything it renders is a question the catalogue
 * and the installed tree already answer.
 *
 * ## Why the catalogue and not `modules/catalogue.json`
 *
 * The JSON index is generated from the same scan the manifest performs, and it
 * is absent exactly when the catalogue is (a `build-dist.sh` artifact built
 * without `--with-catalogue` ships `src/Modules` only). Reading the manifest is
 * therefore both the row and the closure the installer will resolve, so a tick
 * and a refusal cannot disagree about what a module needs.
 *
 * ## Why the proposal is not a list of its own
 *
 * `config/setup.php` owns the default set, the way `config/deploy.php` owns the
 * identity. It proposes and never authorises: a name the catalogue does not
 * carry renders no row and installs nothing, and an installed name is not
 * offered again.
 */
final readonly class SetupModules
{
    public function __construct(
        private ModuleCatalog $catalog,
        private ModuleInstaller $installer,
        private string $basePath,
    ) {
    }

    public static function fromAppPaths(string $basePath): self
    {
        $catalog = ModuleCatalog::fromAppPaths();

        return new self($catalog, new ModuleInstaller($catalog), $basePath);
    }

    /**
     * One row per catalogued module, in the catalogue's own order.
     *
     * `missing` is the closure the installer would copy, so the operator sees
     * a dependency before the click rather than in a refusal afterwards. A
     * dependency that is not catalogued appears there too: that row is the one
     * a click cannot satisfy, and hiding it would turn the refusal into a
     * surprise.
     *
     * @return list<array{name: string, installed: bool, dependencies: list<string>, missing: list<string>, theme: bool}>
     */
    public function rows(): array
    {
        $rows = [];

        foreach ($this->catalog->catalogued() as $name) {
            $rows[] = $this->row($this->catalog->manifest($name));
        }

        return $rows;
    }

    /**
     * The names `config/setup.php` proposes, filtered to what may be ticked.
     *
     * The filter is the file's contract rather than a convenience: it may name
     * a module this deployment already installed or one this catalogue no
     * longer carries, and either name would render a tick the operator cannot
     * act on.
     *
     * @return list<string>
     */
    public function preselected(): array
    {
        $selected = [];

        foreach ($this->configured() as $name) {
            if (!is_string($name) || !ModuleCatalog::isValidName($name)) {
                continue;
            }

            if (!$this->catalog->isCatalogued($name) || $this->catalog->isInstalled($name)) {
                continue;
            }

            if (!in_array($name, $selected, true)) {
                $selected[] = $name;
            }
        }

        return $selected;
    }

    /**
     * Whether any row can be ticked at all.
     *
     * An installed row is not a choice and a row whose closure the catalogue
     * cannot satisfy is a refusal, so neither is tickable. When this answers
     * false the page has no form to draw: a checkbox that copies nothing is a
     * promise the step cannot keep.
     *
     * @param list<array{name: string, installed: bool, dependencies: list<string>, missing: list<string>, theme: bool}> $rows
     */
    public function installable(array $rows): bool
    {
        foreach ($rows as $row) {
            if (!$row['installed']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Install the selection and its closure.
     *
     * @param list<string> $names
     *
     * @throws \RuntimeException the installer's refusal, unchanged
     *
     * @return array{copied: int, flushed: int, installed: list<string>}
     */
    public function install(array $names): array
    {
        return $this->installer->installAll($names);
    }

    /**
     * @return array{name: string, installed: bool, dependencies: list<string>, missing: list<string>, theme: bool}
     */
    private function row(ModuleManifest $manifest): array
    {
        return [
            'name'         => $manifest->name,
            'installed'    => $this->catalog->isInstalled($manifest->name),
            'dependencies' => $manifest->dependencies,
            'missing'      => $this->catalog->missingDependencies($manifest),
            // A theme is a catalogue entry filed under a group. Comparing the
            // entry's path with the flat one asks the catalogue's shape, so the
            // group name stays `ModuleCatalog::catalogueGroups()`'s to own.
            'theme' => $this->catalog->cataloguePath($manifest->name)
                !== $this->catalog->catalogueRoot() . DIRECTORY_SEPARATOR . $manifest->name,
        ];
    }

    /**
     * The `modules` list from `config/setup.php`, read the way the deployment
     * profile is read: `require`, one key, and silence when the file is absent,
     * unreadable or shaped differently.
     *
     * @return array<array-key, mixed>
     */
    private function configured(): array
    {
        $file = rtrim($this->basePath, '/') . '/config/setup.php';

        if (!is_file($file) || !is_readable($file)) {
            return [];
        }

        try {
            $config = require $file;
        } catch (Throwable) {
            // A file this process cannot read proposes nothing; the wizard
            // still renders its catalogue with no ticks.
            return [];
        }

        if (!is_array($config)) {
            return [];
        }

        $modules = $config['modules'] ?? [];

        return is_array($modules) ? $modules : [];
    }
}
