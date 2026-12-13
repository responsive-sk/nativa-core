<?php

declare(strict_types = 1);

namespace Modules\Setup\Interfaces\HTTP\Actions;

use Closure;
use InvalidArgumentException;
use Modules\Core\Infrastructure\Http\Request;
use Modules\Core\Infrastructure\Http\Response;
use Modules\Core\Interfaces\CLI\CliOutput;
use Modules\Core\Interfaces\CLI\Support\DatabaseMigrator;
use Modules\Core\Interfaces\HTTP\Attributes\Route;
use Modules\Core\Interfaces\HTTP\Middleware\CsrfMiddleware;
use Modules\Database\Infrastructure\Persistence\DatabaseConnectionManager;
use Modules\Database\Infrastructure\Persistence\Driver;
use Modules\Security\Domain\PasswordPolicy;
use Modules\Setup\Application\Services\SetupDefaults;
use Modules\Setup\Application\Services\SetupEngine;
use Modules\Setup\Application\Services\SetupIdentity;
use Modules\Setup\Application\Services\SetupModules;
use Modules\Setup\Application\Services\SetupState;
use Modules\Setup\Interfaces\HTTP\SetupTemplate;
use Modules\Tooling\ModuleCatalog;
use Modules\Users\Application\Services\OperatorAccountProvisioner;
use RuntimeException;

/**
 * SetupAction — the panel's first-run wizard, the one public surface that
 * creates the account every `/mark` page needs.
 *
 * The five routes are class attributes, not method attributes: the router
 * reads the class, and a method attribute compiles and then answers 404.
 *
 * ## The step is carried by the session
 *
 * SQLite writes no `database.json`, so a step read from the file's presence
 * would send an operator who chose SQLite back to the engine form forever.
 * `POST /setup/engine` stores the engine in the session and answers 303 to
 * `/setup?step=account`; the next request is answered by code that already
 * loaded the chosen engine through `DatabaseConfigFile::load()`.
 *
 * ## Why every answer is no-store
 *
 * These pages print a CSRF token and one of them asks for a password. A cached
 * copy would either leak a token to the next visitor or hand their submission a
 * credential that was never theirs, so the header states the rule even where
 * `PageCacheMiddleware` would already refuse to store the body.
 *
 * ## Why the token is checked twice
 *
 * `CsrfMiddleware` refuses a state-changing request with no token before this
 * class runs. The check here is for the caller that reaches the action without
 * the middleware (a test, an internal dispatch), and it is `verify()` on the
 * same session token, not a second mechanism.
 */
#[Route(path: '/setup', method: 'GET', name: 'setup.index')]
#[Route(path: '/setup/engine', method: 'POST', name: 'setup.engine', handlerMethod: 'engine')]
#[Route(path: '/setup/modules', method: 'GET', name: 'setup.modules', handlerMethod: 'modules')]
#[Route(path: '/setup/modules', method: 'POST', name: 'setup.modules.install', handlerMethod: 'modulesInstall')]
#[Route(path: '/setup/account', method: 'POST', name: 'setup.account', handlerMethod: 'account')]
final class SetupAction
{
    private const string SESSION_ENGINE = 'setup_engine';

    public function __construct(
        private ?SetupState $state = null,
        private ?SetupEngine $engine = null,
        private ?SetupIdentity $identity = null,
        private ?SetupDefaults $defaults = null,
        private ?SetupModules $modules = null,
        private ?OperatorAccountProvisioner $provisioner = null,
        private ?Closure $migrate = null,
        private ?string $basePath = null,
    ) {
    }

    public function handle(Request $request): Response
    {
        $state = $this->state();

        if (!$this->available($state)) {
            return $this->notFound();
        }

        $chosen = $this->chosenEngine();

        if (null === $chosen) {
            return $this->page(SetupTemplate::engineStep());
        }

        // The fields are proposed, not required to be typed: the identity a
        // build of this tree starts with is already written down, and asking
        // an operator to retype it is how a typo becomes the site's name.
        return $this->page(SetupTemplate::accountStep($chosen, $this->defaults()->identity()));
    }

    /**
     * The module step. Reachable on its own path, never through `?step=`:
     * one page has one address, and `handle()` keeps answering the two steps
     * that existed before this one.
     *
     * A tree without a catalogue answers 200 with the empty state rather than
     * 404, because the step is a page and the absence of rows is its content.
     */
    public function modules(Request $request): Response
    {
        $state = $this->state();

        if (!$this->available($state)) {
            return $this->notFound();
        }

        $modules = $this->moduleService();
        $rows = $modules->rows();

        return $this->page(SetupTemplate::moduleStep(
            $rows,
            $modules->preselected(),
            [],
            $modules->installable($rows),
        ));
    }

    /**
     * Install the ticked set and answer the account step.
     *
     * The names are refused here, before the installer is asked, because a
     * value that is not a catalogued module name is a request this route will
     * not translate into a lifecycle operation. Everything the installer
     * refuses afterwards (a cycle, an uncatalogued dependency) is shown in its
     * own words: a second wording for the same refusal is the copy this tree
     * counts as a defect.
     */
    public function modulesInstall(Request $request): Response
    {
        $state = $this->state();

        if (!$this->available($state)) {
            return $this->notFound();
        }

        if (!$this->tokenValid($request)) {
            return $this->refusedToken();
        }

        $modules = $this->moduleService();
        $rows = $modules->rows();
        $installable = $modules->installable($rows);

        $catalogued = array_map(static fn (array $row): string => $row['name'], $rows);
        $raw = $request->body('modules');

        if (null !== $raw && !is_array($raw)) {
            return $this->page(
                SetupTemplate::moduleStep($rows, [], ['the module selection is not a list of names.'], $installable),
                422,
            );
        }

        $requested = [];
        $refused = [];

        foreach (is_array($raw) ? $raw : [] as $value) {
            $name = is_string($value) ? trim($value) : '';

            if ('' === $name || !ModuleCatalog::isValidName($name) || !in_array($name, $catalogued, true)) {
                $refused[] = '' === $name ? '(an empty value)' : $name;

                continue;
            }

            $requested[] = $name;
        }

        if ([] !== $refused) {
            return $this->page(SetupTemplate::moduleStep($rows, $requested, [sprintf(
                '%s is not a module this catalogue carries; nothing was installed.',
                implode(', ', array_map(static fn (string $name): string => '"' . $name . '"', $refused)),
            )], $installable), 422);
        }

        try {
            $modules->install($requested);
        } catch (RuntimeException $exception) {
            return $this->page(SetupTemplate::moduleStep($rows, $requested, [$exception->getMessage()], $installable), 422);
        }

        return $this->redirect('/setup?step=account');
    }

    public function engine(Request $request): Response
    {
        $state = $this->state();

        if (!$this->available($state)) {
            return $this->notFound();
        }

        if (!$this->tokenValid($request)) {
            return $this->refusedToken();
        }

        $values = [
            'engine' => $request->bodyString('engine'),
            'dsn'    => $request->bodyString('dsn'),
            'prefix' => $request->bodyString('prefix'),
        ];

        $engine = $this->engineService();

        try {
            $choice = $engine->choose($values['engine'], $values['dsn'], $values['prefix']);
            $engine->apply($choice);
        } catch (InvalidArgumentException $exception) {
            return $this->page(SetupTemplate::engineStep($values, [$exception->getMessage()]), 422);
        }

        $_SESSION[self::SESSION_ENGINE] = $choice->driver->value;

        return $this->redirect('/setup?step=account');
    }

    public function account(Request $request): Response
    {
        $state = $this->state();

        if (!$this->available($state)) {
            return $this->notFound();
        }

        if (!$this->tokenValid($request)) {
            return $this->refusedToken();
        }

        $chosen = $this->chosenEngine();

        if (null === $chosen) {
            return $this->redirect('/setup');
        }

        $identity = [
            'site_name'        => $request->bodyString('site_name'),
            'site_description' => $request->bodyString('site_description'),
            'timezone'         => $request->bodyString('timezone'),
            'locale'           => $request->bodyString('locale'),
            'admin_email'      => $request->bodyString('admin_email'),
            'mail_from'        => $request->bodyString('mail_from'),
        ];

        $name = trim($request->bodyString('name'));
        $email = strtolower(trim($request->bodyString('email')));
        $password = $request->bodyString('password');

        $values = [...$identity, 'name' => $name, 'email' => $email];

        if ('' === $password) {
            return $this->page(SetupTemplate::accountStep($chosen, $values, ['the password must not be empty.']), 422);
        }

        if (\strlen($password) < PasswordPolicy::MIN_LENGTH) {
            return $this->page(SetupTemplate::accountStep($chosen, $values, [sprintf(
                'the password is %d characters; the registration policy requires %d.',
                \strlen($password),
                PasswordPolicy::MIN_LENGTH,
            )]), 422);
        }

        if (false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->page(SetupTemplate::accountStep($chosen, $values, ['the sign-in e-mail is not an address.']), 422);
        }

        $identityWriter = $this->identity();

        // The schema first: a tree that never answered a request has no
        // `settings` or `users` table yet, and an INSERT into a missing table
        // is the failure the wizard would then report as a broken form.
        // Migrating after validation keeps a malformed field from leaving a
        // schema behind a form that was never accepted.
        try {
            $identityWriter->validated($identity);
        } catch (InvalidArgumentException $exception) {
            return $this->page(SetupTemplate::accountStep($chosen, $values, [$exception->getMessage()]), 422);
        }

        $this->migrate()();
        $identityWriter->write($identity);

        $this->provisioner()->provision(
            $email,
            $password,
            '' === $name ? 'Admin' : $name,
        );

        $state->close($chosen);

        return $this->redirect('/login');
    }

    private function state(): SetupState
    {
        return $this->state ??= new SetupState(
            DatabaseConnectionManager::instance()->connect('users'),
            $this->basePath(),
        );
    }

    private function engineService(): SetupEngine
    {
        return $this->engine ??= new SetupEngine($this->basePath());
    }

    private function identity(): SetupIdentity
    {
        return $this->identity ??= new SetupIdentity(
            DatabaseConnectionManager::instance()->connect('config'),
        );
    }

    private function defaults(): SetupDefaults
    {
        return $this->defaults ??= new SetupDefaults(
            DatabaseConnectionManager::instance()->connect('config'),
            $this->basePath(),
        );
    }

    private function moduleService(): SetupModules
    {
        return $this->modules ??= SetupModules::fromAppPaths($this->basePath());
    }

    private function provisioner(): OperatorAccountProvisioner
    {
        return $this->provisioner ??= new OperatorAccountProvisioner(
            DatabaseConnectionManager::instance()->connect('users'),
        );
    }

    /**
     * @return Closure(): void
     */
    private function migrate(): Closure
    {
        return $this->migrate ??= static function (): void {
            $output = new class () implements CliOutput {
                public function writeln(string $message): void
                {
                }
            };

            (new DatabaseMigrator())->run($output);
        };
    }

    private function basePath(): string
    {
        return $this->basePath ?? APP_BASE_PATH;
    }

    /**
     * Whether the wizard may answer at all on this tree: the guard is open,
     * and the module that owns the account actually exists. A catalogue entry
     * without the installed slice has no provisioner, and a wizard that cannot
     * create an account must answer 404 rather than 500.
     */
    private function available(SetupState $state): bool
    {
        return class_exists(OperatorAccountProvisioner::class) && $state->isOpen();
    }

    private function chosenEngine(): ?string
    {
        $chosen = $_SESSION[self::SESSION_ENGINE] ?? null;

        if (!is_string($chosen)) {
            return null;
        }

        try {
            return Driver::fromName($chosen)->value;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function tokenValid(Request $request): bool
    {
        $token = $request->body('_token');

        return is_string($token) && CsrfMiddleware::verify($token);
    }

    private function page(string $html, int $status = 200): Response
    {
        $response = Response::html($html, $status);
        $response->setHeader('Cache-Control', 'no-store');

        return $response;
    }

    private function notFound(): Response
    {
        return $this->page(SetupTemplate::notFound(), 404);
    }

    private function refusedToken(): Response
    {
        return $this->page(SetupTemplate::notFound(), 403);
    }

    private function redirect(string $path): Response
    {
        $response = Response::redirect($path, 303);
        $response->setHeader('Cache-Control', 'no-store');

        return $response;
    }
}
