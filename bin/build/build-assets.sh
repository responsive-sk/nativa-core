#!/usr/bin/env bash
#
# =============================================================================
# build-assets.sh — build the bundles THIS tree renders, and nothing else.
# =============================================================================
# `make assets` builds the whole workspace. That is right for the source tree,
# which carries every theme and every module package, and wrong for an export:
# one that ships two themes and six modules has no reason to install or build
# the other fourteen packages, and doing it costs minutes per publish.
#
# The set is read from the tree, not from a list here:
#
#   - every theme under `modules/Themes/` builds `Frontend/packages/<lower>`;
#   - every catalogued module whose lowercase name is a package directory builds
#     that package too, which is how a module bundle (`presentations`, `site`)
#     gets built without this script knowing what a module bundle is.
#
# A package that exists but belongs to neither is skipped: `starter`, `basic`,
# `magazine` and `minimal` are theme sources no catalogue entry names, and
# `moonshine` is the admin bundle whose build ships committed.
#
# The bundle check runs at the end, so "the build was green" is not the claim:
# every theme in the tree has a manifest, and every path the manifest names is
# on disk.
#
# Usage:
#   bin/build/build-assets.sh                 # the packages this tree carries
#   bin/build/build-assets.sh --dry-run       # print them, build nothing
#   bin/build/build-assets.sh --all           # the whole workspace, like make assets
#   bin/build/build-assets.sh --root=<dir>    # build another tree (an export)
# =============================================================================

set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
DRY_RUN=false
ALL=false

while [ $# -gt 0 ]; do
    case "$1" in
        --dry-run) DRY_RUN=true ;;
        --all) ALL=true ;;
        --root=*) ROOT="${1#*=}" ;;
        --help|-h)
            sed -n '3,40p' "$0" | sed 's/^# \{0,1\}//'
            exit 0
            ;;
        *) echo "build-assets: unknown argument: $1" >&2; exit 2 ;;
    esac

    shift
done

fail() {
    echo "build-assets: $*" >&2
    exit 1
}

WORKSPACE="$ROOT/Frontend/packages"

if [ ! -d "$WORKSPACE" ]; then
    fail "$ROOT carries no Frontend/packages; this profile ships the bundles instead of building them"
fi

if [ ! -f "$WORKSPACE/package.json" ]; then
    fail "$WORKSPACE/package.json is missing"
fi

[ -d "$ROOT/modules/Themes" ] || fail "$ROOT carries no modules/Themes; there is nothing to build for"

PRESENT=()

if [ "$ALL" = true ]; then
    while IFS= read -r dir; do
        PRESENT+=("$(basename "$dir")")
    done < <(find "$WORKSPACE" -mindepth 1 -maxdepth 1 -type d ! -name node_modules | LC_ALL=C sort)
else
    declare -A WANTED=()

    while IFS= read -r dir; do
        WANTED["$(basename "$dir" | tr '[:upper:]' '[:lower:]')"]=1
    done < <(find "$ROOT/modules/Themes" -mindepth 1 -maxdepth 1 -type d | LC_ALL=C sort)

    if [ -f "$ROOT/modules/catalogue.json" ]; then
        while IFS= read -r name; do
            [ -n "$name" ] || continue
            WANTED["$(printf '%s' "$name" | tr '[:upper:]' '[:lower:]')"]=1
        done < <(php -r '
            $catalogue = json_decode((string) file_get_contents($argv[1]), true);

            if (!is_array($catalogue) || !is_array($catalogue["modules"] ?? null)) {
                fwrite(STDERR, "build-assets: modules/catalogue.json is malformed\n");
                exit(1);
            }

            foreach (array_keys($catalogue["modules"]) as $name) {
                echo $name, "\n";
            }
        ' "$ROOT/modules/catalogue.json")
    fi

    for dir in "$WORKSPACE"/*/; do
        name="$(basename "$dir")"

        [ "$name" = "node_modules" ] && continue
        [ -d "$dir" ] || continue

        if [ -n "${WANTED[$name]:-}" ]; then
            PRESENT+=("$name")
        fi
    done
fi

[ ${#PRESENT[@]} -gt 0 ] || fail "$ROOT carries no package for the themes and modules it renders"

if [ "$DRY_RUN" = true ]; then
    printf '%s\n' "${PRESENT[@]}"
    exit 0
fi

command -v pnpm >/dev/null 2>&1 || fail "pnpm not found; install it to build the theme bundles"

echo "==> Installing the workspace (frozen lockfile)" >&2
( cd "$WORKSPACE" && pnpm install --frozen-lockfile )

FILTERS=()

for name in "${PRESENT[@]}"; do
    FILTERS+=(--filter "./$name")
done

echo "==> Building ${#PRESENT[@]} package(s): ${PRESENT[*]}" >&2
( cd "$WORKSPACE" && pnpm "${FILTERS[@]}" --sequential run build )

bash "$ROOT/bin/build/check-theme-bundles.sh"
