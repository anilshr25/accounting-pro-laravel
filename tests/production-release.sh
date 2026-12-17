#!/usr/bin/env bash
set -euo pipefail
script="$(pwd)/scripts/accounting-release.sh"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
export RELEASE_DIR="$tmp/release" SHARED_DIR="$tmp/shared" RELEASE_NAME=test CURRENT_DIR="$tmp/release"
export DEPLOY_PHP="$tmp/php" PATH="$tmp:$PATH" LOG="$tmp/log"
mkdir -p "$SHARED_DIR" "$RELEASE_DIR"/{portal,frontend}
cd "$RELEASE_DIR"
echo portal >portal/index.html
echo tenant >frontend/index.html
cat >"$DEPLOY_PHP" <<'EOF'
#!/bin/bash
echo "$*" >>"$LOG"
[[ "$2" != "${FAIL_AT:-}" ]]
EOF
printf '#!/bin/bash\necho abc123\n' >"$tmp/git"
printf '#!/bin/bash\ndate +%%s\n' >"$tmp/stat"
printf '#!/bin/bash\nexit 0\n' >"$tmp/flock"
chmod +x "$tmp"/{php,git,stat,flock}
approve() { sha256sum portal/index.html frontend/index.html >"$SHARED_DIR/accounting-approved-abc123"; }
reject() { if bash "$script" "$1"; then exit 1; fi; }
reject verify
reject migrate
approve
echo stale >>frontend/index.html
reject migrate
[[ ! -e "$LOG" ]]
approve
FAIL_AT=accounting:release-check reject migrate
! grep -q 'artisan migrate ' "$LOG" || exit 1
reject migrate
approve
FAIL_AT=tenants:migrate reject migrate
grep -q 'migrate --database=central --force --isolated=1' "$LOG"
reject verify
approve
bash "$script" migrate
bash "$script" verify
bash "$script" workers
grep -q 'artisan queue:restart' "$LOG"
echo "Release gate tests passed"
