# Complete file index — 0.2.5

Each file is included in the installable ZIP. Absolute paths below refer to the shared development workspace.

| File and full workspace path | Responsibility |
| --- | --- |
| [admin/class-admin.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/admin/class-admin.php>) | Admin menus, capabilities, nonce-protected forms and service adapters. |
| [admin/css/admin.css](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/admin/css/admin.css>) | Responsive layouts, accessible forms, tables and focus styles. |
| [admin/js/database.js](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/admin/js/database.js>) | Session/nonce-protected polling of safe job metadata. |
| [admin/views/app.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/admin/views/app.php>) | Dashboard, connections, settings and activity screens. |
| [admin/views/database.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/admin/views/database.php>) | Database planning, confirmation, progress, recovery and backup screens. |
| [docs/api.md](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/docs/api.md>) | Canonical signing, discovery, database RPC and local endpoints. |
| [docs/architecture.md](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/docs/architecture.md>) | Original complete architecture and five-phase roadmap with current status. |
| [docs/database-sync.md](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/docs/database-sync.md>) | Database setup, required cron, selections, retry, recovery and CLI. |
| [docs/developer.md](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/docs/developer.md>) | Service boundaries, permissions, persistence and completion hooks. |
| [docs/files.md](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/docs/files.md>) | Complete current file/path/responsibility index. |
| [docs/installation.md](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/docs/installation.md>) | Installation, identity, private pairing and foundational commands. |
| [docs/phase-2.md](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/docs/phase-2.md>) | Refined database implementation brief and engineering constraints. |
| [docs/server-configuration.md](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/docs/server-configuration.md>) | Hosting TLS, proxies, storage, keys and worker requirements. |
| [docs/testing.md](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/docs/testing.md>) | 69 executed checks, test harness and outstanding acceptance gates. |
| [docs/troubleshooting.md](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/docs/troubleshooting.md>) | Operational failure symptoms and recovery guidance. |
| [includes/class-auth.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-auth.php>) | HTTPS HMAC verification, replay claims and signed RPC responses. |
| [includes/class-cli.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-cli.php>) | Identity, credential, connection and database WP-CLI adapters. |
| [includes/class-connections.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-connections.php>) | Per-user pairing, public-host policy and signed outbound transport. |
| [includes/class-credentials.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-credentials.php>) | Peer-bound issuance, explicit scopes, expiry, revocation and rotation. |
| [includes/class-crypto.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-crypto.php>) | Authenticated encryption and canonical HMAC signatures. |
| [includes/class-database.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-database.php>) | Schema/capacity checks, bounded keyset pages and binary-safe row writes. |
| [includes/class-db-api.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-db-api.php>) | Read/write scoped database RPC operations. |
| [includes/class-db-export.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-db-export.php>) | Bounded logical exports, source hash verification and expiry. |
| [includes/class-db-import.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-db-import.php>) | Destination plans, staging, verified backups, atomic cutover and reversal. |
| [includes/class-db-maintenance.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-db-maintenance.php>) | Owned expiring maintenance files and restricted cron continuation. |
| [includes/class-db-restore.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-db-restore.php>) | Stage an existing restore point while retaining current tables. |
| [includes/class-db-store.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-db-store.php>) | Durable jobs, encrypted chunks, ownership and exclusive locks. |
| [includes/class-db-sync.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-db-sync.php>) | Initiator-driven Push/Pull preparation, approval, transfer and apply. |
| [includes/class-db-worker.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-db-worker.php>) | Bounded workers, cancel, transport resume and explicit recovery. |
| [includes/class-identity.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-identity.php>) | Project/site identities, environment detection and clone reset. |
| [includes/class-logger.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-logger.php>) | Structured allowlisted audit events without secret payloads. |
| [includes/class-permissions.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-permissions.php>) | Explicit capabilities, optional roles and local REST authorization. |
| [includes/class-plugin.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-plugin.php>) | Activation, upgrades, service wiring and cron lifecycle. |
| [includes/class-policy.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-policy.php>) | Route matrix, retention settings and authorization policy. |
| [includes/class-private-file.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-private-file.php>) | Exclusive private credential exchange outside known web roots. |
| [includes/class-rest-api.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-rest-api.php>) | Separate signed remote and session-protected local endpoints. |
| [includes/class-schema.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-schema.php>) | Nine prefixed tables, version-2 migrations and bounded cleanup. |
| [includes/class-search-replace.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-search-replace.php>) | Serialization-aware byte parser, URL and prefix-key conversion. |
| [README.md](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/README.md>) | Current release features, setup, limits, verification and changelog. |
| [readme.txt](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/readme.txt>) | WordPress distribution metadata and concise installation guidance. |
| [tests/database-transport.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/tests/database-transport.php>) | Signed scopes, ownership, Push/Pull and lost-response retry tests. |
| [tests/phase-2.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/tests/phase-2.php>) | Database fixtures, staged cutover, failure recovery, options and restoration tests. |
| [tests/run.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/tests/run.php>) | Disposable real WordPress/MySQL harness, foundation suite and safe teardown. |
| [uninstall.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/uninstall.php>) | Default retention; explicit deletion of WES state, snapshots and capabilities. |
| [wordpress-environment-sync.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/wordpress-environment-sync.php>) | Plugin metadata, version, autoloader and activation hooks. |

| [includes/class-local-transport.php](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/includes/class-local-transport.php>) | Opt-in Local-only HTTPS requests pinned to loopback with verified certificates. |

| [docs/local-setup.md](<C:/Users/M.wasif/Local Sites/my-test-site/app/public/wp-content/plugins/wordpress-environment-sync/docs/local-setup.md>) | Local workstation setup, worker behavior and cPanel migration boundaries. |

Total: 47 files.
