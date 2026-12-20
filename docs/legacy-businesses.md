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

## Select one login owner for several unlinked tenants

Keep the original owner IDs in the reviewed file. Verify the business behind each domain independently, especially when an API hostname differs from the business name. Specify each exact domain to consolidate. Leave independent businesses in the file and omit their domains from the options. For example, after confirming the accounting host belongs to T Mart, run the following from Bash or Zsh.

```bash
group=(
  --share-domain=tbrothers-api.royalpalmrealestate.com.np
  --share-domain=rcs-api.royalpalmrealestate.com.np
  --share-domain=accounting-api.royalpalmrealestate.com.np
)
php artisan accounting:link-legacy "$HOME/legacy-businesses.json" "${group[@]}"
```

Choose an existing owner ID from the selected group. Alternatively pass --shared-owner=ID using a verified numeric ID. Check the preview for all four names, statuses and login owners. Demo should retain its separate owner. The command checks the original owner evidence on every row and requires active login owners. Only the selected login owner receives the shared businesses. Other legacy accounts remain intact. Existing staff access is independent.

After the backup and maintenance steps above, repeat the same command with --apply, select the same ID and confirm the displayed mapping. Verification with the reviewed file must repeat the group options and owner selection. Discovery without a file should report zero unlinked tenants. This import never transfers already linked businesses.

## Import one existing domain

Use the exact old hostname, without protocol or path. This limits discovery and export to a single unlinked tenant. Review the generated file as above before the dry run.

```sh
php artisan accounting:link-legacy --domain=shop.example.test --export="$HOME/shop.json"
# Review the file, fill the business email and verify status and owner.
php artisan accounting:link-legacy "$HOME/shop.json"
# Only after checking backups and pausing writes
php artisan accounting:link-legacy "$HOME/shop.json" --apply
```

For shared ownership use the full group export instead of applying separate files. The console inserts business and owner links without creating a tenant. Portal Add Business queues a new tenant with a fresh ID and database. Wait for the provisioning worker to finish, then assign the owner. Do not use Add Business to import existing data.
