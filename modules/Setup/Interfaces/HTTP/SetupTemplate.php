<?php

declare(strict_types = 1);

namespace Modules\Setup\Interfaces\HTTP;

use Modules\Core\Interfaces\HTTP\FrontendLayout;
use Modules\Core\Interfaces\HTTP\Middleware\CsrfMiddleware;
use Modules\Database\Infrastructure\Persistence\Driver;

/**
 * SetupTemplate — the two steps, rendered inside the site's own shell.
 *
 * `FrontendLayout` with `noindex: true`, because a wizard is not a page of the
 * site and must never be indexed, and no navigation of its own: the site's
 * header and footer stay, the wizard adds one form.
 *
 * Nothing here echoes a password. A failed submission re-renders the fields it
 * can keep, and the password input is always empty, so the HTML of a refusal
 * cannot be the place a credential leaks.
 */
final class SetupTemplate
{
    /**
     * @param array<string, string> $values what the form should keep
     * @param list<string>          $errors
     */
    public static function engineStep(array $values = [], array $errors = []): string
    {
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $engine = $values['engine'] ?? Driver::Sqlite->value;

        $options = '';

        foreach ([Driver::Sqlite, Driver::Pgsql, Driver::MariaDb] as $driver) {
            $options .= '<option value="' . $e($driver->value) . '"'
                . ($engine === $driver->value ? ' selected' : '') . '>'
                . $e($driver->value) . '</option>';
        }

        return self::page(
            'Set up this site',
            '<p class="setup-lead">Choose where this site keeps its data. '
            . 'SQLite needs nothing; a server needs its connection string.</p>'
            . self::errors($errors)
            . '<form method="post" action="/setup/engine" class="setup-form">'
            . CsrfMiddleware::field()
            . '<div class="setup-field"><label for="engine">Engine</label>'
            . '<select id="engine" name="engine">' . $options . '</select></div>'
            . '<div class="setup-field"><label for="dsn">DSN (server engines only)</label>'
            . '<input type="text" id="dsn" name="dsn" value="' . $e($values['dsn'] ?? '')
            . '" placeholder="host=127.0.0.1;port=5432;dbname=nativa"></div>'
            . '<div class="setup-field"><label for="prefix">Prefix (server engines only)</label>'
            . '<input type="text" id="prefix" name="prefix" value="' . $e($values['prefix'] ?? '')
            . '" placeholder="nativa"></div>'
            . '<button type="submit">Continue</button>'
            . '</form>',
        );
    }

    /**
     * @param array<string, string> $values
     * @param list<string>          $errors
     */
    public static function accountStep(string $engine, array $values = [], array $errors = []): string
    {
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $field = static function (string $name, string $label, string $type, array $values) use ($e): string {
            $value = 'password' === $type ? '' : $e($values[$name] ?? '');

            return '<div class="setup-field"><label for="' . $e($name) . '">' . $e($label) . '</label>'
                . '<input type="' . $e($type) . '" id="' . $e($name) . '" name="' . $e($name) . '"'
                . ' value="' . $value . '"' . ('password' === $type ? ' autocomplete="new-password"' : '') . '></div>';
        };

        return self::page(
            'Claim this site',
            '<p class="setup-lead">The engine is set to <code>' . $e($engine) . '</code>. '
            . 'One account, one identity, and the wizard closes.</p>'
            . self::errors($errors)
            . '<form method="post" action="/setup/account" class="setup-form">'
            . CsrfMiddleware::field()
            . $field('site_name', 'Site name', 'text', $values)
            . $field('site_description', 'Site description', 'text', $values)
            . $field('timezone', 'Timezone', 'text', $values)
            . $field('locale', 'Locale (ll_CC)', 'text', $values)
            . $field('admin_email', 'Admin e-mail', 'email', $values)
            . $field('mail_from', 'Mail from', 'email', $values)
            . $field('name', 'Your name', 'text', $values)
            . $field('email', 'Sign-in e-mail', 'email', $values)
            . $field('password', 'Password', 'password', $values)
            . '<button type="submit">Create the account</button>'
            . '</form>'
            . '<p class="setup-aside"><a href="/setup/modules">Choose modules</a></p>',
        );
    }

    /**
     * The module step: one checkbox per catalogue entry.
     *
     * The list is the catalogue the tree actually carries, so an artifact
     * built without `--with-catalogue` renders the empty state rather than an
     * empty form. That sentence is the honest answer: there is nothing to
     * tick, and the build that ships a catalogue is named where the operator
     * can act on it.
     *
     * A row this tree already runs is printed as state, not offered as a
     * choice: a checkbox for it would be a click the installer skips. When
     * nothing is tickable the page says that instead of drawing a form whose
     * only outcome is a redirect.
     *
     * @param list<array{name: string, installed: bool, dependencies: list<string>, missing: list<string>, theme: bool}> $rows
     * @param list<string>                                                                                                   $selected
     * @param list<string>                                                                                                   $errors
     */
    public static function moduleStep(array $rows = [], array $selected = [], array $errors = [], bool $installable = true): string
    {
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

        if ([] === $rows) {
            return self::page(
                'Choose the modules',
                '<p class="setup-lead">This tree carries no module catalogue: <code>modules/</code> '
                . 'is absent, which is what an artifact built without <code>--with-catalogue</code> '
                . 'ships. Rebuild with that flag to choose modules here.</p>'
                . self::errors($errors)
                . self::moduleAside(),
            );
        }

        if (!$installable) {
            return self::page(
                'Choose the modules',
                '<p class="setup-lead">Every module this catalogue carries is already installed ('
                . count($rows) . ' of ' . count($rows) . '). There is nothing to tick: the catalogue is '
                . 'what this build ships, and a module it does not carry needs a new build.</p>'
                . self::errors($errors)
                . self::moduleAside(),
            );
        }

        $items = '';

        foreach ($rows as $row) {
            $notes = [$row['installed'] ? 'installed' : 'not installed'];

            if ($row['theme']) {
                $notes[] = 'theme';
            }

            if ([] !== $row['dependencies']) {
                $notes[] = 'needs ' . implode(', ', $row['dependencies']);
            }

            if ([] !== $row['missing']) {
                $notes[] = 'would install ' . implode(', ', $row['missing']);
            }

            $state = '<strong>' . $e($row['name']) . '</strong>'
                . ' <span class="setup-module__note">' . $e(implode(' / ', $notes)) . '</span>';

            // An installed row is state, not a choice: a checkbox for it is a
            // click the installer would skip. An absent row keeps its box
            // even when its closure is incomplete, because the refusal names
            // the missing dependency and the operator's ticks come back.
            if ($row['installed']) {
                $items .= '<li class="setup-module">' . $state . '</li>';

                continue;
            }

            $items .= '<li class="setup-module"><label>'
                . '<input type="checkbox" name="modules[]" value="' . $e($row['name']) . '"'
                . (in_array($row['name'], $selected, true) ? ' checked' : '') . '>'
                . ' ' . $state . '</label></li>';
        }

        return self::page(
            'Choose the modules',
            '<p class="setup-lead">Tick what this site should run. A module brings its '
            . 'dependencies with it, and a theme is installed, not selected.</p>'
            . self::errors($errors)
            . '<form method="post" action="/setup/modules" class="setup-form">'
            . CsrfMiddleware::field()
            . '<ul class="setup-modules">' . $items . '</ul>'
            . '<button type="submit">Install the ticked modules</button>'
            . '</form>'
            . self::moduleAside(),
        );
    }

    private static function moduleAside(): string
    {
        return '<p class="setup-aside"><a href="/setup?step=account">Continue to the account step</a></p>';
    }

    public static function notFound(): string
    {
        return self::page('Not found', '<p>This page is not available.</p>');
    }

    /**
     * @param list<string> $errors
     */
    private static function errors(array $errors): string
    {
        if ([] === $errors) {
            return '';
        }

        $html = '<ul class="setup-errors">';

        foreach ($errors as $error) {
            $html .= '<li>' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</li>';
        }

        return $html . '</ul>';
    }

    private static function page(string $title, string $content): string
    {
        return FrontendLayout::render(
            $title,
            '<main class="setup"><h1>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>'
            . $content . '</main>',
            description: 'First-run setup.',
            currentPath: '/setup',
            noindex: true,
        );
    }
}
