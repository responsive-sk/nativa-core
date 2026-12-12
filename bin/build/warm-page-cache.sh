#!/usr/bin/env bash
# warm-page-cache.sh: prime the page cache after a deploy.
#
# Why it exists: the page cache is a file cache, so the first anonymous visitor
# after a deploy pays the full render. The deploy already knows the public
# paths; this script asks for them twice and reports whether each one is now a
# cache hit, so the first real visitor does not pay that cost.
#
# It is deliberately not part of the artifact or of `build-dist.sh`: the
# artifact's smoke server is not the production host, and a warm before the
# release is live warms the wrong machine.
#
# What it prints: the path, the HTTP status and the `X-Cache` value. A missing
# header is printed as MISS, because a form-bearing or otherwise non-cacheable
# page is allowed to skip the cache. An HTTP error fails the run; a MISS does
# not.
#
# Usage:
#   bin/build/warm-page-cache.sh https://nativa.ohniva-show.sk
#   bin/build/warm-page-cache.sh https://nativa.ohniva-show.sk / /blog /en
#
# The default paths are `/`, `/blog`, `/en` and `/en/blog`.
set -euo pipefail

usage() {
    printf 'usage: %s <base-url> [path ...]\n' "$(basename "$0")" >&2
}

command -v curl >/dev/null 2>&1 || {
    printf 'warm-page-cache: curl is required\n' >&2
    exit 2
}

if [ "$#" -lt 1 ]; then
    usage
    exit 2
fi

base="${1%/}"
shift

case "$base" in
    http://*|https://*) ;;
    *)
        printf 'warm-page-cache: base URL must start with http:// or https://\n' >&2
        exit 2
        ;;
esac

if [ "$#" -gt 0 ]; then
    paths=("$@")
else
    paths=(/ /blog /en /en/blog)
fi

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
failed=0

for path in "${paths[@]}"; do
    case "$path" in
        /*) ;;
        *) path="/$path" ;;
    esac

    url="${base}${path}"
    status=""

    # Ask twice: the first request stores a cold page, the second proves the
    # store worked. A page that is not cacheable stays MISS in both.
    for attempt in 1 2; do
        headers="$tmp/headers-$attempt"
        : > "$headers"

        if ! status="$(curl -sS -L --max-redirs 3 --max-time 15 \
            -o /dev/null -D "$headers" -w '%{http_code}' "$url")"; then
            printf 'FAIL %-24s curl failed on attempt %d\n' "$path" "$attempt" >&2
            failed=1
            status=""
            break
        fi

        if [ "$status" -ge 400 ]; then
            failed=1
            break
        fi
    done

    [ -n "$status" ] || continue

    cache="$(tr -d '\r' < "$headers" \
        | awk -F': *' 'tolower($1) == "x-cache" { print toupper($2); exit }')"
    cache="${cache:-MISS}"

    printf '%-28s %s  X-Cache: %s\n' "$path" "$status" "$cache"
done

exit "$failed"
