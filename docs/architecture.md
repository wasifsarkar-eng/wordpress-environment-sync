# WordPress Environment Sync — architecture

> Release 0.2.4 implements the foundation and selected database synchronization. The document below records the original five-phase design; [Phase 2 brief](phase-2.md) and [database operations](database-sync.md) define the implemented database behavior and its restrictions. User inclusion/merge, file transfer, production deployment and commerce safety remain future work.

## Original refined implementation brief

Build a standalone, namespaced WordPress infrastructure plugin for a five-person development team. Establish the complete design first and deliver **Phase 1 only** as functioning, reviewable files. Phase 1 provides identity, authenticated discovery, per-developer connections, capabilities, an admin dashboard, and audit logging. It exposes no deployment, import, upload, or rollback operation. Subsequent releases must implement and test their safety prerequisites before enabling destructive operations. Author: Muhammad Wasif. Initial foundation release: 0.1.0. Every subsequent change ships a version bump.

## 1. System architecture

The local admin UI, local REST controller, and WP-CLI adapters call the same application services. Remote REST routes use a separate HMAC authenticator and never inherit browser authority. Domain services own environment identity, connection validation, credential lifecycle, policy, and structured audit events. WordPress options hold settings and identity; custom tables hold queryable records. No framework, shell execution, or Git dependency is required for normal use.

Future deployment services are Export, Import, Database, SearchReplace, Files, Transfer, Backup, Rollback, Lock, Jobs, and Validation. They will be introduced as working modules in their milestone, rather than empty classes. The plugin itself, identity, connections, credentials, locks, jobs, audit records, and backup metadata are always outside the synchronized data set.

## 2. Data flow

An administrator provisions a credential on the receiving installation, binds it to a specific remote site/environment and a local WordPress user, and transfers its private credential file out of band. The initiating installation imports it, validates its project and target identity, and encrypts the shared secret at rest. A connection test sends an authenticated server-to-server request. The target validates TLS, request bounds, timestamp, project, target audience, peer binding, signature, local user capability, and an atomic replay record. The initiator validates the response signature and identity before recording a successful connection.

For future transfers, the machine initiating the workflow drives both push and pull. A local workstation needs no public callback URL. The browser starts and monitors a persisted job; bounded server workers perform each step. WP-Cron is a fallback, and reliable system cron/WP-CLI workers are recommended for large sites. A refreshed browser reconnects using the operation ID.

## 3. Security architecture

* HTTPS and certificate verification are mandatory for all remote requests, including local destinations. No redirects. Outbound URLs must pass WordPress safe HTTP validation; private-address destinations are intentionally unsupported in Phase 1.
* Each credential contains a random public ID and 256-bit random HMAC secret. AES-256-GCM protects secrets at rest using a site-specific key derived from WordPress authentication salts, or a private `WES_ENCRYPTION_KEY` constant. Secret envelopes authenticate their purpose and record ID. A database dump alone is insufficient to recover keys, provided the salts/key are kept separately.
* The HMAC covers protocol, method, canonical REST route, audience, project, source site, source environment, target site, target environment, credential ID, timestamp, nonce, and SHA-256 of the exact body. Query parameters are forbidden except WordPress's `rest_route` router parameter. The response is separately signed against the request nonce and exact response bytes.
* Replay protection uses a database unique key, never a transient check-then-set. Nonces outlive the complete timestamp acceptance window. Atomic database rate counters limit requests before secret lookup. Storage failures deny access.
* Keys are per developer and peer, expire after at most 90 days, and can be revoked immediately. Phase 1 keys grant discovery only; they cannot authorize future deployments without explicit newly provisioned scopes.
* No token appears in HTML, JavaScript, REST JSON, log context, or command output. Provisioning writes an exclusive private file outside the web root; the CLI displays only its path and public ID. Connection import reads this file server-side. Hosting control-panel filesystem access can substitute for shell-based file transport.
* Local forms require a WordPress nonce and a specific capability; local REST requests require a logged-in user, REST nonce, and capability. Remote tokens cannot access local administration routes. Credentials never set the global current user.
* Logs use fixed event names and allowlisted scalar context. Remote errors are sanitized; raw HTTP/PHP/database error bodies are never reflected.
* Site IDs are installation-specific, Project IDs are shared by installations belonging to the same project. A changed configured site URL disables authentication until identity is deliberately reset. Clones must reset identity and revoke inherited credentials. Moving a site is an administrative operation.

## 4. Database schema

All names use the actual `$wpdb->prefix`. UTC timestamps use `datetime`; identifiers use bounded ASCII strings. Phase 1 uses `dbDelta` migrations and verifies tables/columns before recording the schema version.

| Table | Purpose and significant columns |
| --- | --- |
| `wes_environments` | ID, name, HTTPS URL, target site/project/environment, public credential ID, encrypted secret, creator, connection status, last check, sanitized status snapshot |
| `wes_credentials` | Public credential ID (unique), encrypted secret, owning WP user, bound source site/environment, project, scopes, expiry, revoked time, creation time |
| `wes_nonces` | SHA-256(credential ID + nonce) primary key, expiry; atomic replay claim |
| `wes_rate_limits` | Hashed network identity + minute bucket primary key, request count, expiry |
| `wes_deployment_logs` | Numeric ID, operation ID, event, severity, actor ID, allowlisted JSON context, UTC creation time; indexed operation/date |

Options: `wes_schema_version`, `wes_identity` (site ID, project ID, configured URL), `wes_settings` (explicit route matrix, bounded log retention). No secret-bearing option autoloads. Capability installation runs on activation only, so removing a permission is not undone on every page load.

Future tables, created only when used:

| Table | Core fields / constraints |
| --- | --- |
| `wes_deployments` | operation ID unique; source/destination identities; initiator; direction; immutable plan hash; state; stage/cursor; revision for compare-and-swap; bytes; backup ID; timestamps; sanitized error |
| `wes_backups` | backup ID unique; deployment; destination; component manifest; private storage locator; checksums; verified flag; expiry; restore status |
| `wes_transfer_chunks` | deployment + artifact + sequence unique; expected hash/size; durable receipt; cursor; attempts |
| `wes_locks` | destination/resource primary key; owner operation; fencing token; acquired/expiry times; compare-and-swap renewal |

## 5. REST specification

Namespace: `wes/v1`. The implemented contract and signature format are in `api.md`.

| Route | Phase | Authorization / behavior |
| --- | --- | --- |
| `POST /status`, `POST /connect` | 1 | HMAC; discovery scope; peer-bound local `wes_view`; signed identity/health response |
| `GET /admin/status` | 1 | Browser nonce + `wes_view`; current installation identity |
| `GET /admin/environments` | 1 | Browser nonce + `wes_manage_connections`; safe metadata only |
| `POST /admin/environments/{id}/test` | 1 | Browser nonce + `wes_manage_connections`; fresh signed handshake |
| `DELETE /admin/environments/{id}` | 1 | Browser nonce + `wes_manage_connections`; delete outbound connection |
| `GET /admin/logs` | 1 | Browser nonce + `wes_manage_settings`; paginated, bounded audit events |
| `POST /manifest`, `/export`, `/import` | 2–3 | Future scoped HMAC; project, route and component policy; approved job/plan binding |
| `POST /transfer`, `GET /transfer/status` | 3 | Future scoped job owner, chunk bounds, checksum, idempotency key |
| `POST /backup`, `/rollback`, `/lock`, `/unlock` | 2–4 | Future explicit capabilities, fenced lock, verified backup, production confirmation |

Future routes are **not registered** in Phase 1. Unknown routes return WordPress's normal 404; there is no simulated success.

## 6. Folder/file structure

`wordpress-environment-sync.php` loads namespaced classes and lifecycle hooks. `includes/` contains independent domain services and the REST/CLI adapters. `admin/class-admin.php`, `admin/views/app.php`, and `admin/css/admin.css` implement a progressively enhanced, framework-free dashboard. `uninstall.php` supports explicit data deletion. `tests/` contains executable protocol/security tests. `docs/` contains architecture, API, deployment design, operator guidance, and milestone acceptance checklists. No public storage directory is created.

## 7. Deployment state machine (future)

`pending → preparing → planning → awaiting_confirmation → backing_up → transferring → importing → replacing_urls → validating → complete`

Failures go to `failed` with a durable stage/cursor and sanitized reason. Transfer failures may resume only after rechecking plan, identity, lock ownership and source checksums. Import failures require a recovery decision and must never blindly replay partially applied work. `complete|failed → rolling_back → rolled_back`; failed recovery becomes `recovery_required`. Compare-and-swap revisions prevent concurrent workers advancing a job twice. A renewed lock includes fencing tokens checked by every writer. Lock expiry alone does not authorize a second worker to write until the former owner is fenced out.

## 8. Push workflow (future)

Choose a destination and explicit components → fresh handshake → validate both route policies and the initiator's capabilities → generate bounded manifests/database summaries → display source/destination, URL map, exclusions, protected options and exact diff → approve immutable plan → destination lock → verify disk capacity → create and verify destination backup → transfer checksummed chunks → recheck destination drift → apply bounded changes → validate DB, URLs, theme/plugins, REST and homepage → flush relevant caches → release lock → retain backup and audit.

## 9. Pull workflow (future)

Choose source → show remote source and current destination prominently → apply the same safeguards at the destination. The local initiator downloads from the source, so NAT does not require inbound local access. Production-to-local defaults to excluding users and protecting secrets, includes only explicitly selected data, and rewrites source URLs dynamically to local values. Reading production needs an explicit read scope; writing locally needs local authorization.

## 10. Production safety model

Default routes: local→staging, staging→local, staging→production, production→staging, production→local. Local→production and same-environment deployments are disabled. Server-side policy requires the exact `DEPLOY PRODUCTION` phrase, `wes_push_production`, an unexpired approved plan hash, verified backup, available disk, and exclusive destination lock. Rollback also requires `wes_rollback_production` and typed confirmation. Production permission is never inferred from the administrator role name.

Users are excluded by default. User merge must define login/email collisions, ID remapping, usermeta and content ownership before it is exposed. WooCommerce protection must handle both HPOS and legacy orders embedded in shared posts/postmeta tables, subscriptions, customers, payments, sessions and extension tables. Until a versioned adapter can prove a production DB plan preserves transactional data, production database imports must be refused. File-only deployments still require backups and cannot silently change active plugin/theme configuration.

Protected options are preserved from the destination. Unknown secrets are not reliably detectable by key name alone: use a conservative allowlist for production configuration and operator-managed exclusions. Destination prefix mapping covers table names and prefix-bearing option/usermeta keys, without touching unrelated tables. Never unserialize arbitrary objects into active PHP classes; use a bounded serialization parser that preserves type/reference semantics or reject unsupported encodings.

## 11. Milestones and architectural risks

1. **Foundation (this delivery):** bootstrap, identities, HMAC, encrypted credentials, connection tests, permissions, rate/replay protection, dashboard, audit logs, security tests.
2. **Database:** bounded export/import, serialization-aware rewrite, prefix mapping, protected options and users, private verified backups. Only a non-production controlled sync may be enabled once recovery exists.
3. **Files:** SHA-256 manifests, safe path resolution and symlink policy, bounded archives, ZIP-slip rejection, resumable chunks, private storage and pre-write backups.
4. **Deployment safety:** persistent fenced locks, immutable dry runs, drift checks, restoration, production and WooCommerce policy. Production writes remain unavailable until this milestone passes integration and failure-injection tests.
5. **Developer experience:** background job UI, deployment history, transfer resumption, full CLI parity, integrations and advanced filters.

No PHP transaction makes arbitrary filesystem writes or MySQL DDL atomic. Imports need shadow-table/journal strategies, a crash-safe cutover and durable restoration metadata. Long-lived source snapshots are difficult on shared hosting; detect source mutation and restart affected artifacts rather than claiming consistency. Two GB media manifests must be streamed/paginated, never built in memory. Do not trust `.htaccess` to protect Nginx storage. Backups contain secrets and need filesystem permissions, storage outside the document root, retention, and preferably encryption with independently recoverable keys. WordPress salt rotation invalidates stored credentials when no dedicated encryption key is configured. Site compromise can read runtime keys; this plugin is not an isolation boundary against malicious administrators or PHP plugins. WordPress cron cannot guarantee execution during zero traffic or maintenance. Multisite is rejected in the first version. Foundation tests are not certification for production data migrations.

## Primary references

* [WordPress custom endpoints and permission callbacks](https://developer.wordpress.org/rest-api/extending-the-rest-api/adding-custom-endpoints/).
* [PHP authenticated encryption](https://www.php.net/manual/en/function.openssl-encrypt.php).
* [PHP cryptographic random bytes](https://www.php.net/manual/en/function.random-bytes.php).
