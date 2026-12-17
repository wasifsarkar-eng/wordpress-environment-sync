# Developer guide

## Boundaries

The bootstrap installs a narrow `WES\` class loader. `Plugin` wires services without side effects to content. `Schema` owns trusted table names and migrations. `Identity`, `Permissions`, `Policy`, `Credentials`, and `Connections` are the application services. `Crypto` is independent of transport. `Auth` verifies signed discovery and explicitly scoped database RPC. `Rest_API`, `CLI` and `Admin` adapt transport inputs to the same services.

Do not create active skeleton endpoints for later milestones. Only the scoped `/database` RPC enables database writes, with non-production destination policy. File/production APIs remain unavailable. Do not use a role name as an authorization shortcut or let a signed remote request set the global current WordPress user.

## Capabilities

| Capability | Administrator / Lead | Developer |
| --- | --- | --- |
| `wes_view` | Yes | Yes |
| `wes_pull` | Yes | Yes |
| `wes_push_staging` | Yes | Yes |
| `wes_push_production` | Yes | No |
| `wes_manage_connections` | Yes | No |
| `wes_manage_settings` | Yes | No |
| `wes_rollback` | Yes | No |
| `wes_rollback_production` | Yes | No |

Database capabilities authorize implemented operations; production-write capabilities remain reserved. Capability grants occur at initial activation; removed administrator permissions are not automatically restored on reactivation or page loads. Roles are created without assigning them to existing users. Credential managers are trusted to issue/revoke credentials for local users. Database scopes are explicit; original keys remain discovery-only. Initiating a workflow needs connection management plus the corresponding Pull/Push capability. Incoming work checks the receiving user's capability and credential on every batch.

## Persistence

Use fixed table identifiers from `Schema::table()`, prepared values, and explicit wpdb formats. WordPress's global field-type map treats a field called `site_id` as an integer, so storing WES's string Site ID requires an explicit `%s`. Never rely on the default wpdb type map for custom identities.

`Schema::VERSION` changes only for schema migrations, while the plugin version changes for every release/change set. `dbDelta` is followed by required-column verification. Options are non-autoloaded. Credential envelopes use separate associated-data contexts: `credential:<key-id>` and `connection:<peer-site-id>:<local-owner-id>`.

Audit events use fixed names and allowlisted context values. Authorization intent is recorded before identity/credential/configuration mutations so unavailable audit storage prevents those operations. Connection completion/failure events represent the result and share one operation ID. Events such as `credential_created` and `connection_saved` are intent records and can precede a later filesystem/database failure; they alone are not proof that a credential or connection exists. Later deployment event records must explicitly distinguish intent from committed state.

No route allows audit record editing. Configured retention and an explicitly authorized uninstall may delete records. A WordPress/database administrator can still modify database tables directly; external immutable audit replication is outside this release.

## Release and test discipline

Keep header version, `WES_VERSION`, readme stable tag and changelog synchronized; author is Muhammad Wasif. Run PHP lint and the integration suite after changes to authentication, persistence or permissions. Complete each milestone's manual acceptance checklist before enabling its operations. Production deployability requires real multi-host tests, crash/recovery injection, storage and load tests, and a security review of the transfer implementation.

## Database modules and hooks

`Database` implements identifiers/schema checks and bounded row encoding. `Search_Replace` parses serialization without PHP object creation. `Db_Store` persists jobs, chunks and locks; `Db_Export`, `Db_Import`, `Db_Restore`, `Db_Worker`, `Db_Maintenance`, `Db_Sync` and `Db_API` implement the documented workflow. Database jobs use explicit actor records, never a global user inherited from cron.

`wes_after_database_import($job_id)` runs only after committed validation, including successful restores. `wes_after_rollback($job_id)` also runs on a successful explicit restore. A thrown completion hook records an administrator-attention message and cannot undo the committed database. Hooks are in-process notifications, not guaranteed exactly-once durable delivery across process crashes.

## Future modules and hooks

The planned `wes_before_deployment`, `wes_after_deployment`, `wes_before_database_export`, `wes_after_database_import`, `wes_file_exclusions`, `wes_protected_options`, `wes_before_production_deployment`, and `wes_after_rollback` hooks will be added with their owning services. Only the two completion hooks described above are currently emitted; remaining hooks await their owning milestones. Cache integrations should attach to successful completion hooks and remain optional. Plugins may use WordPress's role/capability APIs to grant granular WES rights today.

File safety must validate decoded normalized relative paths, approved roots, symlink/reparse points, archive entry types, duplicate/case-colliding names, decompression limits and checksums before any write. Database import must handle serialized data without invoking class constructors, preserve references/types or refuse unsupported values, and remap table prefixes plus prefix-bearing metadata. These require dedicated tests when introduced; passing the foundation suite does not cover them.
