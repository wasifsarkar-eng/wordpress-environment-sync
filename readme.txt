=== WordPress Environment Sync ===
Contributors: muhammadwasif
Tags: staging, development, environments, deployment, security
Requires at least: 6.0
Requires PHP: 8.1
Stable tag: 0.2.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Authenticated database Push/Pull, protected settings and database restore points by Muhammad Wasif.

== Description ==

Pair Local, Staging and Production using a shared project, unique site identities and encrypted per-user credentials. Phase 2 adds selected database Push/Pull into Local/Staging, destination previews, serialization-aware URL replacement, explicit scopes, durable jobs, verified backups, atomic cutover, recovery and restoration.

Production writes and files are disabled. Users are excluded; posts map to the receiving user. Only explicitly allowed non-secret options transfer. Other destination settings, access configuration and WES state are preserved.

Requires single-site WordPress, PHP 8.1+, OpenSSL AES-256-GCM, compatible InnoDB tables, MySQL 8.0+ or MariaDB 10.6.1+, reliable server cron, database capacity and DDL permissions. Receivers require public IPv4 HTTPS on port 443. Stop writers as described in docs/database-sync.md. Foreign keys, triggers, generated columns and tables without primary keys are unsupported.

== Installation ==

1. Install/upgrade the plugin on both sites and activate it.
2. Configure WP_ENVIRONMENT_TYPE and matching Project IDs; keep Site IDs unique.
3. Issue explicit database scopes on the remote site, transfer the private credential file, import it on the initiator and test the connection.
4. Configure reliable server cron on both installations.
5. Open Database Sync, prepare a plan, review it, stop writers and confirm IMPORT DATABASE.
6. Use Backups on the destination to restore; read README.md and docs/database-sync.md first.

== Frequently Asked Questions ==

= Does this deploy an entire production site? =
No. This milestone implements selected database synchronization to Local/Staging. Files, production writes, commerce-safe deployment and user merging are later milestones.

= Do old discovery credentials gain database access? =
No. Issue and import a new credential with explicit database scopes.

= Where are backups? =
Reserved tables in the destination database, protected by DB access controls. They do not replace independent host backups. Encrypted export chunks expire after 24 hours.

= Does uninstall delete backups? =
Only when WES_DELETE_DATA_ON_UNINSTALL is explicitly true. The default retains WES data.

== Changelog ==

= 0.2.5 =
* Add explicit Local-only HTTPS testing with loopback pinning and certificate verification.
* Pass 69 integration checks; public-host defaults remain unchanged.

= 0.2.4 =
* Validate job IDs before locks; block changed-environment recovery; check cross-schema foreign keys.
* Pass 68 WordPress/MySQL integration checks.

= 0.2.3 =
* Prevent case-insensitive protected-table bypass.
* Verify signed Push/Pull and idempotent retry after a lost chunk response.
* Complete operations documentation; 66 integrated checks pass.

= 0.2.2 =
* Add interrupted-cutover recovery and expiring encrypted snapshots.
* Preserve completed imports when extension hooks fail.

= 0.2.1 =
* Preserve numeric values in binary-safe inserts; connect UI and CLI.

= 0.2.0 =
* Implement database export/import, protected options, verified backup and restore.

= 0.1.3 =
* Validate uninstall retention and explicit deletion.

= 0.1.0 =
* Foundation and architecture.

