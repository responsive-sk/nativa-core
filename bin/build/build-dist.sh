#!/bin/bash
#
# =============================================================================
# build-dist.sh — a deployable tree in dist/, with no vendor/ at all.
# =============================================================================
# Same job as upstream's `bin/build/build-dist.sh` (an artifact you can upload,
# not a git checkout you have to prune on the server), with three differences
# that are the kernel's, not a style choice:
#
#   1. `bin/nativa` is the BUILD's tool, not the artifact's. Upstream deletes its
#      console from the dist because the console extends symfony/console, a dev
#      dependency; here it is plain PHP, runs `migrate`, the seed import and
#      `settings:profile` inside the dist, and then leaves it. `--with-catalogue`
#      keeps it, because that flag promises `module:add` on the target.
#   2. The frontend is NOT rebuilt here. The pnpm workspace is committed and
#      `make assets` is the one build path, so this script delegates to it
#      rather than keeping a second copy of the pnpm invocation. `--skip-assets`
#      uses whatever is already in `public/dist/` and refuses to guess.
#   3. Databases are MIGRATED, never copied from the developer's `storage/`.
#      The kernel ships no demo data, and the developer's own `storage/data/`
#      is local state that must not leak into an artifact. `php bin/nativa migrate`
#      runs INSIDE the dist, so the artifact leaves here with a real schema and
#      with proof that it boots without `vendor/`. A client export may carry a
#      portable `config/seed`, and `--seed <dir>` stages one into the artifact; it
#      is applied with `db:import` after the migration, so the artifact starts
#      with the site's menu, forms and decks rather than the kernel defaults. A
#      client port has the same problem for ACCOUNTS: the artifact carries no
#      console, so `user:operator` cannot run on the target and a panel with an
#      empty users table cannot be entered at all. `--users-from <db>` is the
#      deliberate exception to "no developer storage in an artifact": it copies
#      the named accounts (with their password hashes and roles) out of a
#      database the caller points at, and prints every account it copied. A
#      build without the flag copies nobody and ships an empty users table. What
#      a migrated artifact does
#      NOT have is the SITE: measured 2026-10-17, a rebuilt responsive.sk dist
#      came up on `theme=kernel` / `site_name=Nativa PHP Core`, and its copy
#      looked deleted. `config/deploy.php` is the missing half — a committed
#      profile applied with `bin/nativa settings:profile` right after `migrate`, so
#      a build cannot silently rebrand a deployment. `--no-profile` ships the
#      kernel defaults on purpose, and a deployment changes anything afterwards
#      in /mark → Settings. A KERNEL-ONLY checkout has the profile file but no
#      Settings module to apply it with; that build keeps the kernel defaults and
#      says so, rather than failing a documented shape of this tree.
#
# Usage:
#   bin/build/build-dist.sh                    # assets if missing → assemble → migrate → smoke
#   bin/build/build-dist.sh --skip-assets      # use the existing public/dist
#   bin/build/build-dist.sh --skip-migrate     # ship the storage skeleton, no databases
#   bin/build/build-dist.sh --no-profile       # keep the kernel defaults (no config/deploy.php applied)
#   bin/build/build-dist.sh --skip-smoke       # skip the HTTP smoke test
#   bin/build/build-dist.sh --with-env         # copy .env.example to dist/.env
#   bin/build/build-dist.sh --with-catalogue  # also ship modules/ (module:add works in the artifact)
#   bin/build/build-dist.sh --seed <dir>       # stage a portable snapshot as config/seed and import it
#   bin/build/build-dist.sh --users-from <db>  # copy the accounts out of a users.db (no console on the target)
#   bin/build/build-dist.sh --exclude-user <email>  # leave that account out of --users-from
#   bin/build/build-dist.sh --to <dir>         # write somewhere else (default: dist/)
#
# On `modules/` — and why the artifact carries the name "Modules" ONCE.
#
#   modules/<Name>/         the CATALOGUE: slices waiting to be installed
#   src/Modules/<Name>/     the INSTALLED copies: what actually runs (a
#                           grouped module lives at src/Modules/<Group>/<Name>/)
#
# Both live in the repo; a deployment needs only the second one. Measured in
# this tree: 12 of the 14 installed slices are BYTE-IDENTICAL to their catalogue
# counterpart — 815 KiB, shipped twice, in a 5.3 MB artifact. The first look at
# a dist built that way asks the same question it asked here ("modules twice?"),
# and the honest answer was "yes, on purpose" the moment the catalogue was
# wanted for `module:add` on the target. It is not wanted by default: a
# deployment runs what is installed, and installing happens in the repo (or
# through `--with-catalogue`, which restores the ability and reports the
# duplication it brings — identical / drifted / not installed, per slice).
#
# No dependencies beyond bash + coreutils + tar: like `bin/nativa` and
# the export check, what builds the kernel must run where the kernel's own
# `vendor/` may not exist.
# =============================================================================

set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
DIST_DIR="$ROOT/dist"
SMOKE_PORT="${SMOKE_PORT:-8137}"
SMOKE_HOST="127.0.0.1"
BUILD_TIME="$(date -u '+%Y-%m-%dT%H:%M:%SZ')"
VERSION="$(git -C "$ROOT" describe --tags --always --dirty 2>/dev/null || echo 'dev')"
COMMIT="$(git -C "$ROOT" rev-parse --short HEAD 2>/dev/null || echo 'unknown')"

# A generated tree (a client export) is not a git checkout, and the artifact no
# longer carries its export marker, so `.build-info` is the only provenance
# stamp a deployment gets. Read the marker in the source tree when git cannot
# answer, instead of stamping every client release as `unknown`.
if [ "$COMMIT" = "unknown" ]; then
    export_marker="$(find "$ROOT" -maxdepth 1 -type f -name '.*-export.json' -print -quit)"
    if [ -n "$export_marker" ]; then
        COMMIT="$(php -r '
            $marker = json_decode((string) file_get_contents($argv[1]), true);
            echo substr((string) ($marker["commit"] ?? ""), 0, 7);
        ' "$export_marker")"
        [ -n "$COMMIT" ] || COMMIT="unknown"
    fi
fi

SKIP_ASSETS=false
PROFILE_APPLIED=false
SKIP_MIGRATE=false
SKIP_SMOKE=false
WITH_ENV=false
WITH_CATALOGUE=false
APPLY_PROFILE=true
SEED_DIR=""
USERS_FROM=""
EXCLUDE_USERS=()

# The artifact is an ALLOW-LIST, not the tree minus a deny-list. What a request
# reads is `public/`, `src/`, `config/` and `storage/`; the two files beside
# them are how a deployment is configured (`.env.example`) and identified
# (`.build-info`, written below), and `LICENSE` travels because MIT requires
# the notice in every copy.
#
# Everything else in the tree is build input: `adapters/` (the lekalo PHP
# adapter phpstan scans), `deploy/` (server-config samples), `bin/` (the console
# and hooks), `tests/`, `fixtures/`, `themes/`, `Frontend/` sources, `vendor/`,
# `modules/` (the catalogue, unless --with-catalogue), `docs/`, `openspec/`, the
# dev configs and every root markdown. None of it is read by a request, and a
# deny-list had to name each one to keep it out; a path added to the tree later
# shipped by default. The allow-list makes "not runtime" the default answer for
# a new path.
#
# `bin/nativa` is still needed BY THE BUILD: it runs `migrate`, the seed import,
# `settings:profile` and (--with-catalogue) `module:list` inside the artifact.
# It is staged below and removed before the artifact is stamped and smoked,
# except when --with-catalogue promises `module:add` on the target.
COPY_PATHS=(
    "public"
    "src"
    "config"
    "LICENSE"
    ".env.example"
)

# The runtime skeleton a fresh deployment needs (the same five directories
# the kernel shape check calls a structural part of the tree).
STORAGE_DIRS=(
    "data"
    "logs"
    "cache"
    "sessions"
    "uploads"
)

# Content directories that are CONTENT, not state: an article written in the
# studio has to arrive on the server, and a cover image its front matter points
# at has to resolve. Copied wholesale when present, like upstream does.
CONTENT_DIRS=(
    "blog"
    "blog-images"
    "pages"
)

usage() {
    awk 'NR>1 && /^set -euo pipefail$/{exit} NR>1{print}' "$0" | sed 's/^# \?//'
}

fail() {
    # $1 is the message and $2 the exit code — `$*` would print both, which
    # shipped a stray " 2" at the end of every refusal until it was read back.
    echo "build-dist: $1" >&2
    exit "${2:-1}"
}

step() {
    echo "==> $*"
}

while [ $# -gt 0 ]; do
    case "$1" in
        --skip-assets)  SKIP_ASSETS=true ;;
        --skip-migrate) SKIP_MIGRATE=true ;;
        --skip-smoke)   SKIP_SMOKE=true ;;
        --with-env)     WITH_ENV=true ;;
        --with-catalogue) WITH_CATALOGUE=true ;;
        --no-profile)   APPLY_PROFILE=false ;;
        --seed)         SEED_DIR="${2:-}"; [ -n "$SEED_DIR" ] || fail "--seed needs a directory"; shift ;;
        --users-from)   USERS_FROM="${2:-}"; [ -n "$USERS_FROM" ] || fail "--users-from needs a sqlite file"; shift ;;
        --exclude-user) EXCLUDE_USERS+=("${2:-}"); [ -n "${2:-}" ] || fail "--exclude-user needs an e-mail"; shift ;;
        --to)           DIST_DIR="${2:-}"; [ -n "$DIST_DIR" ] || fail "--to needs a directory"; shift ;;
        --help|-h)      usage; exit 0 ;;
        *) fail "unknown argument: $1 (see --help)" ;;
    esac
    shift
done

# `--to` arrives relative to the caller and everything below compares it to
# $ROOT, so resolve it once here. The target can live INSIDE the tree
# (`--to releases/<date>` does), which is why the assembly copies named paths
# instead of walking the tree: a build that reads the directory it writes to
# is how a 2026-11-19 tar copy ended with "file changed as we read it" and a
# half-assembled artifact.
case "$DIST_DIR" in
    /*) ;;
    *) DIST_DIR="$ROOT/$DIST_DIR" ;;
esac

# The two input paths follow the same rule the repository's own scripts use:
# a repo-relative path, resolved against $ROOT, or an absolute one. Both are
# INPUTS: `--seed` is copied into the artifact and `--users-from` is read, so a
# relative path must not depend on the caller's working directory.
for input in SEED_DIR USERS_FROM; do
    value="${!input}"
    [ -n "$value" ] || continue
    case "$value" in
        /*) ;;
        *) printf -v "$input" '%s' "$ROOT/$value" ;;
    esac
done

if [ -n "$SEED_DIR" ] && [ ! -f "$SEED_DIR/manifest.json" ]; then
    fail "--seed names no portable snapshot (no manifest.json): $SEED_DIR" 2
fi

if [ -n "$USERS_FROM" ] && [ ! -f "$USERS_FROM" ]; then
    fail "--users-from names no sqlite database: $USERS_FROM" 2
fi

# --- Assets ------------------------------------------------------------------
# `make assets` is the only build path (pnpm workspace under Frontend/packages).
# Its output is gitignored by design, so `--skip-assets` on a tree that has
# never built is not "use the previous build", it is a dist with no stylesheet
# — reported rather than produced.
if [ "$SKIP_ASSETS" = true ]; then
    # ANY built bundle is the signal, not one named bundle: the guard used to
    # look at moonshine's manifest alone, so a tree that had built only the
    # two frozen public bundles (mono, griffe) was refused while a tree with
    # nothing but the admin bundle passed. What the refusal protects is
    # "never built" — no manifest anywhere.
    ls "$ROOT"/public/dist/*/manifest.json >/dev/null 2>&1 \
        || fail "--skip-assets needs a built public/dist (run: make assets)" 2
    step "Using the existing public/dist (--skip-assets)"
else
    step "Building the theme bundles (make assets)"
    command -v pnpm >/dev/null 2>&1 \
        || fail "pnpm not found — install it, or build elsewhere and use --skip-assets" 2
    (cd "$ROOT" && make assets)
fi

# --- Refuse to write into a foreign non-empty directory ----------------------
# `dist/` itself is a build output and is replaced wholesale; any OTHER target
# must be empty, because deleting someone's directory is not this script's job.
if [ "$DIST_DIR" != "$ROOT/dist" ] && [ -e "$DIST_DIR" ] && [ -n "$(ls -A "$DIST_DIR" 2>/dev/null)" ]; then
    fail "refusing to write into non-empty dir: $DIST_DIR (only ./dist is replaced automatically)" 2
fi

step "Cleaning $DIST_DIR"
rm -rf "$DIST_DIR"
mkdir -p "$DIST_DIR"

# --- Assemble ----------------------------------------------------------------
# A copy of the named paths, not tar over the whole tree: a path the tree grows
# later is build input until someone adds it here. `cp -R` also keeps this
# script's dependency set (bash + coreutils), and every file lands as a real
# copy, which is what the deploy line below promises.
step "Copying the runtime tree: ${COPY_PATHS[*]}"
for path in "${COPY_PATHS[@]}"; do
    [ -e "$ROOT/$path" ] || fail "the runtime path is missing from the source tree: $path" 1
    cp -R "$ROOT/$path" "$DIST_DIR/$path"
done

# --- The first-run wizard travels as an installed slice ----------------------
# A shared host has no shell for `php bin/nativa user:operator`, and the
# artifact prunes the catalogue by default, so `module:add` is unavailable
# there. The wizard is therefore the one slice this script carries whether or
# not this tree ever installed it: the copy is the installed shape, so the
# artifact names Modules once and the catalogue comparison below sees an
# installed slice rather than a missing one.
if [ -d "$ROOT/modules/Setup" ]; then
    mkdir -p "$DIST_DIR/src/Modules"
    rm -rf "$DIST_DIR/src/Modules/Setup"
    cp -R "$ROOT/modules/Setup" "$DIST_DIR/src/Modules/Setup"
    step "Carried the first-run wizard as an installed slice: src/Modules/Setup"
fi

# --- Tests leave the artifact -------------------------------------------------
# `src/` is copied wholesale, and every slice keeps its `tests/` beside its
# classes, so a plain copy ships 195 test files a request never reads. They are
# build input: they need PHPUnit, they open the developer's databases and a
# server has nothing to run them with. Pruned here, before the catalogue
# comparison below (which therefore excludes `tests/` on both sides) and before
# the smoke test, so what the artifact is checked as is what it ships.
step "Pruning test directories from the artifact (tests never run on a server)"
test_dirs=()
while IFS= read -r dir; do
    [ -n "$dir" ] && test_dirs+=("$dir")
done < <(find "$DIST_DIR/src" -type d -name tests -print | sort)
for dir in "${test_dirs[@]:-}"; do
    [ -n "$dir" ] || continue
    rm -rf "$dir"
done
test_files=0
while IFS= read -r file; do
    [ -n "$file" ] || continue
    rm -f "$file"
    test_files=$((test_files + 1))
done < <(find "$DIST_DIR" -type f -name '*Test.php' -print)
echo "    removed:   ${#test_dirs[@]} tests/ director(ies), $test_files stray *Test.php file(s)"

if [ "$WITH_CATALOGUE" = true ]; then
    step "Copying the module catalogue (--with-catalogue)"
    cp -R "$ROOT/modules" "$DIST_DIR/modules"
fi

step "Staging bin/nativa for the build (it leaves the artifact before it is finished)"
mkdir -p "$DIST_DIR/bin"
cp "$ROOT/bin/nativa" "$DIST_DIR/bin/nativa"
chmod 755 "$DIST_DIR/bin/nativa"

# Reported, not inferred from a missing directory: the source size of what the
# allow-list keeps out, and the entries that actually arrived. `bin/` is not in
# this sum because it is staged and removed rather than simply dropped.
build_input=0
for path in adapters deploy tests fixtures themes Frontend vendor modules docs openspec; do
    [ -d "$ROOT/$path" ] || continue
    build_input=$((build_input + $(du -sk "$ROOT/$path" | cut -f1)))
done
echo "    staged:    $(ls -A "$DIST_DIR" | sort | tr '\n' ' ') (bin/ is the build console)"
echo "    left out:  ${build_input} KiB of build input (adapters, deploy, tests, fixtures, themes, Frontend, vendor, modules, docs, openspec)"

# --- The two Modules trees ---------------------------------------------------
# Reported, not assumed: how much of the catalogue is a second copy of what is
# already running, and how many slices are installed but no longer match it.
if [ "$WITH_CATALOGUE" = true ]; then
    step "Catalogue in the artifact (module:add works here)"
    identical=0
    drifted=0
    uninstalled=0
    # Names come from the artifact's own CLI, not a `modules/*/` glob: the
    # catalogue groups themes under `modules/Themes/`, and a glob would count
    # `Themes` as a slice that is "not installed" while skipping its four
    # members. `find -maxdepth 2` locates either shape without naming a group.
    while IFS= read -r name; do
        [ -n "$name" ] || continue
        slice="$(find "$DIST_DIR/modules" -mindepth 1 -maxdepth 2 -type d -name "$name" -print -quit)"
        installed="$(find "$DIST_DIR/src/Modules" -mindepth 1 -maxdepth 3 -type d -name "$name" -print -quit)"
        if [ -z "$installed" ] || [ ! -d "$installed" ]; then
            uninstalled=$((uninstalled + 1))
        elif [ -n "$slice" ] && diff -rq --exclude=tests --exclude='*Test.php' "$slice" "$installed" >/dev/null 2>&1; then
            identical=$((identical + 1))
        else
            drifted=$((drifted + 1))
            echo "    note: $name — installed copy DIFFERS from the catalogue"
        fi
    done < <(php "$DIST_DIR/bin/nativa" module:list | sed -n 's/^Catalogued ([0-9]*): //p' | tr ',' '\n' | sed 's/^ *//;s/ *$//')
    echo "    $identical slice(s) byte-identical to the installed copy (a second copy of what runs)"
    echo "    $drifted drifted, $uninstalled not installed"
else
    step "Catalogue left out (the default): the artifact carries Modules once — src/Modules/"
    echo "    module:add is unavailable here by design; rebuild --with-catalogue to ship it"
fi

# --- Storage skeleton + content ---------------------------------------------
step "Creating the storage skeleton"
for dir in "${STORAGE_DIRS[@]}"; do
    mkdir -p "$DIST_DIR/storage/$dir"
done

for dir in "${CONTENT_DIRS[@]}"; do
    if [ -d "$ROOT/storage/$dir" ]; then
        mkdir -p "$DIST_DIR/storage/$dir"
        cp -R "$ROOT/storage/$dir/." "$DIST_DIR/storage/$dir/"
        count="$(find "$ROOT/storage/$dir" -type f | wc -l | tr -d ' ')"
        step "  storage/$dir/: $count content file(s) copied"
    fi
done

# --- Environment -------------------------------------------------------------
# `.env.example` arrived with the allow-list; this step only turns it into a
# `.env` on request, so the path has one owner.
step "Finishing the environment template"
if [ "$WITH_ENV" = true ]; then
    cp "$DIST_DIR/.env.example" "$DIST_DIR/.env"
    echo "    .env written from .env.example — set APP_KEY and the database paths there"
fi

# --- Client seed staged into the artifact ------------------------------------
# The snapshot a client port imports is not in this tree (the resp export copies
# `bin/export/resp/database-seed` to `config/seed` in the exported repository),
# so staging it is an explicit input rather than a lucky directory. It arrives
# before the migration because `config/seed` is imported right after it, and it
# stays in the artifact: the snapshot is what the site's content came from.
if [ -n "$SEED_DIR" ]; then
    step "Staging the database seed ($SEED_DIR → config/seed)"
    rm -rf "$DIST_DIR/config/seed"
    mkdir -p "$DIST_DIR/config/seed"
    cp -R "$SEED_DIR/." "$DIST_DIR/config/seed/"
fi

# --- Migrate inside the dist -------------------------------------------------
if [ "$SKIP_MIGRATE" = true ]; then
    step "Skipping migrate (--skip-migrate): the dist arrives with an empty schema"
else
    step "Migrating the dist (php bin/nativa migrate — outside the source tree, on purpose)"
    # The binary is selected BY PATH, not by cd: APP_BASE_PATH is
    # `dirname(__DIR__)` from src/init.php, so the databases this creates belong
    # to the artifact and never to the developer's storage/data/, whatever the
    # working directory happens to be.
    if ! php "$DIST_DIR/bin/nativa" migrate; then
        fail "migrate failed inside the dist — the artifact would ship without a schema" 1
    fi

    # A client export ships its menu and form definitions as a portable
    # snapshot. Apply it here, after the schema exists and before the smoke
    # test, so the artifact is the site rather than a kernel default. The
    # snapshot is optional: the kernel and the responsive.sk profiles do not
    # carry one, and a dist without it keeps the migrator's defaults.
    if [ -d "$DIST_DIR/config/seed" ]; then
        step "Applying the client database seed (config/seed)"
        if ! php "$DIST_DIR/bin/nativa" db:import "$DIST_DIR/config/seed" --force; then
            fail "the client database seed could not be applied" 1
        fi
    fi

    # Accounts, not content: `user:operator` is a console command and the
    # artifact has no console, so a panel that ships an empty users table cannot
    # be entered on the target at all. The flag is the one place a build reads
    # the developer's storage, and every account it copies is printed, because
    # a password hash leaving a laptop is a fact the build owes its reader.
    if [ -n "$USERS_FROM" ]; then
        step "Copying accounts from $USERS_FROM (the artifact carries no console)"
        excluded="$(IFS=,; echo "${EXCLUDE_USERS[*]:-}")"
        if ! php -r '
            $source = new PDO("sqlite:" . $argv[1]);
            $target = new PDO("sqlite:" . $argv[2]);
            $target->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $skip = array_filter(array_map("trim", explode(",", $argv[3] ?? "")));

            $section = $target->query("select name from sqlite_master where type = \"table\" and name = \"users\"")->fetchColumn();
            if (false === $section) {
                fwrite(STDERR, "the artifact has no users table: run the migration first\n");
                exit(1);
            }

            $wanted = [];
            foreach ($source->query("select id, email from users order by email") as $row) {
                if (in_array(strtolower($row["email"]), array_map("strtolower", $skip), true)) {
                    continue;
                }
                $wanted[$row["id"]] = $row["email"];
            }

            $target->beginTransaction();

            foreach (["users", "roles", "permissions", "role_permissions", "user_roles"] as $table) {
                $target->exec("delete from \"$table\"");
            }

            $columns = static function (PDO $db, string $table): array {
                return array_column($db->query("pragma table_info(\"$table\")")->fetchAll(PDO::FETCH_ASSOC), "name");
            };

            $copy = static function (PDO $from, PDO $to, string $table, ?callable $keep = null) use ($columns): int {
                $cols = $columns($to, $table);
                $list = implode(",", array_map(static fn (string $c): string => "\"$c\"", $cols));
                $insert = $to->prepare("insert into \"$table\" ($list) values (" . implode(",", array_fill(0, count($cols), "?")) . ")");
                $rows = 0;

                foreach ($from->query("select $list from \"$table\"") as $row) {
                    $values = array_values(array_filter($row, "is_string", ARRAY_FILTER_USE_KEY));
                    if (null !== $keep && !$keep($values, $cols)) {
                        continue;
                    }
                    $insert->execute($values);
                    $rows++;
                }

                return $rows;
            };

            $keepUser = static function (array $values, array $cols) use ($wanted): bool {
                return in_array($values[array_search("id", $cols, true)], array_keys($wanted), false);
            };

            $copy($source, $target, "users", $keepUser);
            foreach (["roles", "permissions", "role_permissions"] as $table) {
                $copy($source, $target, $table);
            }
            $copy($source, $target, "user_roles", static function (array $values, array $cols) use ($wanted): bool {
                return in_array($values[array_search("user_id", $cols, true)], array_keys($wanted), false);
            });

            $target->commit();

            foreach ($wanted as $id => $email) {
                $role = $target->prepare("select r.name from user_roles ur join roles r on r.id = ur.role_id where ur.user_id = ?");
                $role->execute([$id]);
                echo "    copied:    $email (" . ($role->fetchColumn() ?: "no role") . ")\n";
            }

            if ([] === $wanted) {
                echo "    copied:    nobody, every account was excluded\n";
            }
        ' "$USERS_FROM" "$DIST_DIR/storage/data/users.db" "$excluded"; then
            fail "the accounts could not be copied — the panel would ship unreachable" 1
        fi
    fi
fi

# --- Deployment identity ------------------------------------------------------
# Migrate seeds the KERNEL defaults (theme=kernel, site_name=Nativa PHP Core) and
# nothing copies the developer's config.db, so without this step every artifact
# is born as the kernel's own site. The profile names what it starts as; the
# settings it writes are still the operator's to change in /mark → Settings.
if [ "$SKIP_MIGRATE" = true ]; then
    step "Skipping the deployment profile (--skip-migrate): there is no settings table to write"
elif [ "$APPLY_PROFILE" = false ]; then
    step "Skipping the deployment profile (--no-profile): the artifact keeps the kernel defaults"
elif [ -f "$DIST_DIR/config/deploy.php" ] && [ ! -d "$DIST_DIR/src/Modules/Settings" ]; then
    # A kernel-only checkout is a supported build shape and `config/deploy.php`
    # is committed, so the file is there while the module that writes settings
    # is not. There is nothing to apply the profile TO, and failing here would
    # make `git clone && bin/build/build-dist.sh` impossible while changing
    # nothing about the artifact — it would still boot as the kernel's own site.
    # The step says which identity it ships, so the skip is never silent.
    step "Skipping the deployment profile: the Settings module is not installed — the artifact keeps the kernel defaults"
elif [ -f "$DIST_DIR/config/deploy.php" ]; then
    step "Applying the deployment profile (config/deploy.php)"
    # The path is absolute and the binary is selected BY PATH, so this writes the
    # ARTIFACT's config.db whatever the working directory is — the same rule the
    # migrate step above keeps. A refusal here is fatal: a build that prints the
    # site's name while shipping the kernel theme is worse than a failed build.
    if ! php "$DIST_DIR/bin/nativa" settings:profile --file="$DIST_DIR/config/deploy.php"; then
        fail "the deployment profile could not be applied — the artifact would ship with the kernel defaults" 1
    fi

    PROFILE_APPLIED=true
else
    step "No config/deploy.php — the artifact keeps the kernel defaults"
fi

# --- The build console leaves the artifact ----------------------------------
# `bin/nativa` ran the steps above. The artifact is runtime-only, so it goes, and
# an update on the target relies on the bootstrapper's idempotent first-request
# migration instead of a console the artifact no longer carries. The one
# exception is --with-catalogue, whose whole promise is `module:add` here.
if [ "$WITH_CATALOGUE" = true ]; then
    step "Keeping bin/nativa: --with-catalogue promises module:add on the target"
else
    step "Removing the build console: the artifact is runtime-only"
    rm -rf "$DIST_DIR/bin"
fi

# --- Build metadata ----------------------------------------------------------
step "Writing build metadata"
{
    echo "BUILD_TIME=$BUILD_TIME"
    echo "VERSION=$VERSION"
    echo "COMMIT=$COMMIT"
    echo "VENDOR=absent"
} > "$DIST_DIR/.build-info"

# --- Smoke test --------------------------------------------------------------
# Boots the ARTIFACT (not the source tree) with `php -S` and checks the kernel
# surfaces over HTTP. opcache is disabled on purpose: measured on a long-lived
# CLI server, it serves code that no longer exists.
if [ "$SKIP_SMOKE" = true ]; then
    step "Skipping the smoke test (--skip-smoke)"
else
    step "Smoke-testing the artifact (php -S on $SMOKE_HOST:$SMOKE_PORT)"

    if [ -d "$DIST_DIR/vendor" ]; then
        fail "vendor/ exists in the dist — the zero-dependency claim is untested here" 1
    fi
    echo "    no vendor/ in the artifact"

    # -t points the docroot at the ARTIFACT's public/, and the app root follows
    # from public/index.php's own location, so no cd is needed and the PID below
    # is the server itself rather than a subshell around it.
    php -d opcache.enable_cli=0 -S "$SMOKE_HOST:$SMOKE_PORT" -t "$DIST_DIR/public" > /tmp/build-dist-server.log 2>&1 &
    server_pid=$!
    trap 'kill "${server_pid:-0}" 2>/dev/null || true' EXIT

    ready=false
    for _ in $(seq 1 40); do
        if curl -fsS -o /dev/null "http://$SMOKE_HOST:$SMOKE_PORT/" 2>/dev/null; then
            ready=true
            break
        fi
        sleep 0.25
    done

    if [ "$ready" != true ]; then
        echo "---- server log ----" >&2
        tail -20 /tmp/build-dist-server.log >&2 || true
        fail "the artifact never answered on http://$SMOKE_HOST:$SMOKE_PORT/" 1
    fi

    check() {
        local got
        got="$(curl -s -o /dev/null -w '%{http_code}' "http://$SMOKE_HOST:$SMOKE_PORT$1")"
        if [ "$got" != "$2" ]; then
            echo "::error::GET $1 expected $2, got $got" >&2
            return 1
        fi
        echo "    ok  $1 → $got"
    }

    # The kernel's own surfaces. `/mark` is NOT asserted: the dist carries the
    # modules that are installed in this tree, and whether the admin answers
    # 404 or redirects depends on which of them are — printed, not claimed.
    check /            200
    check /sitemap.xml 200
    check /robots.txt  200

    # Docs is a module: a source dist that installed it serves /docs, an export
    # that pruned the module does not. The status follows the slice, not a guess.
    if [ -d "$DIST_DIR/src/Modules/Docs" ]; then
        check /docs 200
    else
        check /docs 404
    fi

    check /nope        404

    # Static art a page DEPENDS on, not just the routes. `favicon.svg` is linked
    # by every shipped layout, so a build that dropped public/ icons would still
    # answer 200 on every route above and render a broken tab. The demo frames
    # are checked only when the tree carries them: they are Mono's home-slider
    # photography, and a kernel-only export does not ship that theme.
    check /favicon.svg 200

    if [ -d "$DIST_DIR/public/demo" ]; then
        for frame in hero-1 hero-2 hero-3; do
            check "/demo/$frame.jpg" 200
        done
    fi

    mark_status="$(curl -s -o /dev/null -w '%{http_code}' "http://$SMOKE_HOST:$SMOKE_PORT/mark")"
    echo "    --  /mark → $mark_status (depends on the installed modules; not asserted)"

    # /health is asserted only when the artifact carries the Health module, for
    # the same reason /mark is not: a clean clone builds with the kernel's own
    # slices only. When it IS there, the STATUS CODE is not the assertion — the
    # BODY is, because an empty registry and a degraded tree both answer 200 by
    # design (nothing registered is not "broken", and an unfinished tree is not
    # an outage), so 200 alone cannot tell "every probe passed" from "every
    # probe silently disappeared". The body must therefore list every probe the
    # module owns and carry a healthy entry for each one — a substring match
    # would also accept the nested `"status":"healthy"` of one passing probe
    # under a degraded top level.
    #
    # The one accepted exception is the database probe's documented
    # `degraded` answer when the artifact carries no module database to probe:
    # a Health-only export has no migrator, and Health's own contract calls
    # that an unfinished tree rather than an outage. The message must match
    # exactly, and the top level must agree, so a failed migration or a
    # missing bundle still fails here.
    #
    # This is also the only place the three probes meet the ARTIFACT's own
    # storage: they open its migrated databases, write into its storage/cache
    # and parse its public/dist manifests. A build that shipped the slice but
    # dropped `public/dist` or failed to migrate answers 200 with a DEGRADED
    # body — the state that would otherwise have reached a server unstyled —
    # and this assertion turns exactly that into a failed build.
    if [ -d "$DIST_DIR/src/Modules/Health" ]; then
        health_response="$(curl -s -w '\n%{http_code}' "http://$SMOKE_HOST:$SMOKE_PORT/health")"
        health_status="${health_response##*$'\n'}"
        health_body="${health_response%$'\n'*}"

        if [ "$health_status" != "200" ]; then
            echo "$health_body" >&2
            fail "GET /health expected 200, got $health_status"
        fi

        if ! printf '%s' "$health_body" | php -r '
            $payload = json_decode(stream_get_contents(STDIN), true);

            if (!is_array($payload)) {
                fwrite(STDERR, "body is not JSON\n");
                exit(1);
            }

            $checks = $payload["checks"] ?? [];

            if (!is_array($checks) || [] === $checks) {
                fwrite(STDERR, "checks is empty — no probe ran\n");
                exit(1);
            }

            $names = [];
            $databaseDegraded = false;

            foreach ($checks as $check) {
                $name = $check["name"] ?? "";
                $checkStatus = $check["status"] ?? null;

                if ("healthy" === $checkStatus) {
                    $names[] = $name;

                    continue;
                }

                if ("database" === $name && "degraded" === $checkStatus
                    && "no module database found to probe" === ($check["message"] ?? null)) {
                    $databaseDegraded = true;
                    $names[] = $name;

                    continue;
                }

                fwrite(STDERR, $name . " is " . ($checkStatus ?? "(missing)") . "\n");
                exit(1);
            }

            $expected = $databaseDegraded ? "degraded" : "healthy";

            if (($payload["status"] ?? null) !== $expected) {
                fwrite(STDERR, "top-level status is " . ($payload["status"] ?? "(missing)") . ", expected " . $expected . "\n");
                exit(1);
            }

            $missing = array_diff(["database", "filesystem", "dist"], $names);

            if ([] !== $missing) {
                fwrite(STDERR, "missing probe(s): " . implode(", ", $missing) . "\n");
                exit(1);
            }
        '; then
            echo "$health_body" >&2
            fail "GET /health answered 200 but its body does not prove every probe passed"
        fi

        echo "    ok  /health → $health_status, every probe healthy"
    else
        echo "    --  /health → not installed (the artifact carries no Health slice; not asserted)"
    fi

    kill "$server_pid" 2>/dev/null || true
    wait "$server_pid" 2>/dev/null || true
    trap - EXIT

    if grep -qE 'PHP Fatal error|\[KERNEL\] Error' "$DIST_DIR/storage/logs/php-error.log" 2>/dev/null; then
        cat "$DIST_DIR/storage/logs/php-error.log" >&2
        fail "the smoke test wrote a fatal error to storage/logs/php-error.log" 1
    fi
    echo "    error log is clean"
fi

# --- Runtime state -----------------------------------------------------------
# The artifact ships a storage SKELETON: the five directories, and the databases
# migrate built inside them. Everything else under storage/ was produced by the
# steps above, on THIS machine, and would be inherited by a host that has its
# own answer. Two of them are not cosmetic:
#
#   storage/cache/.migrations-applied — the bootstrapper's "the migrators have
#     already run" marker. It is a claim about the DATABASES, and it was written
#     against the ones this script just migrated. A deployment that opens OTHER
#     databases — `DB_*` in the host's .env pointing at a volume, a storage/data
#     the deploy does not populate — then finds the marker, SKIPS the migration
#     that would create its schema, and the first request dies on the first
#     query: `PDOException: no such table: settings`, 500 on `GET /`. Measured
#     both ways: the artifact with DB_* on an empty directory is a 500, and the
#     very same artifact with the marker removed is a 200 (the first request
#     re-runs migrate and writes the marker where it belongs).
#
#     Since then the bootstrapper checks the claim instead of trusting the
#     file (`Bootstrapper::isMigrated()`): a marker whose databases are
#     absent is ignored and the idempotent run happens. The purge stays,
#     because the claim belongs to the host that runs the artifact.
#   storage/cache/pages/ + storage/logs/ — HTML the smoke rendered here and the
#     build's own log lines. Runtime state a host should not inherit, and
#     neither is a schema the host needs.
step "Purging runtime state (the databases stay; caches, sessions and logs do not)"
for dir in cache logs sessions; do
    find "$DIST_DIR/storage/$dir" -mindepth 1 -delete
    echo "    storage/$dir/: emptied"
done

# --- Permissions -------------------------------------------------------------
step "Setting permissions"
find "$DIST_DIR" -type d -exec chmod 755 {} \;
find "$DIST_DIR" -type f -exec chmod 644 {} \;
# bin/ exists only for --with-catalogue, and the blanket 644 above just stripped
# it: bin/nativa is a program, and without the executable bit `php bin/nativa` still
# works but `./bin/nativa` does not.
if [ -d "$DIST_DIR/bin" ]; then
    find "$DIST_DIR/bin" -type f -exec chmod 755 {} \;
fi

# storage/ must be WRITABLE BY THE WEB SERVER, and the blanket 755 above is
# what made the deployed artifact 500: a deploy runs as one user (rsync as
# root, FTP, a CI account) while php-fpm/www-data serves as another, and 755
# gives the SAPI no write access. Measured both ways on this artifact:
#
#   storage/ unwritable  → `PDOException: [HY000] [14] unable to open database
#     file` on the first query — a 500 that reads like a broken build.
#   storage/cache/ alone unwritable → the DDL succeeds, the migration marker
#     does not, and the whole ten-database migration re-runs on EVERY request.
#     Per-request DDL is what a 500 becomes a 502/503 once php-fpm's request
#     timeout is in play.
#
# 775 matches `AppPaths::ensureDir()`, which has always created directories at
# 0o775 — this step was silently overriding the kernel's own convention. It
# still does not know the deploy's group, so the deploy line below carries the
# chgrp; the group bit is what makes that a one-liner instead of a chown -R.
find "$DIST_DIR/storage" -type d -exec chmod 775 {} \;
find "$DIST_DIR/storage" -type f -exec chmod 664 {} \;

# --- Summary -----------------------------------------------------------------
size="$(du -sh "$DIST_DIR" | cut -f1)"
files="$(find "$DIST_DIR" -type f | wc -l | tr -d ' ')"
echo
echo "============================================================================="
echo "  Nativa PHP Core — dist built"
echo "============================================================================="
echo "  Version:    $VERSION ($COMMIT)"
echo "  Build time: $BUILD_TIME"
echo "  Output:     $DIST_DIR  ($size, $files files)"
echo "  vendor/:    absent — the runtime has zero Composer packages"
if [ "$PROFILE_APPLIED" = true ]; then
    echo "  identity:   config/deploy.php applied (theme, site name — see the step above)"
elif [ "$APPLY_PROFILE" = true ] && [ -f "$DIST_DIR/config/deploy.php" ] && [ "$SKIP_MIGRATE" = false ] && [ ! -d "$DIST_DIR/src/Modules/Settings" ]; then
    echo "  identity:   kernel defaults (no Settings module to apply config/deploy.php)"
else
    echo "  identity:   kernel defaults (theme=kernel, site_name=Nativa PHP Core)"
fi
if [ "$WITH_CATALOGUE" = true ]; then
    echo "  modules/:   catalogue INCLUDED (--with-catalogue), slices exist twice, see above"
    echo "  console:    bin/nativa KEPT (--with-catalogue: module:add works here)"
else
    echo "  modules/:   not shipped, the artifact runs what is installed; no second copy"
    echo "  console:    absent, bin/nativa was the build's tool (no php bin/nativa on the target)"
fi
echo "  top level:  $(ls -A "$DIST_DIR" | sort | tr '\n' ' ')"
echo ""
echo "  Deploy with:"
echo "    rsync -az --delete $DIST_DIR/ user@host:/var/www/nativa-php-core/"
echo "    (every file is a real copy — no symlinks, so a plain FTP upload works)"
echo ""
echo "  THEN hand storage/ to the web server — the artifact ships 775 for this,"
echo "  the rsync user is not the SAPI user, and a storage/ the SAPI cannot"
echo "  write is a 500 on every request (or a 503, once the per-request"
echo "  re-migration it triggers hits the request timeout):"
echo "    chgrp -R www-data /var/www/nativa-php-core/storage"
echo "    (use 'nginx' or '_www' — whatever your php-fpm pool runs as)"
echo "============================================================================="
