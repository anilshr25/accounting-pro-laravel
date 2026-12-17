#!/usr/bin/env bash
set -euo pipefail
manifest="$(cd "$(dirname "$0")" && pwd -P)/accounting-build-manifest.py"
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
verified="$shared/.accounting-verified-$RELEASE_NAME"
exec 9>>"$shared/.accounting-migration.lock"
flock -n 9 || fail "Another Accounting release step is running."
sha=$(git rev-parse --verify HEAD)
check_sources() {
    local extra
    git diff --quiet "$sha" -- database/migrations app config routes bootstrap/app.php bootstrap/providers.php \
        scripts/accounting-release.sh scripts/accounting-build-manifest.py \
        || fail "Release sources differ from the approved commit."
    extra=$(git ls-files --others -- database/migrations)
    [[ -z "$extra" ]] || fail "Untracked migration files in candidate release."
}
fingerprint() {
    check_sources
    builds=$(python3 "$manifest")
    [[ -n "$builds" ]] || fail "Missing build fingerprints."
}
check_unchanged() {
    local latest
    check_sources
    latest=$(python3 "$manifest")
    [[ "$latest" == "$builds" && "$(git rev-parse --verify HEAD)" == "$sha" ]] || fail "Release changed during checks."
}
identity() {
    printf '%s\n' "$RELEASE_NAME" "$sha" "$builds"
}
require_receipt() {
    [[ -f "$1" && ! -L "$1" ]] || fail "Missing release receipt."
    identity | cmp -s - "$1" || fail "Release or build mismatch."
}
case "${1:-}" in
    migrate)
        [[ ! -e "$receipt" && ! -L "$receipt" && ! -e "$verified" && ! -L "$verified" ]] || fail "Release already migrated."
        gate="$shared/accounting-approved-$sha"
        [[ -f "$gate" && ! -L "$gate" ]] || fail "Missing maintenance and verified restore approval for $sha."
        # Consume before any writes. A failed attempt requires fresh operator review.
        claimed=$(mktemp -d "$shared/.accounting-attempt.XXXXXXXX")
        mv "$gate" "$claimed/approval"
        [[ -f "$claimed/approval" && ! -L "$claimed/approval" ]] || fail "Invalid approval."
        fingerprint
        now=$(date +%s)
        stamp=$(stat -c %Y "$claimed/approval")
        ((stamp <= now && now - stamp <= 3600)) || fail "Maintenance approval expired."
        printf '%s\n' "$builds" | cmp -s - "$claimed/approval" || fail "Builds differ from the approved pair."
        artisan config:cache
        artisan route:cache
        artisan view:cache
        check_release --preflight
        artisan accounting:db-health
        check_unchanged
        artisan migrate --database=central --force --isolated=1
        check_release --central-only
        artisan accounting:db-health
        check_unchanged
        artisan tenants:migrate --database=tenant --force
        check_release
        artisan accounting:db-health
        check_unchanged
        (set -C; identity > "$receipt")
        ;;
    verify)
        if [[ -e "$verified" || -L "$verified" ]]; then
            [[ -f "$verified" && ! -L "$verified" ]] || fail "Invalid verification receipt."
            unlink "$verified"
        fi
        fingerprint
        require_receipt "$receipt"
        artisan event:cache
        check_release
        artisan accounting:db-health
        check_unchanged
        (set -C; identity > "$verified")
        ;;
    workers)
        fingerprint
        require_receipt "$receipt"
        require_receipt "$verified"
        [[ "$(realpath "${CURRENT_DIR:?}")" == "$(pwd -P)" ]] || fail "Active release mismatch."
        artisan accounting:db-health
        check_unchanged
        [[ "$(realpath "${CURRENT_DIR:?}")" == "$(pwd -P)" ]] || fail "Active release changed."
        artisan queue:restart
        ;;
    *) fail "Expected migrate, verify or workers." ;;
esac
