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
echo original >frontend/app.js
cat >"$DEPLOY_PHP" <<'EOF'
#!/bin/bash
echo "$*" >>"$LOG"
if [[ "$2" == accounting:db-health && -n "${PRESSURE_AFTER_CENTRAL:-}" ]] && grep -q -- '--central-only' "$LOG"; then exit 1; fi
if [[ "$2" == "${MUTATE_AT:-}" ]]; then echo unexpected >frontend/app.js; fi
[[ "$2" != "${FAIL_AT:-}" && "$*" != *"${FAIL_FLAG:-__never__}"* ]]
EOF
git init -q
mkdir -p database/migrations
echo reviewed >database/migrations/approved.php
git add database/migrations/approved.php
git -c user.name=Fixture -c user.email=test@example.invalid -c commit.gpgsign=false commit -qm fixture
sha=$(git rev-parse HEAD)
# Use a fixed past timestamp so stat cannot cross a second after the gate reads now.
printf '#!/bin/bash\necho %s\n' "$(( $(date +%s) - 1 ))" >"$tmp/stat"
printf '#!/bin/bash\nexit 0\n' >"$tmp/flock"
chmod +x "$tmp"/{php,stat,flock}
approve() { python3 "$(dirname "$script")/accounting-build-manifest.py" >"$SHARED_DIR/accounting-approved-$sha"; }
reject() { if bash "$script" "$1"; then exit 1; fi; }
reject verify
reject workers
reject migrate
approve
echo altered >database/migrations/approved.php
reject migrate
echo reviewed >database/migrations/approved.php
approve
echo unreviewed >database/migrations/new.php
reject migrate
echo database/migrations/new.php >>.git/info/exclude
reject migrate
unlink database/migrations/new.php
approve
echo modified >frontend/app.js
reject migrate
approve
ln -s app.js frontend/link
reject migrate
unlink frontend/link
reject migrate
approve
echo stale >>frontend/index.html
reject migrate
[[ ! -e "$LOG" ]]
approve
MUTATE_AT=accounting:db-health reject migrate
echo modified >frontend/app.js
approve
FAIL_AT=accounting:release-check reject migrate
! grep -q 'artisan migrate ' "$LOG" || exit 1
reject migrate
approve
FAIL_FLAG=--central-only reject migrate
: >"$LOG"
approve
PRESSURE_AFTER_CENTRAL=1 reject migrate
grep -q -- '--central-only' "$LOG"
reject verify
if grep -q 'artisan tenants:migrate' "$LOG"; then exit 1; fi
approve
FAIL_AT=tenants:migrate reject migrate
grep -q 'migrate --database=central --force --isolated=1' "$LOG"
reject verify
approve
bash "$script" migrate
grep -q 'artisan tenants:migrate --database=tenant --force' "$LOG"
reject workers
echo changed >frontend/app.js
reject verify
echo modified >frontend/app.js
bash "$script" verify
echo other >frontend/app.js
reject verify
echo modified >frontend/app.js
reject workers
MUTATE_AT=event:cache reject verify
echo modified >frontend/app.js
reject workers
bash "$script" verify
FAIL_AT=event:cache reject verify
reject workers
bash "$script" verify
CURRENT_DIR="$tmp" reject workers
FAIL_AT=accounting:db-health reject workers
MUTATE_AT=accounting:db-health reject workers
echo modified >frontend/app.js
if grep -q 'artisan queue:restart' "$LOG"; then exit 1; fi
bash "$script" workers
grep -q 'artisan queue:restart' "$LOG"
echo "Release gate tests passed"
