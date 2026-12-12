<?php

declare(strict_types = 1);

/*
 * The router PHP's built-in server runs in front of `public/`.
 *
 * Why it exists: `php -S -t public` answers a missing file from the front
 * controller, but not a missing file inside a directory that DOES exist. A
 * Chrome DevTools workspace once committed
 * `public/.well-known/appspecific/com.chrome.devtools.json`, and the
 * directory that file created made `/.well-known/ard.json` and
 * `/.well-known/ai-catalog.json` come back as the built-in server's own 404
 * while a deployment answered them: nginx's `try_files` and the shipped
 * `.htaccess` both hand a missing file to `index.php`. The file is ignored
 * now and both paths answer without this script, but a checkout is no promise
 * about what a browser has written into `public/.well-known/` since, so the
 * documented start keeps the script.
 *
 * The router does what those two servers do and nothing more: a real file is
 * left to the built-in server, every other path is the application's.
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if (!is_string($path) || '' === $path) {
    $path = '/';
}

$root = dirname(__DIR__, 2) . '/public';
$file = $root . $path;

/*
 * The server may serve a real file, but never a dotfile: `php -S` hands
 * `.htaccess` to anyone who asks, and the rewrite rules and the environment
 * are not a developer's to publish just because the trees share a host. The
 * one hidden segment a browser does fetch is `.well-known`, so it stays.
 */
$hidden = false;

foreach (explode('/', $path) as $segment) {
    if ('' !== $segment && str_starts_with($segment, '.') && '.well-known' !== $segment) {
        $hidden = true;
    }
}

// A `..` segment is not a path to follow, and the root belongs to the app.
if ('/' !== $path && !$hidden && !str_contains($path, '..') && is_file($file)) {
    return false;
}

$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $root . '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';

require $root . '/index.php';
