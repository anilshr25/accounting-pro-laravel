#!/usr/bin/env bash
set -euo pipefail
root=$PWD
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
export RELEASE_DIR="$tmp/release" SHARED_DIR="$tmp/shared" RELEASE_NAME=test CURRENT_DIR="$tmp/release"
export DEPLOY_PHP="$tmp/php" PATH="$tmp:$PATH" LOG="$tmp/log"
mkdir -p "$SHARED_DIR" "$RELEASE_DIR"/{portal,frontend}
for phase in common migrate verify workers; do
    awk -v heading="### $phase" '$0 == heading {found=1; next} found && /^```bash/ {body=1; next} body && /^```/ {exit} body {print}' "$root/docs/accounting-hooks.md" >"$tmp/$phase"
    test -s "$tmp/$phase"
done
for phase in migrate verify workers; do
    cat "$tmp/common" "$tmp/$phase" >"$tmp/$phase.hook"
    bash -n "$tmp/$phase.hook"
done
cd "$RELEASE_DIR"
mkdir scripts
cp "$root/scripts/accounting-build-manifest.py" scripts/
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
git add scripts database/migrations/approved.php
git -c user.name=Fixture -c user.email=test@example.invalid -c commit.gpgsign=false commit -qm fixture
sha=$(git rev-parse HEAD)
# Use a fixed past timestamp so stat cannot cross a second after the gate reads now.
printf '#!/bin/bash\necho $((%s - 3601 * ${EXPIRED:-0}))\n' "$(( $(date +%s) - 1 ))" >"$tmp/stat"
printf '#!/bin/bash\nexit ${FLOCK_FAIL:-0}\n' >"$tmp/flock"
chmod +x "$tmp"/{php,stat,flock}
approve() { python3 scripts/accounting-build-manifest.py >"$SHARED_DIR/accounting-approved-$sha"; }
reject() { if bash "$tmp/$1.hook"; then exit 1; fi; }
reject verify
reject workers
reject migrate 2>"$tmp/reason"
grep -Fq "No valid approval found for commit $sha" "$tmp/reason"
grep -Fq 'successful backup restore test' "$tmp/reason"
grep -Fq 'one-time approval before retrying' "$tmp/reason"
approve
DEPLOY_SHA=wrong reject migrate
FLOCK_FAIL=1 reject migrate
EXPIRED=1 reject migrate 2>"$tmp/reason"
grep -Fq 'outside the one-hour window' "$tmp/reason"
approve
mkdir -p database/schema config
for file in database/schema/tenant-schema.sql database/schema/central-schema.dump config/extra.php artisan; do
    echo unexpected >"$file"
    reject migrate
    unlink "$file"
    approve
done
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
reject migrate 2>"$tmp/reason"
grep -Fq 'portal or tenant build differs' "$tmp/reason"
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
bash "$tmp/migrate.hook"
grep -q 'artisan tenants:migrate --database=tenant --force' "$LOG"
reject workers
echo changed >frontend/app.js
reject verify
echo modified >frontend/app.js
bash "$tmp/verify.hook"
echo other >frontend/app.js
reject verify
echo modified >frontend/app.js
reject workers
MUTATE_AT=event:cache reject verify
echo modified >frontend/app.js
reject workers
bash "$tmp/verify.hook"
FAIL_AT=event:cache reject verify
reject workers
bash "$tmp/verify.hook"
CURRENT_DIR="$tmp" reject workers
FAIL_AT=accounting:db-health reject workers
MUTATE_AT=accounting:db-health reject workers
echo modified >frontend/app.js
if grep -q 'artisan queue:restart' "$LOG"; then exit 1; fi
bash "$tmp/workers.hook"
grep -q 'artisan queue:restart' "$LOG"
echo "Release gate tests passed"
