<?php

declare(strict_types = 1);

namespace Modules\Setup\Tests;

// The fixture is a trait beside these cases, and a module's tests are loaded
// file by file rather than through the autoloader, so it is required here.
require_once __DIR__ . '/SetupTestTree.php';

use Modules\Database\Infrastructure\Persistence\Driver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SetupCloseTest — a successful run closes the tree, and the lock says so.
 *
 * The lock is asserted key by key, not by "the file exists": it records when
 * the tree was claimed and which engine answered, and an address, a password
 * or a hash in it would be a credential outliving the form that asked for it.
 */
final class SetupCloseTest extends TestCase
{
    use SetupTestTree;

    protected function setUp(): void
    {
        $this->setUpTree();
    }

    protected function tearDown(): void
    {
        $this->tearDownTree();
    }

    #[Test]
    public function aSuccessfulRunClosesTheWizard(): void
    {
        $this->chooseSqlite();

        $response = $this->action()->account($this->request('POST', '/setup/account', $this->accountBody()));

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/login', $response->getHeader('Location'));
        self::assertSame(1, $this->userCount());

        self::assertFileExists($this->lockPath());
        $lock = json_decode((string) file_get_contents($this->lockPath()), true);

        self::assertIsArray($lock);
        self::assertSame(['created_at', 'engine'], array_keys($lock));
        self::assertSame(Driver::Sqlite->value, $lock['engine']);
        self::assertIsString($lock['created_at']);

        self::assertSame(
            404,
            $this->action()->handle($this->request('GET', '/setup'))->getStatusCode(),
            'a claimed tree never advertises the wizard again.',
        );
    }

    /**
     * The five paths, once the account exists.
     *
     * Each POST carries the session's own token, so the 404 is the guard's
     * answer and not `CsrfMiddleware`'s 403: a closed wizard refuses the route,
     * it does not refuse the credential. The lock is then deleted and the two
     * GETs still answer 404, because the account is the real guard and the lock
     * is only the second one.
     */
    #[Test]
    public function everyWizardRouteIsNotFoundOnceTheAccountExists(): void
    {
        $this->chooseSqlite();
        $action = $this->action();

        $created = $action->account($this->request('POST', '/setup/account', $this->accountBody()));

        self::assertSame(303, $created->getStatusCode());

        $responses = [
            'GET /setup'          => $action->handle($this->request('GET', '/setup')),
            'GET /setup/modules'  => $action->modules($this->request('GET', '/setup/modules')),
            'POST /setup/engine'  => $action->engine($this->request('POST', '/setup/engine', $this->engineBody())),
            'POST /setup/modules' => $action->modulesInstall($this->request('POST', '/setup/modules', [
                '_token'  => $this->token,
                'modules' => ['Beta'],
            ])),
            'POST /setup/account' => $action->account($this->request('POST', '/setup/account', $this->accountBody([
                'email' => 'second@example.test',
            ]))),
        ];

        foreach ($responses as $route => $response) {
            self::assertSame(404, $response->getStatusCode(), $route . ' answers 404 on a claimed tree.');
            self::assertStringContainsString(
                'This page is not available',
                $response->getContent(),
                $route . ' answers the wizard\'s own not-found page.',
            );
        }

        self::assertSame(1, $this->userCount(), 'a refused account POST created nothing.');
        self::assertDirectoryDoesNotExist(
            $this->tmpDir . '/src/Modules/Beta',
            'a refused module POST copied nothing.',
        );

        unlink($this->lockPath());

        self::assertSame(
            404,
            $action->handle($this->request('GET', '/setup'))->getStatusCode(),
            'deleting the lock does not reopen a tree that has an account.',
        );
        self::assertSame(
            404,
            $action->modules($this->request('GET', '/setup/modules'))->getStatusCode(),
            'the module step depends on the same guard as the engine and account steps.',
        );
    }
}
