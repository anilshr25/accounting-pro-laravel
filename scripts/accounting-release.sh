#!/usr/bin/env bash
set -euo pipefail
cd "${RELEASE_DIR:?}"
php_bin="${DEPLOY_PHP:?}"
shared="${SHARED_DIR:?}"
fail() { printf '%s\n' "$1" >&2; exit 1; }
artisan() {
    printf '[accounting] %s\n' "$1"
    "$php_bin" artisan "$@" --no-interaction
}
receipt="$shared/.accounting-migrated-${RELEASE_NAME:?}"
[[ "$RELEASE_NAME" =~ ^[A-Za-z0-9._-]+$ ]] || fail "Invalid release name."
check_release() {
    artisan accounting:release-check "$@" \
        --api-origin=https://accounting-api.royalpalmrealestate.com.np \
        --origin=https://accounting.royalpalmrealestate.com.np \
        --origin=https://tenant.royalpalmrealestate.com.np
}
case "${1:-}" in
    migrate)
        exec 9>"$shared/.accounting-migration.lock"
        flock -n 9 || fail "Another Accounting migration is running."
        for site in portal frontend; do
            [[ -s "$site/index.html" && ! -L "$site" && ! -L "$site/index.html" ]] || fail "Missing release-local $site build."
        done
        sha=$(git rev-parse --verify HEAD)
        [[ ! -e "$receipt" && ! -L "$receipt" ]] || fail "Release already migrated."
        gate="$shared/accounting-approved-$sha"
        [[ -f "$gate" && ! -L "$gate" ]] || fail "Missing maintenance and verified restore approval for $sha."
        # Consume before any writes. A failed attempt requires fresh operator review.
        claimed=$(mktemp -d "$shared/.accounting-attempt.XXXXXXXX")
        mv "$gate" "$claimed/approval"
        [[ -f "$claimed/approval" && ! -L "$claimed/approval" ]] || fail "Invalid approval."
        now=$(date +%s)
        stamp=$(stat -c %Y "$claimed/approval")
        ((stamp <= now && now - stamp <= 3600)) || fail "Maintenance approval expired."
        sha256sum portal/index.html frontend/index.html | cmp -s - "$claimed/approval" || fail "Builds differ from the approved pair."
        artisan config:cache
        artisan route:cache
        artisan view:cache
        check_release --preflight
        artisan accounting:db-health
        artisan migrate --database=central --force --isolated=1
        artisan tenants:migrate --force
        check_release
        artisan accounting:db-health
        (set -C; printf '%s\n' "$sha" > "$receipt")
        ;;
    verify)
        [[ -f "$receipt" && ! -L "$receipt" ]] || fail "Missing migration receipt."
        git rev-parse --verify HEAD | cmp -s - "$receipt" || fail "Migration receipt mismatch."
        artisan event:cache
        check_release
        artisan accounting:db-health
        ;;
    workers)
        [[ "$(realpath "${CURRENT_DIR:?}")" == "$(pwd -P)" ]] || fail "Active release mismatch."
        artisan queue:restart
        artisan accounting:db-health
        ;;
    *) fail "Expected migrate, verify or workers." ;;
esac
