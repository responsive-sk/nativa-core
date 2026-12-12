<?php

declare(strict_types = 1);

namespace Tests\Support;

use Modules\Core\Infrastructure\Env;

/**
 * AppEnvironment pins a variable for a test whose subject is its answer.
 *
 * `Env::get()` reads its cache, then `$_ENV`, then `$_SERVER`, then the
 * process environment, and a local `.env` has already filled the first three.
 * A test that only calls `putenv()` keeps seeing the deployment's value, which
 * is how the same suite can be green on a checkout with a `.env` and red in an
 * export that carries none. Pinning all three layers makes the premise the
 * test's own, and `restore()` in `tearDown()` puts the process back.
 *
 * A test may also clear a variable it must not inherit, such as the operator's
 * `MAIL_FROM`, with `without()`. Both paths share the restore map, so a test
 * that pins and clears in one setUp gets its whole environment back.
 *
 * The guard matters: PHPUnit runs `tearDown()` after a skipped `setUp()`, so a
 * test that never pinned must not clear the environment it inherited.
 */
final class AppEnvironment
{
    /** The APP_ENV value before the test, or null when it was unset. */
    private static ?string $previous = null;

    /** Whether pin() ran, so a skipped setUp restores nothing. */
    private static bool $pinned = false;

    /**
     * Variables changed by set() or without(), and the value each had before.
     *
     * @var array<string, string|null>
     */
    private static array $changed = [];

    public static function pin(string $value = 'production'): void
    {
        if (self::$pinned) {
            return;
        }

        $previous = getenv('APP_ENV');
        self::$previous = false === $previous ? null : $previous;

        Env::reset();
        putenv('APP_ENV=' . $value);
        $_ENV['APP_ENV'] = $value;
        $_SERVER['APP_ENV'] = $value;
        self::$pinned = true;
    }

    /**
     * Give one variable a value in every layer a test can inherit it from.
     */
    public static function set(string $name, string $value): void
    {
        self::remember($name);

        Env::reset();
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    /**
     * Clear one or more variables from every layer a test can inherit them
     * from, so the test sees the code's own default rather than the checkout's.
     */
    public static function without(string ...$names): void
    {
        foreach ($names as $name) {
            self::remember($name);

            Env::reset();
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    public static function restore(): void
    {
        if (!self::$pinned && [] === self::$changed) {
            return;
        }

        Env::reset();

        if (self::$pinned) {
            if (null === self::$previous) {
                putenv('APP_ENV');
                unset($_ENV['APP_ENV'], $_SERVER['APP_ENV']);
            } else {
                putenv('APP_ENV=' . self::$previous);
                $_ENV['APP_ENV'] = self::$previous;
                $_SERVER['APP_ENV'] = self::$previous;
            }

            self::$pinned = false;
        }

        foreach (self::$changed as $name => $value) {
            if (null === $value) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);

                continue;
            }

            putenv($name . '=' . $value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }

        self::$changed = [];
    }

    private static function remember(string $name): void
    {
        if (array_key_exists($name, self::$changed)) {
            return;
        }

        $previous = getenv($name);
        self::$changed[$name] = false === $previous ? null : $previous;
    }
}
