# Accounting Pro production hooks

Use with [the release checklist](production-release.md). Use the four required
Futech Deploy hooks below with one attempt and stop on failure. Prepend the common block to each phase. Futech supplies RELEASE_DIR,
CURRENT_DIR, RELEASE_NAME, SHARED_DIR and DEPLOY_PHP. Use Linux Bash, PHP file locking,
Python 3.8+, cmp, Git and the configured PHP executable. Sync both
builds into the candidate before the migration hook. Do not add a second migrate
command or a cache clear between phases.

| Saved hook | Phase | Scope |
| --- | --- | --- |
| Run database migrations | migrate | Before activation, once on the migration host |
| Optimize Laravel | verify | Before activation after migrations |
| Verify candidate release | candidate | Before activation, after Optimize Laravel, position 65 |
| Restart queues | workers | After activation on the live checkout |

This setup assumes the existing single RPRE server. Rework cache generation,
locking and receipt distribution before adding more targets. Do not skip the
migration stage or use an old frozen plan. Full releases require the Artisan checks and fingerprint utility on
the production branch. Separate portal, tenant, environment-only and older
rollback jobs can bypass these checks. Freeze those jobs for coordinated changes.

## Source and health checks

Keep the candidate checkout clean. The gate checks tracked changes and extra
files, including ignored files, in migration, schema, seeder and application
source paths. Laravel can load a schema dump before applying migrations.
Production tenant migrations reject custom schema paths and graceful error
handling. Set DB_CONNECTION_WARNING_PERCENT to a whole number from 1 to 100
without a percent sign or leading zeros. Rebuild cached configuration after changes.

## Migration targets

This deployment uses one MySQL endpoint. Tenant connections inherit the central
template. The registry may supply a distinct schema name and per-tenant username
and password. Check legacy records for other connection overrides before release.
Use distinct non-system schema names of up to 64 letters, digits, underscores or
hyphens. Resolve exceptions against the approved business mapping before retrying.
Do not rename live databases automatically.

Keep tracked backend application, configuration, route, migration and fingerprint
utility files identical to the pinned commit. Remove unexpected migration files
by rebuilding a clean candidate. Even ignored migration files block approval.
Production tenants:migrate accepts the configured tenant connection and directory.
Do not pass a custom --path or redirect --database to central.

Scheduled and manual MySQL checks share a 60-second sampling lock. An overlapping
sample fails the hook without changing the baseline. Confirm the other check has
finished and review the release state before retrying.

Preflight connects to each registered schema through the direct write connection.
The production migration event repeats the selected schema check before tenant
DDL. After central migrations the hook checks migration history, tenant targets,
database pressure and build fingerprints again before migrating any tenant.
If this phase fails, central changes may already be committed. Keep traffic paused
and follow the recovery checklist.

## One-use approval

Pause traffic and mobile writes, drain workers, stop processing and scheduling,
verify backups and rehearse recovery as described in the checklist. Confirm
both browser builds target the shared production API and both hosts are allowed
by CAPTCHA. Check queue timeouts and free space. Record a backup reference,
restore evidence, the exact backend commit, both UI commits and both encrypted
archive SHA-256 values. Verify those archives against their manifests, then
place their extracted contents under portal/ and frontend/ in a private
review directory outside the web root. Compare the builds to the tested pair.

On RPRE as the deploy user, from that directory, set BACKEND_SHA to the full
reviewed Git commit and MANIFEST_TOOL to the absolute path of
`scripts/accounting-build-manifest.py` from that reviewed commit. Run only after all the above checks pass.

```bash
(
  set -euo pipefail
  umask 077
  [[ "${BACKEND_SHA:?}" =~ ^[0-9a-f]{40}$ ]]
  shared=/var/www/html/production/accounting/shared
  approval=$(mktemp "$shared/.approval.XXXXXXXX")
  python3 "${MANIFEST_TOOL:?}" > "$approval"
  ln "$approval" "$shared/accounting-approved-$BACKEND_SHA"
  unlink "$approval"
)
```

Queue a fresh full deployment pinned to BACKEND_SHA within one hour. The
approval attests to manual checks. It binds the paths and contents of both extracted builds and the Git
commit. Futech verifies the complete encrypted archive digests separately.
Once claimed, approval is consumed even on failure. Reconcile any partial migrations
and review backups before retrying. Never automatically migrate down or reopen
traffic on failure. Retain the migration and verification receipts through activation. The worker
hook requires successful verification of the same release, commit and builds.
Regenerate any earlier HTML-only approvals after reviewing both full builds.

## After activation

Keep public traffic paused. Restart supervised default and tenant-mail workers
using the active release. queue:restart signals workers but cannot start stopped
processes. Confirm Supervisor reports RUNNING, provisioning has 300 seconds,
and retry_after exceeds worker timeout. Restore the per-minute schedule:run
entry on exactly one host. Verify actual scheduler runs, health samples,
queue backlog, delivery and recovery. Run the restricted acceptance checks in
the release checklist before reopening writes. A 200 from /api/health-check
alone only confirms HTTP reachability.

## Futech hook bodies

Install these together only when the production branch contains all four commands.
Keep the shared environment, Composer, frontend build, managed asset validation
and environment snapshot steps in place. Keep the candidate check mandatory
for full deployments. The common block checks source integrity before Laravel boots.

### common

```bash
set -euo pipefail
cd "${RELEASE_DIR:?}"
[[ -d .git && ! -L .git ]] || { echo "Missing Git checkout." >&2; exit 1; }
export CURRENT_DIR RELEASE_DIR SHARED_DIR RELEASE_NAME DEPLOY_PHP DEPLOY_SHA
# Verify the checkout before loading Laravel.
sha=$(git rev-parse --verify HEAD)
DEPLOY_SHA=${DEPLOY_SHA:-$sha}
[[ "$DEPLOY_SHA" == "$sha" ]] || { echo "Unexpected release commit." >&2; exit 1; }
changes=$(git status --porcelain --ignored --untracked-files=all -- \
    artisan composer.json composer.lock public/index.php database/{migrations,schema,seeders} \
    app config routes bootstrap/{app,providers}.php scripts/accounting-build-manifest.py)
[[ -z "$changes" ]] || { echo "Release sources differ from the approved commit." >&2; exit 1; }
```

### migrate

```bash
"${DEPLOY_PHP:?}" artisan accounting:deploy-migrate --no-interaction
```

### verify

```bash
"${DEPLOY_PHP:?}" artisan accounting:deploy-verify --no-interaction
```

### candidate

```bash
"${DEPLOY_PHP:?}" artisan accounting:deploy-candidate --no-interaction
```

### workers

```bash
"${DEPLOY_PHP:?}" artisan accounting:deploy-workers --no-interaction
```
