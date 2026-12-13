#!/usr/bin/env bash
# =============================================================================
# dev-bootstrap.sh — make a checkout ready for `make dev`.
# =============================================================================
# Why it exists: `php bin/nativa migrate` on its own leaves a client site with the
# kernel's defaults. Measured 2026-11-30 on a fresh nativa-ohniva-show checkout:
# menu_items carried three stock rows (Domov, Články, Mark) instead of the site
# menu, and forms carried the contact form only instead of the five the seed
# defines. The pages still answered 200, so nothing looked broken; the order
# section of every show page was simply empty, because `{{form:<slug>}}` of a
# form that does not exist expands to an empty string by design.
#
# The seed is applied only to a site that has never had it. The marker is the
# first menu row the seed names, read from the seed itself and never spelled
# here; a site that has it is already initialised and this script does nothing.
#
# `--force` is the import's overwrite mode, so it is used only while the site
# holds no operator data: no form submission and no reservation. A site with
# either is left untouched and pointed at the documented command, because
# re-seeding a live site would replace menu and form rows an operator edited.
#
# Usage: bin/build/dev-bootstrap.sh
#        (called by `make dev`; safe to run by hand on an initialised site)
# =============================================================================

set -euo pipefail

cd "$(dirname "$0")/../.."

PHP="${PHP:-php}"
SEED="config/seed"

if [ ! -f "$SEED/manifest.json" ]; then
    echo "dev-bootstrap: no $SEED in this tree, nothing to seed"
    exit 0
fi

# Read the marker row out of the seed's own snapshot: the manifest names the
# database file and its first table, the snapshot names the row. Nothing here
# is a second copy of a seed fact.
#
# The witness is `config` when the seed carries it, because that database holds
# the menu the seed is named after. A seed that ships only another database,
# as the client port does with its decks, still has to be imported: leaving the
# loop used to answer "seeded" and the site stayed empty.
marker="$($PHP -r '
$dir  = $argv[1];
$root = $argv[2];
$manifest = json_decode((string) file_get_contents($dir . "/manifest.json"), true);
$database = null;

foreach ($manifest["databases"] ?? [] as $candidate) {
    if ([] === ($candidate["tables"] ?? [])) {
        continue;
    }

    if ("config" === $candidate["name"]) {
        $database = $candidate;
        break;
    }

    $database ??= $candidate;
}

if (null === $database) {
    echo "unseeded";
    exit(0);
}

$table = $database["tables"][0]["name"];
$line  = (string) strtok((string) file_get_contents($dir . "/" . $database["file"]), "\n");
$row   = json_decode($line, true);
$id    = $row["id"] ?? null;
$file  = $root . "/storage/data/" . $database["name"] . ".db";

if (null === $id || !is_file($file)) {
    echo "unseeded";
    exit(0);
}

$pdo  = new PDO("sqlite:" . $file);
$stmt = $pdo->prepare("SELECT COUNT(*) FROM " . $table . " WHERE id = ?");
$stmt->execute([$id]);

echo $stmt->fetchColumn() > 0 ? "seeded" : "unseeded";
' "$SEED" "$PWD")"

if [ "$marker" = "seeded" ]; then
    echo "dev-bootstrap: the site is already seeded"
    exit 0
fi

# Operator data is the line the seed may not cross: a first reservation or
# submission means the DBs are no longer a fresh install.
data="$($PHP -r '
$root  = $argv[1];
$found = "clean";

foreach ([["forms", "form_submissions"], ["reservations", "reservations"]] as [$db, $table]) {
    $file = $root . "/storage/data/" . $db . ".db";

    if (!is_file($file)) {
        continue;
    }

    $pdo = new PDO("sqlite:" . $file);

    try {
        if ($pdo->query("SELECT COUNT(*) FROM " . $table)->fetchColumn() > 0) {
            $found = "present";
        }
    } catch (PDOException $exception) {
        // A table this checkout has never migrated is not operator data.
    }
}

echo $found;
' "$PWD")"

if [ "$data" = "present" ]; then
    echo "dev-bootstrap: the site has a submission or a reservation, so the seed is not forced" >&2
    echo "dev-bootstrap: if the menu or a form is missing, run: php bin/nativa db:import $SEED" >&2
    exit 0
fi

echo "dev-bootstrap: seeding a fresh site from $SEED"

$PHP bin/nativa migrate
$PHP bin/nativa db:import "$SEED" --force

# The deploy profile is the other half of "it looks like the site": a migrated
# artifact comes up on kernel defaults unless config/deploy.php is applied. A
# tree without the Settings module keeps the defaults and says so, exactly as
# build-dist.sh does.
if [ -f config/deploy.php ]; then
    if $PHP bin/nativa module:list 2>/dev/null | sed -n 's/^Installed ([0-9]*): //p' | tr ',' '\n' | sed 's/^ *//' | grep -qx 'Settings'; then
        $PHP bin/nativa settings:profile
    else
        echo "dev-bootstrap: config/deploy.php exists but Settings is not installed; kernel defaults kept"
    fi
fi

echo "dev-bootstrap: done"
