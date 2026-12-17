# WordPress Environment Sync

**Version 0.2.5 · Muhammad Wasif · Database synchronization milestone**

Push or pull selected WordPress database tables between environments, preview the destination plan, preserve environment settings, and retain a database restore point. A local initiator needs no inbound callback. Remote credentials are per developer, peer-bound, encrypted at rest, and explicitly scoped.

## Available now

- Local, Staging and Production identity, project matching, signed HTTPS discovery and audit logging.
- Database Push/Pull to Local or Staging: content, allowed configuration, or selected tables.
- Bounded encrypted exports, source verification, ordered/idempotent import and durable progress.
- Serialization-aware URL replacement without instantiating PHP objects; destination prefix mapping.
- Protected options, excluded users/usermeta, and post authors mapped to the receiving user.
- Verified destination backup, maintenance, atomic cutover, interrupted-job recovery and restore.
- Dashboard, connections, database jobs, backups, settings, activity and WP-CLI commands.

Production database writes, file synchronization, user merging, WooCommerce-safe deployment and full-site deployment are later milestones. This version replaces selected content tables; it does not merge their rows. Stop source editing and external writers while preparing: the export is not a cross-table transactional snapshot.

## Install and use

1. Install/upgrade on both single-site installations. Requirements: WordPress 6.0+, PHP 8.1+, OpenSSL AES-256-GCM, **MySQL 8.0+ or MariaDB 10.6.1+**, compatible InnoDB tables and database DDL privileges.
2. Set `WP_ENVIRONMENT_TYPE` in each `wp-config.php`. Set matching Project IDs and keep Site IDs unique in **Environment Sync → Settings**. Unspecified environment means Production.
3. On the remote installation, issue a credential bound to the initiator's Site ID and local user. Enable **database export / pull** for Pull; enable **database import to this destination** for Push. Existing discovery keys have no database authority; issue and import a new credential.
4. Transfer the private credential file securely, import it on the initiator, delete the exchange file and test the connection. Receivers require public IPv4, trusted HTTPS on port 443 and synchronized clocks.
5. Configure reliable **server cron on both installations**, including during maintenance. Traffic-triggered WP-Cron cannot reliably progress an import during maintenance. See [database setup](docs/database-sync.md).
6. Open **Database Sync**, choose Push/Pull and tables, then prepare the export. Review FROM/TO, tables, URLs and preserved settings. Drain destination requests and stop external writers; type `IMPORT DATABASE`.
7. Monitor the destination job. Use **Backups** on that destination and type `RESTORE DATABASE` to restore. Each restore also retains the displaced current tables.

Start with disposable sites and complete the [hosting checklist](docs/testing.md). Real two-host HTTPS/proxy, load and process-kill testing remain outstanding.

## Constraints and recovery

Schemas must match. Foreign keys, triggers, generated columns, views, missing primary keys, uppercase table suffixes and unsupported/custom serialization are refused. Limits: 32 tables, 50 rows per batch, 512 KiB per row and 512 MiB encoded export by default. This is an initial bounded implementation, not a claim of multi-GB migration support.

Select related tables together. Source accounts are excluded; custom user references need an adapter. Options use a conservative key allowlist on both sites. Unknown plugin settings remain on the destination unless explicitly allowed; key protection is not content-level secret detection.

Encrypted export pages expire after 24 hours. Hourly cleanup deletes old chunks in bounded batches. Restore points and abandoned staging tables are retained; automatic backup retention/deletion is not implemented. Reserve sufficient database space and retain independent host backups. Backups are database tables protected by DB access controls, not AES-encrypted copies; they provide no protection against database loss.

Interrupted transfers can resume. Expired maintenance after cutover enters `recovery_required`; stop writers again and use **Recover database**, or the documented CLI command. Read [database operation and recovery](docs/database-sync.md).

## Verification and documentation

`php tests/run.php` runs isolated real WordPress/MySQL tests in a new random database and private temporary directory. It does not activate the plugin or modify content on the existing site. PHP CLI needs mysqli, OpenSSL and mbstring; the test account needs CREATE/DROP DATABASE privileges. Overrides: `WES_TEST_DB_HOST`, `WES_TEST_DB_USER`, `WES_TEST_DB_PASSWORD`.

Release validation: **69 checks passed, zero failed**. HTTP is intercepted for signed protocol tests, including Push, Pull and a lost-response retry. This does not verify real TLS, proxies or concurrent live writers.

- [Architecture](docs/architecture.md), [Phase 2 brief](docs/phase-2.md).
- [Installation](docs/installation.md), [server configuration](docs/server-configuration.md), [database workflow](docs/database-sync.md), [troubleshooting](docs/troubleshooting.md).
- [API contract](docs/api.md), [developer guide](docs/developer.md), [testing](docs/testing.md), [file index](docs/files.md).

## Lifecycle

Finish or recover active jobs before deactivating. Deactivation stops WES cron and retains data. Uninstall retains data by default. Explicit `WES_DELETE_DATA_ON_UNINSTALL=true` deletes WES metadata, owned staging/restore tables, options and WES capabilities; ordinary WordPress tables, role assignments and unrelated capabilities remain. Private exchange files remain operator-managed.

WordPress salts derive the encryption key unless private `WES_ENCRYPTION_KEY` is configured. Changing that key or salts invalidates credentials **and encrypted export chunks**. Reissue/reimport credentials and prepare new exports after a key change. Never transfer `wp-config.php` or encryption keys.

## Local workstation testing

Version 0.2.5 adds an explicit Local-only `.local` HTTPS allowlist, pinned to 127.0.0.1 with certificate verification. It does not enable private destinations by default or from Staging/Production initiators. See [Local setup](docs/local-setup.md). Public-host behavior remains unchanged.

## Changelog

- **0.2.5:** Add opt-in pinned Local HTTPS transport; 69 integration checks pass.

- **0.2.4:** Validate job IDs before locks; block recovery after identity/environment changes; check incoming cross-schema foreign keys.
- **0.2.3:** Prevent case-insensitive table-policy bypass; verify signed Push/Pull, scopes and transfer retry; complete operations documentation.
- **0.2.2:** Test cutover recovery, options restoration, maintenance expiry, export expiry and hook isolation; add explicit recovery.
- **0.2.1:** Preserve decimal values in binary-safe inserts; integrate database UI and CLI.
- **0.2.0:** Implement database exports/imports, protected configuration, verified backups and restoration.
- **0.1.3:** Validate uninstall retention/deletion; 41 foundation checks passed.
- **0.1.2:** Preserve string Site IDs and refuse private/reserved destinations.
- **0.1.1:** Refresh activation capabilities and handle empty dashboard connections.
- **0.1.0:** Foundation implementation and phased architecture.

GPL-2.0-or-later.

