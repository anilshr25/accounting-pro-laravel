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
cp "$tmp/migrate" "$tmp/migrate.hook"
bash -n "$tmp/migrate.hook"
for phase in verify workers; do
    cat "$tmp/common" "$tmp/$phase" >"$tmp/$phase.hook"
    bash -n "$tmp/$phase.hook"
done
cd "$RELEASE_DIR"
mkdir scripts
cp "$root/scripts/accounting-build-manifest.py" scripts/
echo portal >portal/index.html
echo tenant >frontend/index.html
echo original >frontend/app.js
export REAL_PHP="$(command -v php)" PROJECT_ROOT="$root"
cat >"$tmp/gate.php" <<'PHP'
<?php
require getenv('PROJECT_ROOT').'/vendor/autoload.php';
$app = new Illuminate\Foundation\Application(getcwd());
$command = new App\Console\Commands\DeployMigrate;
$command->setLaravel($app);
exit($command->run(
    new Symfony\Component\Console\Input\ArrayInput([]),
    new Symfony\Component\Console\Output\ConsoleOutput
));
PHP
cat >"$DEPLOY_PHP" <<'EOF'
#!/bin/bash
if [[ "$2" == accounting:deploy-migrate ]]; then
    exec "$REAL_PHP" "$(dirname "$0")/gate.php"
fi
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
printf '#!/bin/bash\nexit 0\n' >"$tmp/flock"
chmod +x "$tmp"/{php,flock}
approve() { python3 scripts/accounting-build-manifest.py >"$SHARED_DIR/accounting-approved-$sha"; }
reject() { if bash "$tmp/$1.hook"; then exit 1; fi; }
reject verify
reject workers
reject migrate >"$tmp/reason" 2>&1
grep -Fq "No valid approval found for commit $sha" "$tmp/reason"
grep -Fq 'successful backup restore test' "$tmp/reason"
grep -Fq 'one-time approval before retrying' "$tmp/reason"
approve
RELEASE_NAME=../unsafe reject migrate
DEPLOY_SHA=wrong reject migrate
python3 - "$tmp/migrate.hook" <<'PYLOCK'
import fcntl, os, subprocess, sys
with open(os.environ['SHARED_DIR']+'/.accounting-migration.lock', 'a') as lock:
    fcntl.flock(lock, fcntl.LOCK_EX)
    assert subprocess.run(['bash', sys.argv[1]]).returncode != 0
PYLOCK
gate="$SHARED_DIR/accounting-approved-$sha"
python3 -c 'import os,sys,time;os.utime(sys.argv[1],(time.time(),time.time()-3700))' "$gate"
reject migrate >"$tmp/reason" 2>&1
grep -Fq 'outside the one-hour window' "$tmp/reason"
[[ ! -e "$gate" ]]
approve
python3 -c 'import os,sys,time;os.utime(sys.argv[1],(time.time(),time.time()+600))' "$gate"
reject migrate
approve
mv "$gate" "$tmp/real-approval"
ln -s "$tmp/real-approval" "$gate"
reject migrate
unlink "$gate"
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
approve
reject migrate
unlink database/migrations/new.php
approve
echo modified >frontend/app.js
reject migrate >"$tmp/reason" 2>&1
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
approve
reject migrate
[[ -f "$gate" ]]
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
