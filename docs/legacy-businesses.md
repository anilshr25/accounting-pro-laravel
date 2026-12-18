# Link existing tenants before the shared login release

Run from the reviewed backend candidate with the production central connection configured. The previous backend may lack the command and approval tables. Discovery only reads the registry. Use a private directory outside the web root.

```sh
php artisan accounting:link-legacy
php artisan accounting:link-legacy --export="$HOME/legacy-businesses.json"
```

The export creates a new file and refuses to overwrite one. Verify each tenant ID, domain, database, owner ID and staff membership against existing records. The proposed name comes from the domain. Correct names and fill each unique business contact email. Status defaults to inactive. Set active only for verified businesses authorized to resume access. If multiple domains exist, enter a verified domain belonging to the tenant. Missing or conflicting ownership requires separate investigation. Editing the file cannot override the recorded owner. Do not create replacement tenants.

```sh
php artisan accounting:link-legacy "$HOME/legacy-businesses.json"
```

Before applying, pause all writes and workers, verify central and tenant backups by restoring in isolation, and confirm the dry run reports the expected count. Stop on errors. Run before the registry preflight in the [release procedure](production-release.md).

```sh
php artisan accounting:link-legacy "$HOME/legacy-businesses.json" --apply &&
php artisan accounting:link-legacy &&
php artisan accounting:link-legacy "$HOME/legacy-businesses.json"
```

Expect zero remaining unlinked tenants and zero new links on replay. The transaction inserts into businesses and business_owners only. It does not provision databases or change tenant IDs, credentials, domains, staff permissions or financial records. Existing matching links are skipped. This command handles verified historical businesses only. New requests still require portal approval.

Complete the coordinated backend, tenant frontend and portal release. Verify authenticated admin business and approval lists, each owner's allowed businesses, staff restrictions, and pre/post record counts and ledger totals before reopening writes. The link command alone cannot install API routes or update client bundles.
