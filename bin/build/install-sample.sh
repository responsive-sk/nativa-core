#!/usr/bin/env bash
# =============================================================================
# install-sample.sh: choose a module set and an identity, then export the tree.
# =============================================================================
# The kernel sample profile installs nothing by default. This script asks for
# the module set, the theme and the identity, resolves the closure through
# `bin/ops/sample-profile.php`, and hands the answer to the exporter as one
# explicit `--profile-overlay` file. The exporter still reads its base profile
# from the commit; the overlay only changes the five keys it owns.
#
# The answers are never committed and never written into the source tree. The
# overlay lives in a temporary file for the length of the run.
#
# On a terminal with `dialog` or `whiptail` the module set is a checklist and
# the theme and the engine are menus; `--no-form` keeps the plain prompts. The
# engine is written into the NEW tree's `storage/config/database.json` through
# `bin/ops/sample-database.php`, never into this checkout: an export is a
# different site, and its storage layer is the operator's choice.
#
# On a TTY the script prompts. Without a TTY it refuses rather than guessing:
# pass `--modules` (or `--all` / `--none`) and any identity keys explicitly.
#
# Usage:
#   bin/build/install-sample.sh                              # prompts
#   bin/build/install-sample.sh --modules=Blog --theme=boson \
#       --site-name="My Site" --locale=sk_SK --to=../my-site
#   bin/build/install-sample.sh --all --theme=kernel --check
#   bin/build/install-sample.sh --modules=Health --print-profile
#   bin/build/install-sample.sh --modules=Health --print-command
#
# Flags:
#   --modules=<Name,Name>   the modules to request (closure is added)
#   --all                   every catalogue entry except the Scratch fixture
#   --none                  no requested module (identity may add Settings)
#   --theme=<name>          kernel or a theme module; a theme adds itself
#   --themes=<a,b>          the theme modules the export ships; one of them is
#                           active, and the first when --theme is absent
#   --site-name=, --site-description=, --timezone=, --admin-email=,
#   --mail-from=, --locale= the identity; locale is ll_CC
#   --db=<sqlite|pgsql|mariadb>  the engine the new tree boots with; mysql
#                           is accepted as the alias PDO reports for MariaDB
#   --db-dsn=<dsn>          the server DSN (pgsql, mariadb); refused for sqlite
#   --db-prefix=<prefix>    the MariaDB database prefix (default nativa)
#   --no-form               plain prompts even when a dialog tool is present
#   --no-assets             skip the bundle build the export runs at the end
#   --operator-email=<email> the account the new panel gets; default
#                           admin@example.test
#   --operator-password=<pw> that account's password; a run without one
#                           generates it and prints it once
#   --no-operator           export without creating the panel's account
#   --to=<dir>              export target; dist/<profile slug> is offered
#                           when absent, in the form and in the summary
#   --force                 replace a non-empty export target; the exporter
#                           keeps its .git and the runtime state beside it
#   --ref=<commit>          commit to export (default HEAD)
#   --profile=<dir>         profile to read (default bin/export/kernel)
#   --check                 export into a temporary tree and run its suite
#   --print-profile         print the overlay JSON and stop
#   --print-command         print the exporter command and stop
#   --help                  this text
# =============================================================================

set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
PROFILE="bin/export/kernel"
TARGET=""
REF="HEAD"
CHECK=false
FORCE=false
PRINT_PROFILE=false
PRINT_COMMAND=false
ALL=false
NONE=false
MODULES=""
THEME=""
THEMES=""
SITE_NAME=""
SITE_DESCRIPTION=""
TIMEZONE=""
ADMIN_EMAIL=""
MAIL_FROM=""
LOCALE=""
DB=""
DB_DSN=""
DB_PREFIX="nativa"
FORM=true
ASSETS=true
OPERATOR=true
OPERATOR_EMAIL=""
OPERATOR_PASSWORD=""

usage() {
    awk 'NR>1 && /^set -euo pipefail$/{exit} NR>1{print}' "$0" | sed 's/^# \?//'
}

fail() {
    echo "install-sample: $1" >&2
    exit "${2:-1}"
}

step() {
    echo "==> $*" >&2
}

need_value() {
    if [ -z "${2:-}" ]; then
        fail "$1 needs a value (see --help)" 2
    fi
}

while [ $# -gt 0 ]; do
    case "$1" in
        --modules) need_value "$1" "${2:-}"; MODULES="$2"; shift ;;
        --modules=*) MODULES="${1#*=}" ;;
        --all) ALL=true ;;
        --none) NONE=true ;;
        --theme) need_value "$1" "${2:-}"; THEME="$2"; shift ;;
        --theme=*) THEME="${1#*=}" ;;
        --themes) need_value "$1" "${2:-}"; THEMES="$2"; shift ;;
        --themes=*) THEMES="${1#*=}" ;;
        --site-name) need_value "$1" "${2:-}"; SITE_NAME="$2"; shift ;;
        --site-name=*) SITE_NAME="${1#*=}" ;;
        --site-description) need_value "$1" "${2:-}"; SITE_DESCRIPTION="$2"; shift ;;
        --site-description=*) SITE_DESCRIPTION="${1#*=}" ;;
        --timezone) need_value "$1" "${2:-}"; TIMEZONE="$2"; shift ;;
        --timezone=*) TIMEZONE="${1#*=}" ;;
        --admin-email) need_value "$1" "${2:-}"; ADMIN_EMAIL="$2"; shift ;;
        --admin-email=*) ADMIN_EMAIL="${1#*=}" ;;
        --mail-from) need_value "$1" "${2:-}"; MAIL_FROM="$2"; shift ;;
        --mail-from=*) MAIL_FROM="${1#*=}" ;;
        --locale) need_value "$1" "${2:-}"; LOCALE="$2"; shift ;;
        --locale=*) LOCALE="${1#*=}" ;;
        --db) need_value "$1" "${2:-}"; DB="$2"; shift ;;
        --db=*) DB="${1#*=}" ;;
        --db-dsn) need_value "$1" "${2:-}"; DB_DSN="$2"; shift ;;
        --db-dsn=*) DB_DSN="${1#*=}" ;;
        --db-prefix) need_value "$1" "${2:-}"; DB_PREFIX="$2"; shift ;;
        --db-prefix=*) DB_PREFIX="${1#*=}" ;;
        --no-form) FORM=false ;;
        --no-assets) ASSETS=false ;;
        --operator-email) need_value "$1" "${2:-}"; OPERATOR_EMAIL="$2"; shift ;;
        --operator-email=*) OPERATOR_EMAIL="${1#*=}" ;;
        --operator-password) need_value "$1" "${2:-}"; OPERATOR_PASSWORD="$2"; shift ;;
        --operator-password=*) OPERATOR_PASSWORD="${1#*=}" ;;
        --no-operator) OPERATOR=false ;;
        --to) need_value "$1" "${2:-}"; TARGET="$2"; shift ;;
        --to=*) TARGET="${1#*=}" ;;
        --force) FORCE=true ;;
        --ref) need_value "$1" "${2:-}"; REF="$2"; shift ;;
        --ref=*) REF="${1#*=}" ;;
        --profile) need_value "$1" "${2:-}"; PROFILE="$2"; shift ;;
        --profile=*) PROFILE="${1#*=}" ;;
        --check) CHECK=true ;;
        --print-profile) PRINT_PROFILE=true ;;
        --print-command) PRINT_COMMAND=true ;;
        --help|-h) usage; exit 0 ;;
        *) fail "unknown argument: $1 (see --help)" 2 ;;
    esac

    shift
done

if [ "$CHECK" = true ] && [ -n "$TARGET" ]; then
    fail "--check exports into a temporary tree; drop --to" 2
fi

if [ "$CHECK" = true ] && [ "$FORCE" = true ]; then
    fail "--check exports into a temporary tree; drop --force" 2
fi

if [ "$OPERATOR" = false ] && [ -n "$OPERATOR_PASSWORD" ]; then
    fail "--no-operator and --operator-password name opposite things; keep one" 2
fi

if [ -n "$OPERATOR_EMAIL" ] && ! [[ "$OPERATOR_EMAIL" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]]; then
    fail "--operator-email must be an e-mail address" 2
fi

if [ -n "$OPERATOR_PASSWORD" ] && [ "${#OPERATOR_PASSWORD}" -lt 8 ]; then
    fail "--operator-password must be at least 8 characters (one generated here is 24)" 2
fi

# The engine rules, in one place. Called twice: once for the flags, and again
# after the form, which can answer `pgsql` with an emptied DSN box. Without the
# second pass that tree boots with a driver and no server, which is the
# half-configured file `DatabaseConfigFile` refuses to read.
validate_database() {
    case "$DB" in
        '') return 0 ;;
        # PDO reports MariaDB as `mysql`; `Driver::fromName` accepts that
        # spelling, so the installer stores the canonical one.
        mysql) DB=mariadb ;;
        sqlite|pgsql|mariadb) ;;
        *) fail "unknown --db=$DB; supported: sqlite, pgsql, mariadb" 2 ;;
    esac

    if [ "$DB" = sqlite ] && [ -n "$DB_DSN" ]; then
        fail "--db=sqlite takes no --db-dsn: SQLite reads one file per module from storage/data/" 2
    fi

    if [ "$DB" != sqlite ] && [ -z "$DB_DSN" ]; then
        fail "--db=$DB needs --db-dsn (pgsql and mariadb read a server DSN; the form's DSN box answers the same value)" 2
    fi

    if [[ ! "$DB_PREFIX" =~ ^[a-z][a-z0-9_]*$ ]]; then
        fail "--db-prefix must start with a lowercase letter and contain only a-z, 0-9 and _" 2
    fi

    if [ "$CHECK" = true ] && [ "$DB" != sqlite ]; then
        fail "--check builds a temporary tree and cannot reach a $DB server; export to --to and run the suite there" 2
    fi
}

validate_database

if [ "$PRINT_PROFILE" = true ] && [ "$PRINT_COMMAND" = true ]; then
    fail "choose --print-profile or --print-command, not both" 2
fi

if [ "$ALL" = true ] && [ -n "$MODULES" ]; then
    fail "choose --all or --modules, not both" 2
fi

if [ "$NONE" = true ] && { [ "$ALL" = true ] || [ -n "$MODULES" ]; }; then
    fail "choose --none or a module set, not both" 2
fi

if [ "$PRINT_PROFILE" = false ] && [ "$PRINT_COMMAND" = false ]; then
    if [ -z "$MODULES" ] && [ "$ALL" = false ] && [ "$NONE" = false ]; then
        if [ ! -t 0 ]; then
            fail "no module choice: pass --modules=<Name,...>, --all or --none (or run on a TTY to be prompted)" 2
        fi
    fi
fi

MENU=()
MODULE_NAMES=()
THEME_NAMES=()
declare -A REQUIRES=()

menu() {
    mapfile -t MENU < <(php "$ROOT/bin/ops/sample-profile.php" --list --root="$ROOT")

    MODULE_NAMES=()
    THEME_NAMES=()
    REQUIRES=()
    local line name kind requires

    for line in "${MENU[@]}"; do
        IFS=$'\t' read -r name kind requires <<< "$line"
        REQUIRES["$name"]="${requires:-none}"

        if [ "$kind" = "theme" ]; then
            THEME_NAMES+=("$name")
        else
            MODULE_NAMES+=("$name")
        fi
    done
}

prompt() {
    local label="$1" default="$2" answer

    if [ -n "$default" ]; then
        read -r -p "$label [$default]: " answer || true
        printf '%s' "${answer:-$default}"
    else
        read -r -p "$label: " answer || true
        printf '%s' "$answer"
    fi
}

resolve_module_choice() {
    local answer="$1" token index
    local -a tokens
    local chosen=()

    read -r -a tokens <<< "${answer//,/ }"

    for token in "${tokens[@]}"; do
        if [[ "$token" =~ ^[0-9]+$ ]]; then
            index=$((token - 1))

            if [ "$index" -lt 0 ] || [ "$index" -ge "${#MODULE_NAMES[@]}" ]; then
                fail "module number out of range: $token" 2
            fi

            chosen+=("${MODULE_NAMES[$index]}")
        else
            chosen+=("$token")
        fi
    done

    local IFS=,
    printf '%s' "${chosen[*]}"
}

resolve_theme_choice() {
    local answer="$1" index

    if [ -z "$answer" ] || [ "$answer" = "kernel" ]; then
        printf '%s' kernel

        return
    fi

    if [[ "$answer" =~ ^[0-9]+$ ]]; then
        index=$((answer - 1))

        if [ "$index" -lt 0 ] || [ "$index" -ge "${#THEME_NAMES[@]}" ]; then
            fail "theme number out of range: $answer" 2
        fi

        printf '%s' "$(printf '%s' "${THEME_NAMES[$index]}" | tr '[:upper:]' '[:lower:]')"

        return
    fi

    printf '%s' "$answer"
}

# The dialog tool this terminal can show. `dialog` is preferred because it
# keeps its output on the descriptor the caller asks for; `whiptail` is the
# newt front end most distributions install by default, and it speaks the same
# --checklist/--menu/--inputbox vocabulary for the forms below.
dialog_tool() {
    if command -v dialog >/dev/null 2>&1; then
        TOOL=dialog

        return 0
    fi

    if command -v whiptail >/dev/null 2>&1; then
        TOOL=whiptail

        return 0
    fi

    return 1
}

form_run() {
    "$TOOL" --backtitle "Nativa installer" "$@" 3>&1 1>&2 2>&3
}

# One line of free text. A cancelled box keeps the default rather than leaving
# the variable unset: the caller's validation still sees a complete value, and
# the operator can change it on the next run.
form_input() {
    local title="$1" text="$2" default="$3" value

    if ! value="$(form_run --title "$title" --inputbox "$text" 10 78 "$default")"; then
        printf '%s' "$default"

        return 0
    fi

    printf '%s' "$value"
}

form_modules() {
    local name requires
    local -a items=()

    for name in "${MODULE_NAMES[@]}"; do
        requires="${REQUIRES[$name]:-none}"
        items+=("$name" "requires: $requires" "off")
    done

    local choice

    if ! choice="$(form_run --title "Modules" --checklist \
        "Space toggles a module; the closure is added automatically." \
        20 78 12 "${items[@]}")"; then
        echo "Nothing exported." >&2
        exit 0
    fi

    local -a chosen=()

    # Both tools answer with quoted tags when --separate-output is absent, so
    # the quotes go and one tag per line comes out either way. Module names
    # are PascalCase, which is what makes splitting on whitespace safe.
    while IFS= read -r name; do
        [ -n "$name" ] || continue
        chosen+=("$name")
    done < <(printf '%s\n' "$choice" | tr -d '"' | tr ' ' '\n' | sed '/^$/d')

    if [ "${#chosen[@]}" -eq 0 ]; then
        NONE=true
    else
        local IFS=,
        MODULES="${chosen[*]}"
    fi
}

# The themes the export ships. A theme is a module, so a checked box installs
# it; the export prunes every theme slice the module list does not name, which
# is what makes a selection of several possible at all.
form_themes() {
    local name
    local -a items=()

    for name in "${THEME_NAMES[@]}"; do
        items+=("$(printf '%s' "$name" | tr '[:upper:]' '[:lower:]')" "requires: ${REQUIRES[$name]:-none}" "off")
    done

    local choice

    if ! choice="$(form_run --title "Themes" --checklist \
        "Space toggles a theme to ship; one of them becomes the active theme." \
        20 78 8 "${items[@]}")"; then
        return 0
    fi

    local -a chosen=()

    while IFS= read -r name; do
        [ -n "$name" ] || continue
        chosen+=("$name")
    done < <(printf '%s\n' "$choice" | tr -d '"' | tr ' ' '\n' | sed '/^$/d')

    if [ "${#chosen[@]}" -eq 0 ]; then
        return 0
    fi

    local IFS=,
    THEMES="${chosen[*]}"
}

form_theme() {
    local name
    local -a items=()

    if [ -n "$THEMES" ]; then
        local IFS=,

        for name in $THEMES; do
            items+=("$name" "shipped theme")
        done
    else
        items=(kernel "the kernel's own presentation")

        for name in "${THEME_NAMES[@]}"; do
            items+=("$(printf '%s' "$name" | tr '[:upper:]' '[:lower:]')" "$name (theme module)")
        done
    fi

    # One shipped theme is the active one, so asking would be a question with a
    # single answer.
    if [ "${#items[@]}" -eq 2 ]; then
        THEME="${items[0]}"

        return 0
    fi

    local choice

    if ! choice="$(form_run --title "Theme" --menu \
        "The theme the new tree boots with." 18 78 8 "${items[@]}")"; then
        return 0
    fi

    THEME="$choice"
}

form_database() {
    if [ -n "$DB" ]; then
        return 0
    fi

    local choice

    if ! choice="$(form_run --title "Database" --menu \
        "The engine the new tree stores its data in." 18 78 4 \
        sqlite "one SQLite file per module, under storage/data/" \
        pgsql "PostgreSQL, one schema per module (needs a DSN)" \
        mariadb "MariaDB, one database per module (needs a DSN and a prefix)")"; then
        return 0
    fi

    DB="$choice"

    if [ "$DB" != sqlite ]; then
        # The box opens on a full DSN rather than an empty one: an operator who
        # presses OK accepts a value instead of a blank that the validation
        # below would refuse after six more questions.
        local example="host=127.0.0.1;port=5432;dbname=nativa"

        if [ "$DB" = mariadb ]; then
            example="host=127.0.0.1;port=3306;dbname=nativa"
        fi

        DB_DSN="$(form_input "Database DSN" "$DB DSN, written into the new tree's storage/config/database.json" "${DB_DSN:-$example}")"
    fi

    if [ "$DB" = mariadb ]; then
        DB_PREFIX="$(form_input "Database prefix" "nativa" "$DB_PREFIX")"
    fi
}

# The profile's own default target, read from the commit the export reads.
# `--ref` is resolved later, so the form opens on the flag's value as given;
# an unreadable profile answers with nothing and `resolve_target` refuses with
# `--to` named.
profile_default_target() {
    git -C "$ROOT" show "$REF:$PROFILE/profile.json" 2>/dev/null | php -r '
        $profile = json_decode((string) stream_get_contents(STDIN), true);
        echo (string) ($profile["default_target"] ?? "");
    ' || true
}

# The installer's own default: a tree under `dist/`, named by the profile's
# slug, so a run without --to lands where the deployment artifact is uploaded
# from rather than beside the checkout. A profile without a slug keeps its
# `default_target`, which is the exporter's own fallback.
installer_default_target() {
    local slug

    slug="$(git -C "$ROOT" show "$REF:$PROFILE/profile.json" 2>/dev/null | php -r '
        $profile = json_decode((string) stream_get_contents(STDIN), true);
        echo (string) ($profile["slug"] ?? "");
    ' || true)"

    if [ -z "$slug" ]; then
        profile_default_target

        return 0
    fi

    printf 'dist/%s' "$slug"
}

# Where the new tree goes. The box opens on `--to` when it was given and on
# the installer's dist default otherwise, so an operator confirming the
# default types nothing, and one who has not read the profile still sees the
# path.
form_target() {
    if [ "$CHECK" = true ]; then
        return 0
    fi

    TARGET="$(form_input "Target directory" \
        "Where the new tree is written. The dist default is offered." \
        "${TARGET:-$(installer_default_target)}")"
}

# The six identity values the export writes into config/deploy.php, plus the
# address of the account the panel gets. Each box opens on the flag's value or
# on the default the plain prompt uses, and a cancelled box keeps it: the same
# rule `form_input` applies to every other question in this file.
#
# The operator password is NOT here. A box echoes what it holds, and the
# generated-password path has to print the value once; the hidden `read -s`
# below the form is the only place a secret is typed.
form_settings() {
    SITE_NAME="$(form_input "Site name" \
        "The name the new site renders." \
        "${SITE_NAME:-Nativa Kernel Sample}")"
    SITE_DESCRIPTION="$(form_input "Site description" \
        "One line for the meta description; empty keeps the seed." \
        "$SITE_DESCRIPTION")"
    TIMEZONE="$(form_input "Timezone" \
        "A PHP timezone, for example Europe/Bratislava." \
        "${TIMEZONE:-Europe/Bratislava}")"
    LOCALE="$(form_input "Locale" \
        "ll_CC, the locale the site boots with." \
        "${LOCALE:-sk_SK}")"
    ADMIN_EMAIL="$(form_input "Admin e-mail" \
        "Empty keeps the seeded address." \
        "$ADMIN_EMAIL")"
    MAIL_FROM="$(form_input "Mail sender" \
        "Empty keeps the seeded address." \
        "$MAIL_FROM")"

    if [ "$OPERATOR" = true ]; then
        OPERATOR_EMAIL="$(form_input "Operator e-mail" \
            "The account the new panel gets." \
            "${OPERATOR_EMAIL:-admin@example.test}")"
    fi
}

FORM_ACTIVE=false

# The two print modes export nothing, so they ask nothing: a box would collect
# an answer the run cannot use, and the flags already carry every value the
# printed overlay needs. One guard here is also what keeps the four questions
# below in a single flow instead of one grow-as-needed early return each.
if [ -t 0 ] && [ "$FORM" = true ] \
    && [ "$PRINT_PROFILE" = false ] && [ "$PRINT_COMMAND" = false ] \
    && dialog_tool; then
    FORM_ACTIVE=true
fi

# Where the new tree goes is the first answer the run needs, so the plain path
# asks it before it prints the module list.
if [ "$FORM_ACTIVE" = false ] && [ -t 0 ] && [ "$CHECK" != true ] \
    && [ "$PRINT_PROFILE" = false ] && [ "$PRINT_COMMAND" = false ]; then
    TARGET="$(prompt "Target directory" "${TARGET:-$(installer_default_target)}")"
fi

if [ "$FORM_ACTIVE" = true ]; then
    menu

    form_target

    if [ -z "$MODULES" ] && [ "$ALL" = false ] && [ "$NONE" = false ]; then
        form_modules
    fi

    if [ -z "$THEMES" ] && [ -z "$THEME" ]; then
        form_themes
    fi

    if [ -z "$THEME" ]; then
        form_theme
    fi

    form_settings
    form_database
elif [ -t 0 ] && [ "$PRINT_PROFILE" = false ] && [ "$PRINT_COMMAND" = false ] \
    && [ -z "$MODULES" ] && [ "$ALL" = false ] && [ "$NONE" = false ]; then
    menu

    echo
    echo "Modules (the closure is added automatically):"

    index=1
    for name in "${MODULE_NAMES[@]}"; do
        printf '  %2d) %s\n' "$index" "$name"
        index=$((index + 1))
    done

    echo "Themes:"
    index=1
    for name in "${THEME_NAMES[@]}"; do
        printf '  %2d) %s\n' "$index" "$name"
        index=$((index + 1))
    done

    answer="$(prompt "Modules (numbers or names, comma separated; empty = none)" "")"

    if [ -z "$answer" ]; then
        NONE=true
    else
        MODULES="$(resolve_module_choice "$answer")"
    fi
fi

# A shipped list already names its active theme (the first, unless --theme
# says otherwise), so the prompt only runs when no selection was made.
if [ "$FORM_ACTIVE" = false ] && [ -t 0 ] \
    && [ "$PRINT_PROFILE" = false ] && [ "$PRINT_COMMAND" = false ] \
    && [ -z "$THEME" ] && [ -z "$THEMES" ]; then
    if [ "${#THEME_NAMES[@]}" -eq 0 ]; then
        THEME="$(prompt "Theme (kernel)" kernel)"
    else
        echo
        echo "Themes: kernel, $(printf '%s, ' "${THEME_NAMES[@]}" | sed 's/, $//')"
        THEME="$(resolve_theme_choice "$(prompt "Theme (kernel or a name)" kernel)")"
    fi
fi

if [ -z "$THEME" ] && [ -n "$THEMES" ]; then
    THEME="${THEMES%%,*}"
fi

if [ -z "$THEME" ]; then
    THEME="kernel"
fi

# The form has answered by now; the flags were only the first chance to fail.
validate_database

# The identity is asked here only when the form did not ask it: a run with a
# dialog has already collected the six values and the operator address, and a
# second pass would be the same question twice.
if [ -t 0 ] && [ "$PRINT_PROFILE" = false ] && [ "$PRINT_COMMAND" = false ]; then
    if [ "$FORM_ACTIVE" = false ]; then
        SITE_NAME="$(prompt "Site name" "${SITE_NAME:-Nativa Kernel Sample}")"
        SITE_DESCRIPTION="$(prompt "Site description" "$SITE_DESCRIPTION")"
        TIMEZONE="$(prompt "Timezone" "${TIMEZONE:-Europe/Bratislava}")"
        ADMIN_EMAIL="$(prompt "Admin e-mail (empty to keep the seed)" "$ADMIN_EMAIL")"
        MAIL_FROM="$(prompt "Mail sender (empty to keep the seed)" "$MAIL_FROM")"
        LOCALE="$(prompt "Default locale" "${LOCALE:-sk_SK}")"

        if [ "$OPERATOR" = true ]; then
            OPERATOR_EMAIL="$(prompt "Operator e-mail" "${OPERATOR_EMAIL:-admin@example.test}")"
        fi
    fi

    # The account the panel gets. A blank password is not a credential: the
    # run generates one and prints it, so nothing default reaches the tree.
    # The password stays OUTSIDE the form branch: a dialog box echoes what it
    # holds, so the secret is typed in this hidden prompt on both paths.
    if [ "$OPERATOR" = true ] && [ -z "$OPERATOR_PASSWORD" ]; then
        read -r -s -p "Operator password (empty = one generated and printed): " OPERATOR_PASSWORD || true
        echo
    fi
fi

needs_installed_state() {
    if [ "$ALL" = true ] || [ -n "$MODULES" ]; then
        return 0
    fi

    if [ -n "$THEME" ] && [ "$THEME" != "kernel" ]; then
        return 0
    fi

    if [ -n "$SITE_NAME" ] || [ -n "$SITE_DESCRIPTION" ] || [ -n "$TIMEZONE" ]; then
        return 0
    fi

    if [ -n "$ADMIN_EMAIL" ] || [ -n "$MAIL_FROM" ] || [ -n "$LOCALE" ]; then
        return 0
    fi

    return 1
}

# Whether the profile at the ref is already authored for an installed tree.
# Its own `prune.txt` and `.gitignore` are its installed-state lists,
# so the kernel sample's extra pair is optional.
profile_installs_modules() {
    local installed

    installed="$(git -C "$ROOT" show "$REF_SHA:$PROFILE/profile.json" 2>/dev/null | php -r '
        $profile = json_decode((string) stream_get_contents(STDIN), true);

        echo is_array($profile) && true === ($profile["install_modules"] ?? false) ? "1" : "0";
    ' 2>/dev/null)" || installed=""

    printf '%s' "${installed:-0}"
}

step "Checking the catalogue index"
php "$ROOT/bin/build/module-catalogue.php" --check --root="$ROOT" >&2

REF_SHA="$(git -C "$ROOT" rev-parse --verify "$REF^{commit}")" || fail "cannot resolve --ref=$REF to a commit" 2

if ! cmp -s <(git -C "$ROOT" show "$REF_SHA:modules/catalogue.json") "$ROOT/modules/catalogue.json"; then
    fail "modules/catalogue.json at $REF differs from the working tree; commit the index or export the same state" 2
fi

# The installed-state lists the kernel sample adds for a chosen module set.
# Its `prune.txt` drops the material an installed suite reads, so an export
# that installs modules names the shorter lists instead.
# A profile authored for an installed tree already owns those lists
# as its own `prune.txt` and `.gitignore`, and the client profile is one.
# The exporter reads them when the named variants are absent.
if needs_installed_state && [ "$(profile_installs_modules)" != "1" ]; then
    for file in prune.installed.txt .gitignore.installed; do
        if ! git -C "$ROOT" cat-file -e "$REF_SHA:$PROFILE/$file" 2>/dev/null; then
            fail "the profile at $REF carries no $file; the installed state needs both files" 2
        fi
    done
fi

OVERLAY="$(mktemp "${TMPDIR:-/tmp}/nativa-install-overlay.XXXXXX")"

cleanup() {
    if [ "$PRINT_COMMAND" != true ]; then
        rm -f "$OVERLAY"
    fi
}
trap cleanup EXIT

ARGS=(--root="$ROOT" --explain)

if [ "$ALL" = true ]; then
    ARGS+=(--all)
fi

if [ "$NONE" = true ]; then
    ARGS+=(--none)
fi

if [ -n "$MODULES" ]; then
    ARGS+=(--modules="$MODULES")
fi

if [ -n "$THEMES" ]; then
    ARGS+=(--themes="$THEMES")
fi

ARGS+=(--theme="$THEME")

for pair in \
    "site-name:$SITE_NAME" \
    "site-description:$SITE_DESCRIPTION" \
    "timezone:$TIMEZONE" \
    "admin-email:$ADMIN_EMAIL" \
    "mail-from:$MAIL_FROM" \
    "locale:$LOCALE"; do
    key="${pair%%:*}"
    value="${pair#*:}"

    if [ -n "$value" ]; then
        ARGS+=("--$key=$value")
    fi
done

step "Resolving the module set"
php "$ROOT/bin/ops/sample-profile.php" "${ARGS[@]}" > "$OVERLAY"

MODULE_COUNT="$(php -r '
    $profile = json_decode((string) file_get_contents($argv[1]), true);
    echo is_array($profile["modules"] ?? null) ? count($profile["modules"]) : 0;
' "$OVERLAY")"

if [ "$PRINT_PROFILE" = true ]; then
    cat "$OVERLAY"
    exit 0
fi

# One target for the whole run: the flag, else the profile's default.
#
# The exporter applies the same fallback, which is why leaving TARGET empty here
# used to be invisible: the tree still landed at the profile's default, and the
# account step, guarded by `[ -n "$TARGET" ]`, skipped the tree the export had
# just written. Resolving once, before the exporter is built, is what keeps the
# write and the account on the same directory.
resolve_target() {
    if [ "$CHECK" = true ]; then
        return 0
    fi

    if [ -z "$TARGET" ]; then
        TARGET="$(installer_default_target)"

        if [ -z "$TARGET" ]; then
            fail "the profile names neither a slug nor a default_target; pass --to so the export has a tree" 2
        fi
    fi

    case "$TARGET" in
        /*) ;;
        *) TARGET="$ROOT/$TARGET" ;;
    esac
}

resolve_target

EXPORTER=("$ROOT/bin/build/export-core.sh" --profile "$PROFILE" --profile-overlay "$OVERLAY" --ref "$REF_SHA")

if [ -n "$TARGET" ]; then
    EXPORTER+=(--to "$TARGET")
fi

if [ "$FORCE" = true ]; then
    EXPORTER+=(--force)
fi

if [ "$CHECK" = true ]; then
    EXPORTER+=(--check)
fi

if [ "$PRINT_COMMAND" = true ]; then
    printf '%q ' "${EXPORTER[@]}"
    printf '\n'
    echo "overlay: $OVERLAY"
    exit 0
fi

if [ "$MODULE_COUNT" -eq 0 ]; then
    echo "    no module requested: the kernel-only tree is exported" >&2
else
    echo "    $MODULE_COUNT module(s) will be installed (closure included)" >&2
fi

if [ -n "$THEMES" ]; then
    echo "    themes: $THEMES (active: $THEME)" >&2
fi

if [ "$ASSETS" = true ] && [ "$CHECK" != true ]; then
    echo "    assets: the bundles for these themes and modules are built after the export" >&2
fi

if [ -n "$TARGET" ] && [ "$CHECK" != true ]; then
    echo "    target: $TARGET" >&2
fi

# The settings the export is about to write, printed before the confirmation
# so a client run is reviewable as one answer instead of six scrollback lines.
# A value that was left empty is not printed: the seed keeps it, and a line
# saying `site: ` would claim a setting nobody made.
if [ -n "$SITE_NAME" ]; then
    echo "    site: $SITE_NAME" >&2
fi

if [ -n "$LOCALE" ]; then
    echo "    locale: $LOCALE" >&2
fi

if [ -n "$TIMEZONE" ]; then
    echo "    timezone: $TIMEZONE" >&2
fi

if [ -n "$ADMIN_EMAIL" ]; then
    echo "    admin: $ADMIN_EMAIL" >&2
fi

if [ -n "$MAIL_FROM" ]; then
    echo "    mail from: $MAIL_FROM" >&2
fi

if [ "$OPERATOR" = true ] && [ "$CHECK" != true ]; then
    echo "    operator: ${OPERATOR_EMAIL:-admin@example.test} (password taken or generated)" >&2
fi

if [ -n "$DB" ]; then
    if [ "$DB" = sqlite ]; then
        echo "    database: sqlite (one file per module, under storage/data/)" >&2
    else
        echo "    database: $DB (written into the new tree's storage/config/database.json)" >&2
    fi
fi

if [ -t 0 ]; then
    answer="$(prompt "Export with this choice? (Y/n)" "Y")"

    case "$answer" in
        n|N|no|NO) echo "Nothing exported."; exit 0 ;;
    esac
fi

step "Running the exporter"
"${EXPORTER[@]}"

if [ -n "$DB" ] && [ "$CHECK" != true ]; then
    step "Recording the database engine in the new tree"
    php "$ROOT/bin/ops/sample-database.php" \
        --root="$TARGET" \
        --driver="$DB" \
        --dsn="$DB_DSN" \
        --prefix="$DB_PREFIX" \
        || fail "the new tree's database configuration was refused" 1
fi

# The bundles are built in the tree that will serve them, for the set that tree
# carries: `build-assets.sh` reads its themes and modules, so a sample that
# ships two themes does not install fourteen packages first. A kernel-only
# export has no Frontend to build, and `--check` runs the suite without them.
if [ "$ASSETS" = true ] && [ "$CHECK" != true ]; then
    if [ -d "$TARGET/Frontend/packages" ]; then
        step "Building the bundles for this tree"
        bash "$TARGET/bin/build/build-assets.sh" \
            || fail "$TARGET was exported but its bundles did not build; run bin/build/build-assets.sh there" 1
    else
        echo "    no Frontend/packages in this tree: its bundles are committed or not needed" >&2
    fi
fi

# The panel is behind a login and the export seeds no account, so a fresh tree
# answers 302 on every `/mark` path: the modules are installed and invisible.
# `user:operator` is the supported way to a first account and stays a command,
# because a migration that planted a password would ship one to production.
# The installer runs it here instead, with the password this run took or
# generated, so the new tree is enterable and carries no default credential.
# The guard reads the resolved tree, not the flag: a run that took the
# profile's default has a target and gets the same account step.
if [ "$OPERATOR" = true ] && [ "$CHECK" != true ] \
    && [ -d "$TARGET/src/Modules/Cardboard" ] && [ -d "$TARGET/src/Modules/Users" ]; then
    OPERATOR_EMAIL="${OPERATOR_EMAIL:-admin@example.test}"
    GENERATED=false

    if [ -z "$OPERATOR_PASSWORD" ]; then
        OPERATOR_PASSWORD="$(php -r 'echo bin2hex(random_bytes(12));')"
        GENERATED=true
    fi

    step "Creating the operator account the panel needs"
    ( cd "$TARGET" && php bin/nativa migrate ) \
        || fail "$TARGET was exported but did not migrate; run php bin/nativa migrate there" 1
    # Captured, not discarded: the command answers `created`, `updated` or
    # `unchanged`, and that answer is what tells a re-run apart from a new tree.
    OPERATOR_STATE="$( cd "$TARGET" && php bin/nativa user:operator \
        --email="$OPERATOR_EMAIL" --password="$OPERATOR_PASSWORD" )" \
        || fail "the operator account was refused; run php bin/nativa user:operator in $TARGET" 1

    echo "    ${OPERATOR_STATE:-user:operator: no state reported}" >&2
    echo "    users database: $TARGET/storage/data/users.db" >&2
    echo "    sign in at /login as $OPERATOR_EMAIL" >&2

    if [ "$GENERATED" = true ]; then
        echo "    generated password (shown once): $OPERATOR_PASSWORD" >&2
        echo "    change it after the first sign-in" >&2
    fi

    echo "    /mark/settings/modules lists every catalogued module and its state" >&2
elif [ "$OPERATOR" = true ] && [ "$CHECK" != true ]; then
    # Named, not silent: an account step that did nothing has a reason, and the
    # reason is the slice this tree does not carry.
    for slice in Cardboard Users; do
        if [ ! -d "$TARGET/src/Modules/$slice" ]; then
            echo "    no operator account: this tree carries no $slice slice" >&2
        fi
    done
fi
