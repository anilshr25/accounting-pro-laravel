# Tenant database connections

The application uses one central connection and a temporary tenant connection for an active business request. Legacy DB_CONNECTION=mysql resolves to central. Keep the database session, cache, cache lock and queue connection overrides unset or set to central. Tenant middleware ends tenancy even when the handler throws. Finish tenant queries before returning a streamed response. Queue workers clear residual context before fetching another job.

DB_CONNECT_TIMEOUT defaults to 5 seconds. It controls connection setup only. Leave PDO persistence disabled.

## Capacity and monitoring

Budget up to two database sessions per simultaneous tenant request on each application host. Add queue workers, scheduled jobs, provisioning, other database clients and administrative headroom. Use the lower of server and applicable account limits. Measure under representative peak load before increasing worker counts.

Run `php artisan accounting:db-health` for a JSON snapshot. The Laravel schedule runs the command every minute when the scheduler is active. Use a single scheduler or equivalent host timer. The command logs a warning and exits with status 1 at DB_CONNECTION_WARNING_PERCENT (default 80) or on a rise in capacity rejections between cached samples. The first sample establishes the baseline. The high-water mark and aborted connections are cumulative. Configure external checks for scheduler failure, complete outages and separate proxy or tenant hosts. Reload configuration and restart long-lived workers after configuration changes.

## Optional ProxySQL routing

Direct connections are the default. For a controlled rollout, configure a private ProxySQL endpoint with multiplexing enabled and a bounded backend connection count. Create separate users with only the required privileges for their own schema on MySQL and the proxy. Verify transactions, cross-schema denial and business writes before enabling a production mapping. Never assign central or provisioning credentials to the proxy.

Set TENANT_POOL_HOST and TENANT_POOL_PORT (defaults 127.0.0.1 and 16033). Set TENANT_POOL_ACCOUNTS_FILE to an absolute path outside the repository and web root, readable only by the service account. Use a JSON object keyed by exact database name.

~~~json
{"tenant_<uuid>":{"username":"<schema-specific-user>","password":"<secret>"}}
~~~

Add a mapping separately after provisioning each business. Replace the file atomically. Unlisted schemas continue using direct connections. Malformed files, invalid mapped credentials and proxy failures do not trigger a direct retry for mapped schemas. Queue jobs and schema migrations stay direct. Unset TENANT_POOL_ACCOUNTS_FILE and reload configuration to disable routing.

## Local observations

Twelve synchronized Laravel CLI processes each alternated between two businesses for 20 requests. Each checked the selected database and allowed and denied permissions, then paginated daybooks or ledgers. The timed portion excludes application boot and HTTP transport. Global MySQL connection deltas include worker setup and other clients.

| Path | New connections | Peak connected | Median ms | p95 ms |
| --- | ---: | ---: | ---: | ---: |
| Before | 732 | 39 | 10.31 | 48.35 |
| Direct after cleanup | 492 | 27 | 9.20 | 38.82 |
| Temporary Docker ProxySQL, read only | 262 | 27 | 20.92 | 36.59 |

The direct 16-worker run completed 320 requests with 35 peak connections and returned to 3. These short runs used nearly empty financial tables and cannot establish production capacity. Repeat with representative data, mixed writes and sustained concurrency before selecting a pool size.

## Large local report benchmark

Two temporary schemas each contained 100,000 daybook rows, 100,000 payments and 100,000 ledger rows distributed over 365 dates. The harness verified the original business mapping, redirected report reads to the matching synthetic schema and checked the returned business marker. The original business data stayed separate.

| Workers and workload | Requests | Median ms | p95 ms | Peak sessions |
| --- | ---: | ---: | ---: | ---: |
| 24 staff processes before indexing | 144 | 163.49 | 246.92 | 52 |
| 24 staff processes after indexing and date filter change | 144 | 24.97 | 111.36 | 51 |
| 32 staff processes after changes | 1,280 | 19.13 | 158.41 | 65 |
| 16 owner and 16 staff processes after changes | 1,280 | 18.90 | 138.57 | 67 |

MySQL selected daily_ledger, daily_entries and daily_payments on both copies. The mixed test verified 273 matching records and a 25-row page per request. It returned to three connections with zero capacity rejections. These are short, read-only CLI runs. They exclude web server overhead, write contention and sustained peak traffic. The tenant migration adds eight indexes, which require storage and add work on writes. Check available disk space and schedule index creation during low traffic on large installations.

## Concurrent payment HTTP test

The local PHP development server handled loopback HTTP requests through Laravel's web routes. A temporary harness initialized test owner sessions, selected each approved business and redirected its tenant connection to a separate synthetic schema. Each copy started with 100,000 rows each in payments, ledgers and daybooks. No production traffic or live payments were involved. The test used file sessions, array cache, one customer per business, distinct transaction IDs and a 120 ms pause between requests per client. It bypassed interactive login. It did not use the production web server or proxy.

Before the fix, the 12-client trial returned 229 successful responses but two incorrect running balances per business. Payment writers now lock the party before reading its balance, use an ordered index for new entries and roll back when ledger posting fails. Edits, backdating and deletion recalculate affected balances. The new index is in the tenant migration ending in index_party_ledger_order.

| Clients | Duration | HTTP responses | Payment posts | Median ms | p95 ms | Peak sampled MySQL connections |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| 24 | 120.4 s | 5,009 | 3,340 | 451 | 550 | 30 |
| 32 | 30.5 s | 1,277 | 851 | 619 | 790 | 33 |

All responses were HTTP 200. Both runs reconciled transaction IDs, payment amounts, ledger references and every running balance. There were no new connection capacity rejections or increments in the MySQL slow query counter. Global InnoDB row lock counters recorded 1,769 waits totaling 43,993 ms and 525 waits totaling 24,361 ms respectively. These are cumulative wait times across sessions. The higher concurrency run overlapped PHPUnit. Both runs achieved about 42 requests per second. Increasing server connections alone is unlikely to help this workload.

These results cover simultaneous payment creation and daybook reads. They do not establish retry idempotency, concurrent invoice or cheque posting, sustained backdated edits, or production capacity. Existing balances were not rewritten.

## Mixed invoice, cheque and payment HTTP test

A loopback PHP development server used the same isolated owner-session approach as the payment run. Each synthetic business started with 100,000 payments, 100,000 ledger entries, 100,000 daybook rows and a stocked product. Each client alternated businesses, rotating among cash invoice creation, pending customer cheques and cash payments. Payments and cheques targeted one customer per business, and invoice lines consumed the same product. A cash invoice affects inventory in this application. It does not create a customer credit ledger entry.

The initial 18-client run returned two invoice HTTP 500 responses. Reconciliation including the initial smoke requests revealed 13 incorrect intermediate balances and missing cheque posting flags. The short 18-client retest completed 441 successful requests with matching financial and inventory records. A separate last-unit test issued nine simultaneous invoice requests per business. One succeeded per business and the other eight per business returned 422, leaving stock at zero.

| Clients | Seconds | Invoices | Cheques | Payments | HTTP 200 | Median ms | p95 ms | Peak sampled connections |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 24 | 120.36 | 1,618 | 1,620 | 1,620 | 4,858 | 470.3 | 579.5 | 29 |
| 32 | 30.56 | 417 | 421 | 419 | 1,257 | 633.1 | 793.8 | 36 |

Reconciliation verified document markers, posted flags, ledger references, running balances, invoice lines, stock movements and both product and product-type quantities. Neither run added capacity rejections or MySQL slow query counts. Global InnoDB row lock waits averaged 25.4 ms and 40.8 ms respectively. The second run included the new stock index and overlapped formatting checks. These are different workloads, so use the separate query benchmark to evaluate the index.

For one product with 20,000 additional synthetic movements per business, the median of 21 outbound quantity queries dropped from about 10.7 ms to 3.3 ms after adding stock_quantity_by_direction and refreshing table statistics on the benchmark copies. The tenant migration adds the covering index. Check query plans and available disk space when rolling it out.

Results apply to new documents with unique request markers. Concurrent edits, duplicate retries, production web infrastructure and live financial integrations were outside the load test. Both synthetic schemas were removed. No existing financial history was repaired.

## Retrying financial writes and editing concurrently

Apply the tenant migration ending in financial_write_retries before enabling the new middleware and clients. It adds the financial_requests table and a revision starting at 1 to invoices, cheques and payments. Keep the application encryption key available for replaying stored responses.

- Supply an Idempotency-Key for each logical write. Reuse it only when retrying that same method, path and payload. Keys are scoped to the authenticated actor in the selected business. Use 1 to 128 ASCII letters, digits or characters from . _ : -.
- An exact retry returns the original status and JSON with Idempotency-Replayed set to true. A changed payload with the same key returns 409. Failed operations roll back the reservation. Responses are encrypted. Bounded cleanup on roughly one in 100 keyed requests removes up to 250 records older than seven days. Do not rely on replay beyond seven days.
- Use the revision from a fresh document read when editing. The revision increments atomically. On a stale revision, refresh and review the latest document before submitting a new edit with a new key. Do not blindly retry a 409.
- With a known account and business, the web client retains the retry key for up to 24 hours in IndexedDB. A matching submission after restart can recover the same operation. Success and definitive client errors release it. Without a key there is no duplicate suppression.
- Breaking change for legacy editors. Web and mobile PUT and DELETE requests for invoices, cheques and payments, plus POST requests to `cheque/{id}/clear` and `cheque/{id}/cancel`, must send the positive integer `revision` returned by the document read. Include it in the JSON body, for example `{"revision":3}` for a delete. Ensure any proxy preserves DELETE bodies. Missing or invalid revisions return HTTP 422 before the retry key is claimed. Upgrade older clients before rollout. Never guess the revision or replace it with the latest value without reviewing changes. Creates do not need a revision. For a lost response, use the identical key and payload to recover even a completed deletion.

### HTTP checks on two synthetic businesses

The baseline committed 18 records for six logical creates. After the fix, 24 submissions committed six documents. Twenty-four clients then competed to update the same six documents for 158 rounds over 120.34 seconds. Each document received two different edits at the same revision, each submitted twice. For each race exactly one edit won, one response was replayed and two stale submissions returned HTTP 409.

| Requests | Committed edits | Replayed successes | Expected conflicts | Median ms | p95 ms | Peak sampled connections |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 3,792 | 948 | 948 | 1,896 | 432.1 | 667.8 | 43 |

No capacity rejections or new slow query counts were recorded. MySQL reported 2,244 row lock waits totaling 62,722 ms across sessions. After seven warm-up rounds and the measured run all six revisions were 166. The winning amounts, running balances, stock, active invoice lines and stock movement references reconciled. Resending 24 original create requests returned saved responses. Twelve changed requests using those keys returned 409. Neither changed final data.

The runs used the local Laravel HTTP harness and synthetic owner sessions described above. Mobile clients, browser interaction, production infrastructure and hard network failures were not exercised. The temporary databases were removed.

## Network interruption and automatic retries

The web client retries keyed invoice, cheque and payment writes up to twice on network errors and timeouts. It keeps the same serialized body and operation key. The default financial request timeout is 15 seconds per attempt. Retries wait 350 ms and 1,050 ms respectively plus up to 149 ms of jitter. HTTP responses, explicit cancellation and changes to the selected business, credentials or session context stop automatic replay. If no response arrives the client warns that the transaction may already be committed. Check the business records before resubmitting. If durable storage is unavailable, only in-memory recovery is possible.

Two temporary headless Chrome profiles ran the application's compiled Axios client against a loopback fault proxy and Laravel development server. Each browser ran 12 concurrent tasks across invoice, payment and cheque creation and edits. Synthetic owner sessions and a test-only lookup supplied document IDs. The proxy reset TCP sockets before forwarding requests and after receiving committed responses. The host network was left online.

The first 1,200-operation run exposed a database deadlock on invoice items and products, masked by the lost response. Invoice edits now lock requested products ahead of invoice-item ranges. Nested deadlocks propagate to the outer transaction retry. Ledger recalculation skips saving rows whose balance already matches to the cent.

| Repeat run | Result |
| --- | ---: |
| Logical creates and edits | 1,200 |
| Browser attempts | 2,400 |
| Pre-forward TCP resets | 600 |
| Post-commit TCP resets | 600 |
| Stored responses replayed | 600 |
| Backend HTTP 500 responses | 0 |
| Median / p95 including retry waits | 878 ms / 2,226 ms |
| Peak sampled MySQL connections | 24 |

In a separate outage test the proxy dropped all three responses for 24 operations. The client stopped and reported an uncertain outcome. An explicit same-tab retry recovered the original response for all 24 without additional postings. Two separate tests changed business or session context during backoff. Neither retried.

Final reconciliation across the smoke, initial, repeat and recovery runs found 206 invoices, 206 cheques and 206 payments per business, each edited once. All revisions, active lines, stock movements, quantities, posting flags and running balances matched. These local tests do not cover a browser restart, a production network outage, mobile clients or production database failover.

The final MySQL sampling window included the repeat run and recovery checks. It recorded 245 row lock waits totaling 5,461 ms across sessions, no additional slow queries and no connection-capacity rejections.

## Browser restart and iOS mobile API checks

For a known account, role and business, the web client waits for a strict IndexedDB transaction before dispatch. The stored value contains the random operation key and expiry. The lookup key is a SHA-256 digest over account, context, business, HTTP method, path and canonical payload. No form contents or bearer token are persisted in the retry store. The record is eligible for cleanup on expiry. Clearing site data or changing browser profiles removes access to it. Reopening the browser alone never authorizes a new financial write. Check the document and retry the identical operation when the result is uncertain.

Mobile callers should send X-Selected-Business with the business selected when the operation began, reuse Idempotency-Key on retries and include the original revision on edits. When supplied, a header that differs from the current access token's selected tenant now returns 409 before tenant initialization. All 24 deliberately mismatched requests returned 409. Legacy requests without the header cannot detect that mismatch.

The local test used two isolated Chrome profiles, a Swift URLSession test program running in the iOS 18.6 simulator, separate synthetic Sanctum tokens and two isolated tenant schemas. The initial localStorage attempt lost keys on rapid termination. The repeat with IndexedDB stopped and relaunched Chrome and the Swift processes after interrupted creation and again after interrupted edits. Half the operations were blocked before reaching Laravel and half lost their responses after commit. All 96 operations recovered on resubmission without duplicate documents.

The subsequent 48-task run completed 1,440 distinct operations in 55.95 seconds, split equally between web and iOS. Of 2,880 attempts the proxy dropped 720 before forwarding and 720 after the server responded. All 720 post-commit retries replayed the original response. Median end-to-end latency was 1,369 ms and p95 was 2,996 ms including backoff. MySQL peaked at 35 of 151 connections, recorded 600 row lock waits totaling 37,893 ms and reported no new slow queries or capacity rejections.

Across the successful restart and mixed runs, each business had 128 unique invoices, 128 cheques and 128 payments, each edited once. Both had 256 matching running balances and 49,744 units left in product and product-type stock. Test schemas, tokens and simulator profiles were removed. No native accounting app was available in the checkout. The Android emulator stayed offline during that run. See the separate Android results below. Hardware, app-specific mobile storage and production infrastructure remain unverified.

## Android disconnect and restart tests

On the local Apple Silicon host, the device manager generated an invalid `target=android-0` for the dedicated `Accounting_API_36` virtual device. Setting its AVD descriptor to `target=android-36.1` to match the installed ARM64 image allowed accelerated boot. Confirm the expected AVD name and `sys.boot_completed=1` before running tests.

A temporary native Java client exercised the mobile HTTP routes through ADB reverse forwarding and two loopback proxies. The proxies reset TCP connections before forwarding requests and after successful responses. Each business used a separate synthetic MySQL schema and test token. All 24 requests pairing a valid token with the other business returned HTTP 409. After forced app stops and relaunches, resubmitting the original jobs recovered 24 creates and 24 edits. The harness supplied the jobs again, so this checks API replay across restarts, not durable storage inside a shipped Android app.

One initial cheque edit committed but its acknowledgement was lost after three attempts. Repeating the entire 48-operation batch with identical keys returned 48 replays. The sustained test client allowed five total attempts with exponential backoff and jitter. Always reuse the original key and payload for the same operation, including its original business, user and edit revision. Treat an exhausted transport retry as an unknown outcome until reconciled.

With 24 concurrent tasks on one emulator, 1,200 operations (400 each for invoices, cheques and payments) finished in 55.91 seconds. The proxies received 2,400 attempts, reset 600 before forwarding and lost 600 responses after commit. All 600 retries after commit replayed successfully. Client disconnects totaled 1,215, including 15 beyond the injected resets. Median and p95 times from first proxy receipt to final response were 923 ms and 2,036 ms including backoff.

MySQL sampled peak connections reached 37 of 151. Global counters increased by 188 row lock waits totaling 4,730 ms, with zero new slow queries or connection limit rejections. Across all Android runs each business had 108 unique documents of each type at revision 2, 216 matching running balances, 49,784 stock units and 648 saved operations. Both synthetic schemas were removed. These local measurements do not establish production capacity or physical device behavior.

## Simultaneous web, Android and iOS writes

Two headless Chrome profiles using the project's CoreApiService, a Java client on Android API 36 and a Swift URLSession client on iOS 18.6 each ran 24 concurrent tasks, evenly split across both synthetic businesses and all three document types. The native clients were test programs. Web sessions were supplied by the harness. The mobile test tokens used a separate connection to isolate test credentials, so these connection counts include test overhead. The 72 tasks shared the same customer and product within each business.

Each comparison below ran 576 creates and edits with the same TCP reset schedule. Each run lost 288 requests before forwarding and 288 responses after successful writes. All post-commit retries replayed. Times include client retry delays. MySQL counters are server-wide, and sampled peaks can miss brief spikes.

| PHP CLI worker setting | OPcache | Elapsed | Median | p95 | Peak connections | Row waits | Total wait |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| 10 | Off | 28.49 s | 2,521 ms | 4,650 ms | 23 | 163 | 7.29 s |
| 20 | Off | 25.06 s | 2,137 ms | 4,457 ms | 59 | 290 | 26.28 s |
| 10 | On | 9.46 s | 681 ms | 1,939 ms | 35 | 340 | 16.38 s |

For this local MAMP PHP 8.3 CLI benchmark, use `PHP_CLI_SERVER_WORKERS=10` and pass `-d zend_extension=opcache.so -d opcache.enable_cli=1` directly to the PHP process running the loopback test server. Omit the extension argument if already loaded. Verify with `php -m` first. This is a per-process benchmark setting. Benchmark the actual PHP-FPM pool separately before changing production worker counts.

The sustained 10-worker OPcache run finished 2,880 operations in 41.41 seconds (960 per platform). Of 5,760 attempts, 1,440 were dropped before forwarding and 1,440 after commit. All 1,440 post-commit retries replayed. Median latency was 742 ms and p95 was 1,972 ms. MySQL peaked at 31 of 151 connections with 1,760 row waits totaling 129.794 seconds across concurrent requests. No new slow queries or connection-limit rejections were recorded.

Including the 144-operation warm-up and three comparisons, all 4,752 operations reconciled. Each business had 396 unique invoices, 396 cheques and 396 payments at revision 2, 792 correct ledger balances, 49,208 stock units and 2,376 saved operations. The test covered parallel edits of separate documents sharing the same customer or product. It did not simulate conflicting revisions of the same document. Both disposable schemas were removed.

## Conflicting edits to the same document

Chrome created each document in a disposable schema. Chrome, the Android emulator and the iOS simulator then sent different values for the same document ID at revision 1 with distinct operation keys. Six groups ran concurrently (three document types across two businesses). The proxy released the three competing edits together for 216 documents. In another 36 trials it gave each platform a 250 ms head start in rotation. Each platform won 12 of those trials.

The proxy dropped 378 edit attempts before forwarding and discarded the first server response for every edit, including conflicts. Of 756 logical edits, 252 committed and replayed the same result, and 504 consistently returned HTTP 409. Every stored document matched its winning request at revision 2. Each business had 42 invoices, 42 cheques, 42 payments, 84 correct running balances and 252 saved operations including creates. Both stock totals matched the winning quantities. The clients used the same owner identity. This result depends on supplying the original revision and retaining the key and payload on retries.

The largest simultaneous run covered 144 documents in 33.33 seconds with 10 PHP CLI workers and OPcache. Median and p95 proxy times including synchronization and retries were 582 ms and 1,872 ms across creates and edits. MySQL peaked at 29 of 151 connections. It recorded 322 row lock waits totaling 7,003 ms. No new slow queries or capacity rejections were recorded across the three runs. Both synthetic schemas were removed.

## Three staff identities and required revisions

Chrome used a staff session, Android and iOS used separate staff tokens. Three distinct synthetic staff members had create and update permissions on both test businesses. Server-side actor IDs matched the expected client on all normal writes and retries. The harness supplied sessions and tokens directly. Mobile requests came from native test programs on emulated devices.

All 18 revisionless probes (three staff, three document types and two businesses) returned 422. Corrected requests could reuse the keys. Across the initial and sustained runs, 150 documents received 450 competing edits. Exactly 150 edits committed and replayed after response loss. The other 300 returned 409 consistently. The proxy cut 216 attempts before forwarding and dropped 450 edit responses. Each business ended with 25 invoices, 25 cheques and 25 payments at revision 2. Winning values, stock movements, stock totals and running balances reconciled.

The sustained portion took 32.75 seconds for 144 creates and 432 competing edits. Median and p95 proxy times including coordination and retry delays were 602 ms and 1,846 ms. MySQL peaked at 17 of 151 connections, with 290 row waits totaling 6,827 ms and no new slow queries or capacity rejections. The two temporary business schemas and isolated staff schema were removed.

## Staff races involving deletes and cheque transitions

Three separate staff identities ran through Chrome using the web HTTP client, a native Android emulator client and an iOS simulator client. Each had permission for the tested operations in both isolated business copies. The proxy released three requests with the same initial revision together for 144 documents. For 96 more documents it varied which platform reached Laravel first. Clients rotated through edits and deletes, with cheque clear and cancellation also competing on cheques.

Of 720 competing requests, 240 committed (100 edits, 97 deletes, 21 clears and 22 cancellations) and 480 returned HTTP 409. All 216 separate probes without revisions returned HTTP 422. The proxy reset 360 attempts before forwarding and dropped the first response for each of the 720 competing operations. All 240 committed results replayed. Each business had 120 documents including soft deletes, each at revision 2. Stored statuses, active ledger amounts and running balances, product and product-type stock, movement counts and saved request counts matched the winning actions.

The simultaneous portion took 34.33 seconds. Proxy latency across creates and competing writes was 612 ms median and 1,874 ms p95 including synchronization and retry delays. MySQL peaked at 15 of 151 connections and recorded 285 row waits totaling 5,751 ms. Neither monitored batch recorded a new slow query or a connection-limit rejection. Both temporary business schemas and the staff schema were removed.

## UI conflict tests on desktop Chrome, Android WebView and iOS Safari

A local harness mounted the React invoice, customer payment and customer cheque edit forms and the cheque grid. DOM automation filled fields, clicked the actual controls and checked success callbacks or visible conflict messages. Each client used a different preauthenticated staff session. Document reads and writes went through Laravel against two isolated business schemas. The harness provided permission context, test records and empty ancillary lookup lists. It bypassed login, application navigation and the business picker. Android WebView and Safari ran on virtual devices. This exercises the web UI, not native accounting apps.

A preliminary four-document run exposed an invalid string value for a missing cheque bank account. The corrected form omits the absent account ID. The following results exclude that preliminary run.

| UI batch | Documents | Actions | Median | p95 | Peak MySQL connections | Row waits | Total wait |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Simultaneous release | 24 | 72 | 1,639 ms | 1,988 ms | 9 | 47 | 1,572 ms |
| Rotating first arrival | 24 | 72 | 1,766 ms | 2,409 ms | 7 | 9 | 4 ms |

Times include synchronization at the proxy and retry delays. The proxy reset 72 connections before forwarding and dropped all 144 initial server responses. All 48 winners replayed successfully. The 96 other actions returned conflicts consistently. All 144 UI outcomes matched the server. Winners included 23 edits, 13 deletes, 7 clears and 5 cancellations. Both batches recorded zero new slow queries and zero connection-limit rejections. Final reconciliation, including the preliminary run, matched revisions, deletion flags, cheque statuses, active ledger entries, running balances, stock movements and stock totals. Temporary schemas and test sessions were removed.

## Login, selection and recovery on three clients

Run local browser checks on the configured development hostname `tmart.accountingpro.local`. The configured reCAPTCHA provider issued tokens there but failed on bare loopback addresses. Desktop Chrome and iOS Safari used local name resolution. The temporary Android WebView app routed HTTP for this host to its loopback test server through ADB reverse forwarding. The provider calls used ordinary HTTPS. No system-wide proxy or application CAPTCHA configuration change was required.

The React login form now reports unavailable or failed verification even if the provider supplies no error text. After a lost login response, resubmit the form for a fresh verification and one-time login proof. The client does not automatically repeat password submissions. After an ambiguous business selection, both pickers confirm the requested tenant through a read of `/api/auth/business-access` with the requested business header. A mismatch, failed check or local account change prevents a successful UI switch. The existing financial request guard still uses the business captured when the page loaded.

The local harness mounted the real React login, initial picker, change-business page and financial components. Each browser entered a different synthetic staff member's credentials. Live runs used Google verification, Laravel password checks, login proofs and browser-managed cookies. Only fixture creation used a separate seeded session. The harness handled screen transitions and supplied empty ancillary lookup lists. These measurements do not cover production infrastructure, physical devices or separate native accounting applications.

The three live verification batches below exclude initial diagnostics and the earlier simulated verification runs. The first two visited business A, then B, then A again. The last visited both and prioritized actions that had not yet won. In every batch the proxy discarded all initial selection and switch responses. All 24 selections were confirmed without another selection write. All 15 probes using the previous business after a switch returned HTTP 409. Three lost login responses required fresh form submissions and new live verification tokens.

| Live login batch | Documents | UI actions | Write median | Write p95 | Peak MySQL sessions | Row waits | Total wait |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Simultaneous release | 12 | 36 | 1,838 ms | 7,612 ms | 8 | 23 | 731 ms |
| Rotating arrival, lost login responses | 24 | 72 | 1,860 ms | 2,780 ms | 5 | 10 | 5 ms |
| Controlled action coverage | 16 | 48 | 1,993 ms | 2,798 ms | 4 | 6 | 3 ms |

Write times run from the first proxy receipt to final delivery, including delays waiting for the other clients and retry backoff. The first run synchronized at the write after staggered startup. Later runs also synchronized after login. These times do not measure SQL duration. The proxy dropped 78 attempts before forwarding and 156 initial write responses. All 52 successful actions replayed and all 104 conflicts were shown correctly. Winners included 24 edits, 11 deletes, 8 clears and 9 cancellations. MySQL recorded no new slow queries or connection limit rejections. Reconciliation including the preliminary batches matched revisions, soft deletes, cheque statuses, ledger balances, stock and saved request counts. Temporary databases, credentials and sessions were removed.
