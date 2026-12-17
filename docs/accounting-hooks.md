# Accounting Pro production hooks

Use with [the release checklist](production-release.md). The console calls
`bash scripts/accounting-release.sh` from the candidate checkout with RELEASE_DIR,
CURRENT_DIR, RELEASE_NAME, SHARED_DIR and DEPLOY_PHP exported. Use Linux Bash,
flock, GNU stat, sha256sum, cmp, Git and the configured PHP executable.

| Saved hook | Argument | Scope |
| --- | --- | --- |
| Run database migrations | migrate | Before activation, once on the migration host |
| Optimize Laravel | verify | Before activation after migrations |
| Restart queues | workers | After activation on the live checkout |

This setup assumes the existing single RPRE server. Rework cache generation,
locking and receipt distribution before adding more targets. Do not skip the
migration stage or use an old frozen plan. Full releases require this script on
the production branch. Separate portal, tenant, environment-only and older
rollback jobs can bypass these checks. Freeze those jobs for coordinated changes.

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
reviewed Git commit. Run only after all the above checks pass.

```bash
(
  set -euo pipefail
  umask 077
  [[ "${BACKEND_SHA:?}" =~ ^[0-9a-f]{40}$ ]]
  shared=/var/www/html/production/accounting/shared
  approval=$(mktemp "$shared/.approval.XXXXXXXX")
  sha256sum portal/index.html frontend/index.html > "$approval"
  ln "$approval" "$shared/accounting-approved-$BACKEND_SHA"
  unlink "$approval"
)
```

Queue a fresh full deployment pinned to BACKEND_SHA within one hour. The
approval attests to manual checks. It binds the two entry pages and the Git
commit. Futech verifies the complete encrypted archive digests separately.
The hook consumes approval even on failure. Reconcile any partial migrations
and review backups before retrying. Never automatically migrate down or reopen
traffic on failure. Retain the release receipt for the verification stage.

## After activation

Keep public traffic paused. Restart supervised default and tenant-mail workers
using the active release. queue:restart signals workers but cannot start stopped
processes. Confirm Supervisor reports RUNNING, provisioning has 300 seconds,
and retry_after exceeds worker timeout. Restore the per-minute schedule:run
entry on exactly one host. Verify actual scheduler runs, health samples,
queue backlog, delivery and recovery. Run the restricted acceptance checks in
the release checklist before reopening writes. A 200 from /api/health-check
alone only confirms HTTP reachability.
