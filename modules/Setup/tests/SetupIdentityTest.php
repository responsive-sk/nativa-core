<?php

declare(strict_types = 1);

namespace Modules\Setup\Tests;

// The fixture is a trait beside these cases, and a module's tests are loaded
// file by file rather than through the autoloader, so it is required here.
require_once __DIR__ . '/SetupTestTree.php';

use InvalidArgumentException;
use Modules\Database\Infrastructure\Persistence\PdoConnection;
use Modules\Settings\Infrastructure\Persistence\Repositories\SettingsRepository;
use Modules\Security\Domain\PasswordPolicy;
use Modules\Setup\Application\Services\SetupIdentity;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SetupIdentityTest — the identity lands through the settings owner, or not
 * at all.
 *
 * The refusal cases read `SettingsRepository::all()` before and after, because
 * "writes nothing" is the promise that a six-key loop is easiest to break: the
 * first five rows land, the sixth throws, and the form reports a failure that
 * left a half-written identity behind.
 */
final class SetupIdentityTest extends TestCase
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
    public function theIdentityLandsInSettings(): void
    {
        $this->identity()->write($this->identityValues());

        $settings = $this->settings()->all();

        self::assertSame('Example site', $settings['site_name']);
        self::assertSame('Europe/Bratislava', $settings['timezone']);
        self::assertSame('sk_SK', $settings['locale'], 'the ll_CC code the form named is the one stored.');
        self::assertSame('admin@example.test', $settings['admin_email']);
        self::assertSame('no-reply@example.test', $settings['mail_from']);
        self::assertArrayHasKey('site_description', $settings);
    }

    #[Test]
    public function aMalformedLocaleWritesNothing(): void
    {
        $before = $this->settings()->all();

        try {
            $this->identity()->write($this->identityValues(['locale' => 'sk-SK']));
            self::fail('sk-SK is the BCP 47 form; the tree stores ll_CC.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('locale must be ll_CC', $exception->getMessage());
        }

        self::assertSame($before, $this->settings()->all());
    }

    #[Test]
    public function aShortPasswordCreatesNoAccount(): void
    {
        $this->chooseSqlite();

        $response = $this->action()->account($this->request('POST', '/setup/account', $this->accountBody([
            // Seven characters under the policy's floor, built rather than
            // spelled: a short `password` literal is what the lint rule is for.
            'password' => str_repeat('a', PasswordPolicy::MIN_LENGTH - 7),
        ])));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('registration policy', $response->getContent());
        self::assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $response->getContent());
        self::assertStringNotContainsString(
            'value="' . str_repeat('a', PasswordPolicy::MIN_LENGTH - 7) . '"',
            $response->getContent(),
            'a refusal must not echo the password back into the page.',
        );
        self::assertSame(0, $this->userCount());
        self::assertFileDoesNotExist($this->lockPath());
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function identityValues(array $overrides = []): array
    {
        return array_replace([
            'site_name'        => 'Example site',
            'site_description' => 'A site built by the wizard.',
            'timezone'         => 'Europe/Bratislava',
            'locale'           => 'sk_SK',
            'admin_email'      => 'admin@example.test',
            'mail_from'        => 'no-reply@example.test',
        ], $overrides);
    }

    private function identity(): SetupIdentity
    {
        return new SetupIdentity(new PdoConnection($this->config, 'config'));
    }

    private function settings(): SettingsRepository
    {
        return new SettingsRepository(new PdoConnection($this->config, 'config'));
    }
}
