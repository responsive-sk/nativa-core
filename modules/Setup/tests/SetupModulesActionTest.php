<?php

declare(strict_types = 1);

namespace Modules\Setup\Tests;

// The fixture is a trait beside these cases, and a module's tests are loaded
// file by file rather than through the autoloader, so it is required here.
require_once __DIR__ . '/SetupTestTree.php';

use Modules\Setup\Application\Services\SetupModules;
use Modules\Tooling\ModuleCatalog;
use Modules\Tooling\ModuleInstaller;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\PreservesCache;

/**
 * SetupModulesActionTest: the module step as a route.
 *
 * The catalogue is a temporary one, so a tick installs into the fixture tree
 * rather than into this checkout's `src/Modules/`. The guard, the token and the
 * redirect are the same contract the engine and account steps keep, and each
 * case asserts the one it is about.
 */
final class SetupModulesActionTest extends TestCase
{
    use PreservesCache;
    use SetupTestTree;

    protected function setUp(): void
    {
        $this->captureCache();
        $this->setUpTree();
    }

    protected function tearDown(): void
    {
        $this->tearDownTree();
        $this->restoreCache();
    }

    #[Test]
    public function theCatalogueRendersWithCheckboxesAndNoStore(): void
    {
        $response = $this->action()->modules($this->request('GET', '/setup/modules'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeader('Cache-Control'));

        $html = $response->getContent();

        self::assertSame(2, substr_count($html, 'name="modules[]"'), 'only the absent modules are offered.');
        self::assertStringContainsString('name="_token"', $html);
        self::assertStringContainsString('<meta name="robots" content="noindex', $html);
        self::assertStringContainsString('Alpha', $html, 'the installed entry is printed as state.');
        self::assertStringNotContainsString('value="Alpha"', $html, 'an installed entry carries no checkbox.');
        self::assertStringContainsString('installed', $html);
        self::assertStringContainsString('needs Alpha', $html, 'the row names the dependency it brings.');
        self::assertStringContainsString('theme', $html, 'a grouped entry is marked as one.');
    }

    #[Test]
    public function aTreeWithoutACatalogueSaysSoInsteadOfRenderingAnEmptyForm(): void
    {
        $catalog = new ModuleCatalog($this->tmpDir . '/absent/modules', $this->tmpDir . '/absent/src/Modules');
        $modules = new SetupModules($catalog, new ModuleInstaller($catalog), $this->tmpDir);

        $response = $this->action($modules)->modules($this->request('GET', '/setup/modules'));

        self::assertSame(200, $response->getStatusCode());

        $html = $response->getContent();

        self::assertStringContainsString('carries no module catalogue', $html);
        self::assertStringContainsString('--with-catalogue', $html, 'the page names the build that ships one.');
        self::assertStringNotContainsString('name="modules[]"', $html);
        self::assertStringContainsString('/setup?step=account', $html, 'the step onward is still reachable.');
    }

    #[Test]
    public function aTreeThatRunsTheWholeCatalogueSaysThereIsNothingToAdd(): void
    {
        // The state of an installed export: the catalogue it carries is the
        // set it runs, so no tick here could install anything. The action is
        // built first because it writes the catalogue the copy reads.
        $action = $this->action();
        $this->installTheWholeCatalogue();

        $response = $action->modules($this->request('GET', '/setup/modules'));

        self::assertSame(200, $response->getStatusCode());

        $html = $response->getContent();

        self::assertStringContainsString('already installed', $html);
        self::assertStringNotContainsString('name="modules[]"', $html, 'there is nothing to tick.');
        self::assertStringNotContainsString('action="/setup/modules"', $html, 'a form that can only redirect is not drawn.');
        self::assertStringContainsString('/setup?step=account', $html, 'the step onward stays reachable.');
    }

    #[Test]
    public function aTickedModuleInstallsItsClosureAndAnswersTheAccountStep(): void
    {
        $action = $this->action();

        $response = $action->modulesInstall($this->request('POST', '/setup/modules', [
            '_token'  => $this->token,
            'modules' => ['Beta'],
        ]));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/setup?step=account', $response->getHeader('Location'));
        self::assertDirectoryExists($this->tmpDir . '/src/Modules/Beta');
        self::assertDirectoryExists($this->tmpDir . '/src/Modules/Alpha', 'the installed leaf is left alone.');
    }

    #[Test]
    public function aNameTheCatalogueDoesNotCarryIsRefusedWithTheValueNamed(): void
    {
        $response = $this->action()->modulesInstall($this->request('POST', '/setup/modules', [
            '_token'  => $this->token,
            'modules' => ['Nope'],
        ]));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Nope', $response->getContent());
        self::assertStringContainsString('is not a module this catalogue carries', $response->getContent());
        self::assertDirectoryDoesNotExist($this->tmpDir . '/src/Modules/Nope');
    }

    /**
     * The installer's refusal is shown in its own words, and the ticks the
     * operator sent come back: a page that emptied the form would make the
     * operator rebuild a selection the site just refused for one member.
     */
    #[Test]
    public function aRefusedClosureKeepsTheTicksAndTheInstallerMessage(): void
    {
        $response = $this->action($this->catalogueFixtureWithBrokenClosure())->modulesInstall(
            $this->request('POST', '/setup/modules', [
                '_token'  => $this->token,
                'modules' => ['NeedsNope'],
            ]),
        );

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('missing dependencies: Nope', $response->getContent());
        self::assertStringContainsString('value="NeedsNope" checked', $response->getContent());
        self::assertDirectoryDoesNotExist($this->tmpDir . '/src/Modules/NeedsNope');
    }

    #[Test]
    public function theFileTicksOnlyTheNamesTheCatalogueCarriesAndTheTreeLacks(): void
    {
        mkdir($this->tmpDir . '/config', 0o775, true);
        file_put_contents(
            $this->tmpDir . '/config/setup.php',
            "<?php\n\nreturn ['modules' => ['Beta', 'Alpha', 'Nope']];\n",
        );

        $html = $this->action()->modules($this->request('GET', '/setup/modules'))->getContent();

        self::assertStringContainsString('value="Beta" checked', $html, 'a catalogued, absent module is ticked.');
        self::assertStringNotContainsString('value="Alpha" checked', $html, 'an installed module is not offered again.');
        self::assertStringNotContainsString('value="Nope"', $html, 'a name the catalogue does not carry renders no row.');
    }

    #[Test]
    public function aPostWithoutATokenWritesNothing(): void
    {
        $response = $this->action()->modulesInstall($this->request('POST', '/setup/modules', [
            'modules' => ['Beta'],
        ]));

        self::assertSame(403, $response->getStatusCode());
        self::assertDirectoryDoesNotExist($this->tmpDir . '/src/Modules/Beta');
    }

    #[Test]
    public function anInstalledTickChangesNothing(): void
    {
        // The catalogue fixture is built with the action, so it is asked for
        // first and the installed copy is read afterwards.
        $action = $this->action();
        $installed = $this->tmpDir . '/src/Modules/Alpha/src/Alpha.php';
        $before = (string) file_get_contents($installed);

        $response = $action->modulesInstall($this->request('POST', '/setup/modules', [
            '_token'  => $this->token,
            'modules' => ['Alpha'],
        ]));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame(
            $before,
            (string) file_get_contents($installed),
            'a tick on an installed module is a no-op, not an overwrite.',
        );
    }

    #[Test]
    public function anEmptySelectionContinues(): void
    {
        $response = $this->action()->modulesInstall($this->request('POST', '/setup/modules', [
            '_token'  => $this->token,
            'modules' => [],
        ]));

        self::assertSame(303, $response->getStatusCode());
        self::assertDirectoryDoesNotExist($this->tmpDir . '/src/Modules/Beta');
    }

    #[Test]
    public function aClaimedTreeRefusesBothModuleRoutes(): void
    {
        $this->claimTheSite();

        self::assertSame(
            404,
            $this->action()->modules($this->request('GET', '/setup/modules'))->getStatusCode(),
        );
        self::assertSame(
            404,
            $this->action()->modulesInstall($this->request('POST', '/setup/modules', [
                '_token'  => $this->token,
                'modules' => ['Beta'],
            ]))->getStatusCode(),
        );
        self::assertDirectoryDoesNotExist($this->tmpDir . '/src/Modules/Beta');
    }

    #[Test]
    public function theAccountStepLinksToTheModuleStep(): void
    {
        $this->chooseSqlite();

        $response = $this->action()->handle($this->request('GET', '/setup'));

        self::assertStringContainsString(
            'href="/setup/modules"',
            $response->getContent(),
            'the operator has to find the step without guessing its path.',
        );
    }
}
