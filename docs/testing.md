# Test and milestone acceptance checklists

## Automated foundation and database suite

From the plugin directory:

```sh
php tests/run.php
```

PHP CLI needs mysqli, OpenSSL and mbstring. By default the runner reads literal DB connection constants from the containing WordPress `wp-config.php`, without executing it. It uses those connection details solely to create a randomly named `wes_test_<hex>` database; it never uses the configured live database name. A shutdown handler drops only that generated test database and removes its own private temporary directory. The test account needs CREATE and DROP DATABASE permissions. Use a dedicated test MySQL server when those permissions are unavailable.

Override connection settings with `WES_TEST_DB_HOST`, `WES_TEST_DB_USER`, `WES_TEST_DB_PASSWORD`, and optionally `WES_TEST_WP_ROOT`. Configure secrets privately in the environment rather than putting passwords in shell history. For Local on Windows, use its PHP binary with its mysqli/OpenSSL/mbstring extensions and `mysqli.default_port` matching Local's MySQL port. The system PHP binary may lack extensions even when the web-server PHP has them.

For the supplied workspace the validated runtime was PHP 8.2.30 and the existing MySQL service on port 10006, using an isolated test database. PHP syntax was also checked with the available PHP 8.4 CLI. The suite uses installed WordPress core, native roles, wpdb, schema migrations and REST dispatch. External HTTP is intercepted, including a signed round trip between two simulated installation identities; it does not contact public receivers.

Recorded result for 0.2.5: **69 checks passed, zero failed**. The foundation subset contributed 41 checks. Coverage includes schema idempotency/custom prefix, role installation/preservation, AES-GCM tamper rejection, credential private-file boundaries, HMAC validity, repeated permission callbacks versus replay, peer/project/audience/environment/timestamp validation, malformed requests, TLS, expired/revoked credentials, capability removal, browser API nonce checks, absence of destructive routes, rate limiting, route/production policy, URL drift, secret-free audit context, ownership, connection success/failure, all four admin pages without plugin warnings, and both uninstall retention and explicit deletion.

## Phase 1 manual checklist — required on actual infrastructure

- [ ] Activate and deactivate through WordPress on the target PHP/WordPress versions; verify no unrelated site changes.
- [ ] Pair two independent sites with real HTTPS, matching projects and distinct Site IDs; test both public and plain-permalink routing.
- [ ] Repeat behind the actual Cloudflare/proxy configuration; preserve signed headers, prevent caching, verify TLS detection and clock skew behavior.
- [ ] Confirm private credential files are inaccessible through every virtual host; check Windows ACLs or Unix permissions.
- [ ] Test credential regeneration/reimport and immediate revocation across machines.
- [ ] Confirm another developer cannot use someone else's connection; remove `wes_view` on the receiver and verify access stops.
- [ ] Submit local forms without a valid nonce/capability and verify rejection.
- [ ] Replay the same captured signed request concurrently; exactly one distinct HTTP request may authenticate.
- [ ] Move/clone a site, verify identity blocking, reset identity, and reconnect.
- [ ] Validate dashboard keyboard access, mobile layout, and read-only Developer role on a real admin session.
- [ ] Verify scheduled cleanup, salt/key-change recovery, database write failure and uninstall retention/deletion on a disposable site.

These hosting checks remain outstanding; the automatic suite does not substitute for them.

## Phase 2 automated coverage and remaining acceptance

Executed tests cover encrypted multi-page export; serialized objects/references/nested values and JSON; prefix-key mapping; binary/null/numeric preservation; locks; confirmation; tampered/out-of-order/idempotent chunks; verified backups and cutover; rollback; production refusal; option protection; restart after RENAME before checkpoint; recovery on failed validation; explicit recovery after maintenance expiry; throwing completion hooks; source drift; malformed job-ID lock refusal; changed-environment recovery blocking; foreign keys/generated columns/missing primary keys; actual options import/restore preserving users, secrets and identity; scopes/ownership/revocation; signed Push/Pull; lost-response resume; all six screens; snapshot expiry and uninstall cleanup.

HTTP tests switch between two identities inside a disposable database and invoke real WordPress REST dispatch. They do not model independent volumes, real HTTPS, process termination, native PHP startup during maintenance or simultaneous external writers. CLI adapters are linted, and the jobs/backups listing commands were run successfully on the active Local installation. Full CLI transfer and real server-cron execution remain hosting acceptance checks.

- [ ] Pair independent hosts and verify real HTTPS/WAF/proxy request and response limits.
- [ ] Close the browser during apply; prove external cron finishes while native maintenance blocks normal requests.
- [ ] Exercise CLI as the authorized user; verify cron PHP extensions and database socket/port.
- [ ] Kill PHP around receipt commit, backup completion, RENAME and validation; verify restart/recovery.
- [ ] Test concurrent developers and in-flight application/queue writes under actual draining procedures.
- [ ] Validate page-builder metadata, attachments, custom relationships and destination author mappings.
- [ ] Validate differing WordPress prefixes on separate databases (unit prefix conversion and custom-prefix tables are covered locally).
- [ ] Measure memory/time and quota failure at row/export limits on MySQL 8 and supported MariaDB.
- [ ] Test revocation during long transfers, network failure, stale exports and maintenance expiry across hosts.
- [ ] Inspect frontend/permalinks/cache behavior after import and restoration.

User inclusion/merge is excluded. Custom tables with user references and commerce data need tested adapters. Original broader design gates remain below.

## Original Phase 2 design gate — broader database support

- [ ] Bounded database export/import with durable cursors; no one-request whole-site SQL dump.
- [ ] Serialized arrays/objects/references and JSON/page-builder fixtures survive URL replacement without running object code.
- [ ] Prefix mapping covers selected tables and prefix-bearing option/usermeta keys; unrelated tables remain untouched.
- [ ] Destination protected options and environment secrets survive import.
- [ ] User include/exclude/merge behavior defines and tests collisions, foreign keys and ownership.
- [ ] Verified private destination backups exist before writes; insufficient space or failed backup blocks the operation.
- [ ] Restore destination data after injected import failure; unsafe production imports remain blocked until Phase 4.

## Phase 3 acceptance gate — files

- [ ] SHA-256 manifests correctly classify added, modified, unchanged and explicitly removed files.
- [ ] Large manifests are paginated and streams stay within memory/time budgets.
- [ ] Path traversal, absolute/UNC paths, symlinks/reparse points, ZIP slip, duplicate entries, case collisions and ZIP bombs are rejected.
- [ ] Chunk hashes, idempotent receipts and resumption after interruption are tested with multi-GB media.
- [ ] Private archives work on Apache and Nginx; web access is denied; cleanup is constrained to owned artifacts.
- [ ] wp-config, salts, server config, the sync plugin and deployment state are excluded. Dependencies such as vendor are not blindly removed.
- [ ] Every destination file change has a verified restore point before writes.

## Phase 4 acceptance gate — deployment safety

- [ ] Immutable dry-run plans accurately show direction, files/tables, URL transforms, preserved options/users and stale-plan drift.
- [ ] Fenced destination locking prevents concurrent developers and stale workers writing after lease expiry.
- [ ] Production route, actor capability, typed confirmation, backup, disk and project checks are enforced server-side.
- [ ] WooCommerce HPOS and legacy orders, customers, subscriptions, sessions and payment/extension tables survive supported plans.
- [ ] Unknown commerce/storage layouts are refused; override requires explicit reviewed scope and confirmation.
- [ ] Rollback restores the immediately preceding state, including deleted/new files and database failures.
- [ ] Maintenance fail-safe cleanup and critical homepage/REST/database/theme/plugin/URL validation are tested with crash injection.

## Phase 5 acceptance gate — developer experience

- [ ] Jobs survive browser close/refresh, expired cron leases and worker restarts.
- [ ] Progress, bytes, duration, actor, restore point and failures match persisted state.
- [ ] WP-CLI push/pull/dry-run/backup/rollback uses exactly the same policy and job services as UI/REST.
- [ ] Small execution windows survive shared-host and proxy limits; no browser-to-browser dependency exists.
- [ ] Optional cache integrations and hooks fire at documented committed stages only.
- [ ] Production load, multi-host acceptance, restore drills and security review pass before declaring a deploy-capable release production-ready.

## Local workstation pairing acceptance (0.2.5)

Verified actual signed HTTPS discovery between my-test-site.local and client-site.local using explicit Local loopback pinning and certificate verification. Configured the receiver as Staging, exchanged scoped credentials privately and removed the exchange file. Both private WES workers ran successfully with zero queued jobs; a per-user Windows task was registered. No existing site content was imported. A real two-site import/restore, native maintenance progression, and cPanel hosting acceptance remain outstanding.
