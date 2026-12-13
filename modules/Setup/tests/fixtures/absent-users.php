<?php

declare(strict_types = 1);

/*
 * The wizard on a tree whose `Users` slice is absent, run in a child process.
 *
 * The guard asks `class_exists()`, and the slice cannot be unloaded from the
 * parent process, so this script owns its autoloader instead: with
 * `SETUP_ALLOW_USERS=1` it loads the slice and is the control, and without it
 * every `Modules\Users\` request falls through to nothing, which is the tree a
 * catalogue entry without an installed copy produces.
 *
 * One JSON object on stdout and an empty tree behind it: an open SQLite file
 * with no `users` table, so the only fact between the two runs is the slice.
 */

// The root is found, not counted: this file is read both from
// `modules/Setup/tests/fixtures` and from an installed copy under
// `src/Modules/Setup/tests/fixtures`, and those are two depths. A fixed
// `dirname(__DIR__, 4)` is right for one of them and lands in `src/` for the
// other, where no class resolves.
$root = dirname(__DIR__, 2);

while (
    !is_file($root . '/src/Modules/Setup/Interfaces/HTTP/Actions/SetupAction.php')
    && '/' !== $root
) {
    $root = dirname($root);
}

if (!defined('APP_BASE_PATH')) {
    define('APP_BASE_PATH', $root);
}

$allowUsers = '1' === getenv('SETUP_ALLOW_USERS');

spl_autoload_register(static function (string $class) use ($root, $allowUsers): void {
    if (!str_starts_with($class, 'Modules\\')) {
        return;
    }

    if (!$allowUsers && str_starts_with($class, 'Modules\\Users\\')) {
        return;
    }

    $path = $root . '/src/Modules/'
        . str_replace('\\', '/', substr($class, strlen('Modules\\')))
        . '.php';

    if (is_file($path)) {
        require_once $path;
    }
});

$tmp = sys_get_temp_dir() . '/nativa-setup-absent-' . bin2hex(random_bytes(6));
mkdir($tmp . '/storage/data', 0o775, true);

$pdo = new PDO('sqlite:' . $tmp . '/storage/data/users.db');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$action = new Modules\Setup\Interfaces\HTTP\Actions\SetupAction(
    state: new Modules\Setup\Application\Services\SetupState(
        new Modules\Database\Infrastructure\Persistence\PdoConnection($pdo, 'users'),
        $tmp,
    ),
    basePath: $tmp,
);

$response = $action->handle(Modules\Core\Infrastructure\Http\Request::create('GET', '/setup'));

echo json_encode([
    'status'      => $response->getStatusCode(),
    'provisioner' => class_exists(Modules\Users\Application\Services\OperatorAccountProvisioner::class),
    'slice'       => is_file($root . '/src/Modules/Users/Application/Services/OperatorAccountProvisioner.php'),
]), PHP_EOL;

@unlink($tmp . '/storage/data/users.db');
@rmdir($tmp . '/storage/data');
@rmdir($tmp);
