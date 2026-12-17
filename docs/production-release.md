# Accounting production release

Release the backend, tenant UI and portal together. Record the tested commits and artifact checksums. The working branches are backend `dev`, frontend `multi-tenant` and portal `develop`. A checkout of remote branches omits local changes until they are committed and pushed.

## Before maintenance

- Build each React app in a clean directory with Node 24 and pnpm 12. Set the public `VITE_RECAPTCHA_SITE_KEY` for each host and `VITE_PRODUCTION_API_URL` on both apps to the HTTPS API origin. Override the portal's local development settings at build time. Publish one shared tenant login for all businesses. Confirm DNS and certificates for the login, portal and API. Retire old business sites after users sign out and resolve pending retries. Browser storage is isolated per origin. Run `pnpm install --frozen-lockfile`, `pnpm exec tsc -b`, `pnpm lint` and `pnpm build`. Publish only the resulting dist folders. Never put private keys in Vite settings.
- Install the backend with `composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction`, then `npm ci` and `npm run build`. Serve only public/. Keep the existing APP_KEY available to decrypt data and replay records. Preserve uploaded files.
- Set APP_ENV=production, APP_DEBUG=false, APP_URL to the HTTPS API origin, SESSION_SECURE_COOKIE=true and CORS_ALLOWED_ORIGINS to comma-separated exact HTTPS shared login and portal origins without trailing slashes. Check cookie domain and SameSite against the actual hosts. Use distinct session cookie names. Configure GOOGLE_CAPTCHA_SECRET_KEY and verify the registered browser domains. Use persistent database or Redis sessions and cache, and an asynchronous queue.
- Check all installed clients. Edits, deletes and cheque clear/cancel must include the original revision. Retry the same operation with its original Idempotency-Key. Refresh on 409 and require review before resubmitting. A missing revision returns 422. Verify browser writes send a trusted Origin. Native requests without Origin must omit cookies. Require compatible clients before reopening writes.

## Maintenance window

1. Pause traffic including mobile writes, scheduled jobs and workers after draining active jobs. Take coordinated backups of central and every tenant, storage and encrypted configuration. Verify restoration in isolation with representative totals and record counts. Retain previous artifacts. Check free space and rehearse index creation time on representative data.
2. Check the tenant registry against business links. Investigate unlinked tenants before running bulk migrations. Under the new release run the following in sequence, stopping on failures.

```sh
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan migrate --database=central --force
php artisan tenants:migrate --force
php artisan accounting:release-check
php artisan accounting:db-health
```

3. The release check verifies selected configuration values, migration history and the financial schema. It stops at the first failing database. The schema-only option skips configuration checks. Neither mode verifies live traffic or worker operation.
4. Restart supervised workers for the configured default queue and tenant-mail. Allow 300 seconds for provisioning with retry_after greater than the worker timeout (default 360 seconds for Redis/database). Ensure schedule:run runs every minute. Verify successful job processing, mail delivery, stalled approval recovery and DB health samples.
5. Restrict access to release testers first. Verify portal and tenant login, approval before access, staff switching between two businesses, restricted permissions, stale edits and duplicate retries on the supported clients. Verify single postings and correct ledger totals. Check database connections, rejected connections, errors and queue backlog before restoring public traffic.

## If a gate fails

Keep writes paused. Roll back all application artifacts together and rebuild caches. Preserve additive schema, financial_requests and revision columns. Down migrations discard replay history and revisions. If the prior code cannot safely use the upgraded schema, keep the service offline and reconcile any writes since backup before a coordinated restore. Never overwrite newer financial records with an older snapshot without reconciliation.
