#!/usr/bin/env bash
#
# =============================================================================
# theme-gates-no-build.sh: the theme gates against a tree with no bundle
# =============================================================================
# A theme serves two stylesheets: the Vite bundle when a manifest resolves, and
# its authored `criticalCss()` files when none does. Which one a gate measured
# depended on whether somebody had run `make assets` in that tree, and in CI it
# depended on which job the gate ran in. Measured 2026-12-09:
#
#   - `griffe`, `mono`, `moonshine` and `nativa` ship their bundle COMMITTED
#     (the frozen manifests), so a "build-free" checkout still had a build for
#     those four;
#   - `mono`'s authored fallback never declared the shell offset the hero band
#     cancels, and the gate stayed green because that committed bundle answered;
#   - `erik`'s fallback had the same gap and no bundle is committed for it, so
#     the failure appeared only where nobody had run `make assets`.
#
# This script removes the ambiguity instead of documenting it: it moves
# `public/dist` aside, runs `tests/Theme`, and fails if a test that does not
# need a bundle skipped. The classes listed below are the five that DO read a
# build; every other class in `tests/Theme/` must run and pass here.
#
# The allow-list is by CLASS, and that is the limitation rather than a claim of
# coverage: a new test inside one of the five that skips for a wrong reason is
# not caught here. It is caught on the other side, because the `modules` CI job
# runs the same suite with every bundle built and allows no skip at all, so a
# class is only excused while it also runs for real there.
#
# `public/dist` holds the four frozen bundles, so the move touches tracked
# files. The trap restores the directory on every exit, including the failure
# paths, and a leftover from an interrupted run aborts instead of overwriting.
#
# Usage: bin/build/theme-gates-no-build.sh   (from anywhere; it finds the root)
# =============================================================================

set -euo pipefail

cd "$(dirname "$0")/../.."

DIST=public/dist
ASIDE=public/dist.no-build-gate
LOG="$(mktemp)"
ASSERTION="$(mktemp)"
MOVED=0

# Only a move this run made is undone. Without the flag, the leftover check
# below would exit through this trap and put the stale directory back over a
# `public/dist` this script never touched.
restore() {
    local rc=$?

    if [ "$MOVED" = 1 ] && [ -d "$ASIDE" ]; then
        rm -rf "$DIST"
        mv "$ASIDE" "$DIST"
    fi

    rm -f "$LOG" "$ASSERTION"
    exit "$rc"
}
trap restore EXIT INT TERM

fail() {
    echo "theme-gates-no-build: $*" >&2
    exit 1
}

[ ! -e "$ASIDE" ] || fail "$ASIDE exists: a previous run was interrupted. Move it back to $DIST first."

[ -x vendor/bin/phpunit ] || fail 'vendor/bin/phpunit is missing: run `composer install` (dev tooling; the runtime has no packages).'

# The whole directory, not the theme subdirectories one at a time: the frozen
# bundles are committed, and leaving them visible is exactly how a gate reads a
# build it did not measure.
if [ -d "$DIST" ]; then
    mv "$DIST" "$ASIDE"
    MOVED=1
    echo "theme-gates-no-build: moved $DIST aside, so no gate can read a build."
else
    echo "theme-gates-no-build: no $DIST in this tree, already build-free."
fi

status=0
vendor/bin/phpunit tests/Theme --no-coverage --log-junit "$LOG" || status=$?

cat > "$ASSERTION" <<'PHP'
<?php

$log = $argv[1] ?? '';
// JUnit separates a class name with dots, not namespace separators.
$allowed = [
    'Tests.Theme.CompiledCriticalChunksTest',
    'Tests.Theme.DeferredScriptFormatTest',
    'Tests.Theme.FrameworkThemeWiringTest',
    'Tests.Theme.PageAssetBudgetTest',
    'Tests.Theme.ThemeBundleDiscoveryTest',
];

$xml = simplexml_load_file($log);

if (false === $xml) {
    fwrite(STDERR, "theme-gates-no-build: cannot read the JUnit log at {$log}\n");
    exit(1);
}

$cases = 0;
$ran = [];
$skipped = [];

foreach ($xml->xpath('//testcase') as $case) {
    ++$cases;
    $class = (string) $case['classname'];
    $ran[$class] = true;

    if (isset($case->skipped)) {
        $skipped[] = $class . '::' . (string) $case['name'];
    }
}

$expected = [];

foreach (glob('tests/Theme/*Test.php') ?: [] as $path) {
    $expected['Tests.Theme.' . basename($path, '.php')] = true;
}

$failed = false;

foreach (array_keys($expected) as $class) {
    if (!isset($ran[$class])) {
        fwrite(STDERR, "::error::{$class} never ran: a theme gate that is not in this run is not a gate\n");
        $failed = true;
    }
}

foreach ($skipped as $case) {
    if (!in_array(strstr($case, '::', true), $allowed, true)) {
        fwrite(STDERR, "::error::{$case} skipped in a tree with no bundle, and its class is not one that needs a build\n");
        $failed = true;
    }
}

printf(
    "theme-gates-no-build: %d tests, %d skipped, %d theme test classes\n",
    $cases,
    count($skipped),
    count($expected),
);

foreach ($skipped as $case) {
    echo "  needs a bundle: {$case}\n";
}

exit($failed ? 1 : 0);
PHP

php "$ASSERTION" "$LOG" || status=1

exit "$status"
