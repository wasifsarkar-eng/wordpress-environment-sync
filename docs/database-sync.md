# Database sync operations — 0.2.4

## Prerequisites

Use disposable Local/Staging installations for acceptance. Both peers must run this database release with matching core/plugin schemas. Supported: existing compatible InnoDB tables, primary keys, MySQL 8.0+ or MariaDB 10.6.1+. Foreign keys, triggers, generated columns and views are refused. Use lowercase suffixes without the WordPress prefix.

The site database account needs SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP and INDEX within its own database. Metadata inspection and connection-scoped `GET_LOCK` must work. Server-wide administration is unnecessary. Restore points require additional database capacity.

The space gate estimates four times the sum of encoded incoming bytes and selected destination table storage, plus 16 MiB. This is an estimate, not a reservation or guarantee. If PHP cannot inspect the actual database volume, set `WES_DATABASE_FREE_BYTES` using the host-confirmed available quota and keep it current. `WES_DATABASE_MAX_BYTES` sets the encoded export budget (default 536870912); larger budgets do not remove per-row/batch limits.

## Required server worker

Configure external cron on both installations. A conventional Linux host can use a site-owner crontab:

```cron
* * * * * /usr/bin/php /absolute/wordpress/wp-cron.php >/dev/null 2>&1
```

Use the actual site's PHP binary, extensions, database environment and path. A host scheduler invoking `wp-cron.php` also works. Windows Local needs an equivalent scheduled worker or repeated manual CLI work while testing. With reliable external scheduling, `DISABLE_WP_CRON=true` avoids traffic-triggered spawning.

Jobs schedule bounded batches five seconds apart; a once-per-minute scheduler advances at its own cadence. Large transfers can require a more frequent managed worker. Maintenance blocks normal WordPress requests before plugins load, so traffic-triggered WP-Cron cannot reliably spawn workers then.

The owned maintenance file permits cron and WP-CLI. During maintenance WES filters the normal ready-cron queue to WES workers. Do not run unrelated CLI writes. Drain in-flight requests/queue jobs and stop external database writers; WordPress maintenance cannot stop them.

## Connect and prepare

The initiator drives both directions. For Local → Staging Push, issue a credential on Staging bound to Local's Site ID/environment with `database_write`. For Staging/Production → Local Pull, issue `database_read` on the source. Production refuses database-write scopes.

Discovery keys stay discovery-only. Rotation preserves scopes: issue and import a new key to add database authority. Use private credential exchange and Test connection before transferring.

1. In Database Sync choose **Push** (this site → peer) or **Pull** (peer → this site).
2. Select **Content**, **Configuration**, or 1–32 explicit table suffixes. Content selects posts, postmeta, comments, commentmeta, terms, termmeta, term_taxonomy and term_relationships. Configuration selects options. Select related tables together.
3. Stop source editing and writers, then prepare. A second hash pass detects changes during each table's export; this is not a cross-table transactional snapshot.
4. Review source, destination, row counts, URLs and protection/author rules. This is a destination plan, not a row-by-row diff. Exports expire after 24 hours.
5. Stop/drain destination writers, verify server cron, type `IMPORT DATABASE` and apply.

Content tables are replaced as a group, not row-merged. Users/usermeta are excluded. Post authors map to the receiving job owner and comment user IDs become zero. Custom user references need an application-specific adapter.

Source and destination independently enforce allowed/protected option keys. Credential-like names, site URLs, roles, active plugins/theme, cron and WES state cannot be enabled. All other destination keys are merged back. Inspect generic plugin settings before allowlisting: key-name protection is not a secret scanner.

Serialized object properties/references are parsed without instantiating classes. Custom `Serializable` payloads, malformed serialization and unsupported schema stop the import. Source table prefixes map to the destination, with prefix-key conversion for transferred options; user metadata is never transferred.

## Monitor, retry and restore

The initiator lists its coordinator job; administrators with settings and connection capabilities can inspect incoming import jobs on the destination. Other users see their own local jobs. Browser polling accelerates progress while available; server cron continues during maintenance. HTTP 503 from an applying destination is expected.

Use **Retry from saved transfer checkpoint** after a transport failure. A lost chunk acknowledgement can be retried with the same sequence/checksum. Expired exports, changed source data, schema errors or revoked access need correction or a new job. Once an import starts, inspect/cancel its destination job before abandoning the initiator. Never delete lock rows to force concurrency.

On the destination, **Backups** lists retained prior tables. Stop writers, keep cron running and type `RESTORE DATABASE`. Restoration stages the snapshot and backs up the current selected tables before another atomic swap. Current URLs, access configuration and WES state remain local.

Before cutover, failure leaves live tables untouched. After cutover, validation failure attempts atomic reversal and retains failed imported tables. A restart recognizes an already-committed RENAME checkpoint and continues validation.

Expired maintenance after cutover enters `recovery_required` and retains the job lock. WordPress maintenance expires after ten minutes; it is not a permanent write fence. Stop/drain writers again, choose **Recover database**, confirm stopped writers and enter `RECOVER DATABASE`. It renews only the owned maintenance file, restores preceding tables and retains displaced data.

If recovery still fails, preserve all tables and have the database administrator inspect schema, privileges and capacity. Recovery cannot repair missing backup tables or storage corruption.

## WP-CLI

Every command needs `--user=<authorized-local-user>`. Substitute actual job IDs (`db_` plus 32 hexadecimal characters):

```sh
wp wes database prepare 12 --direction=push --mode=selected --tables=posts,postmeta --user=admin
wp wes database jobs --user=admin
wp wes database work JOB_ID --user=admin
wp wes database approve JOB_ID --hash=PLAN_HASH --confirm="IMPORT DATABASE" --writers-stopped --user=admin
wp wes database resume JOB_ID --user=admin
wp wes database backups --user=admin
wp wes database restore BACKUP_ID --confirm="RESTORE DATABASE" --user=admin
wp wes database recover JOB_ID --confirm="RECOVER DATABASE" --writers-stopped --user=admin
```

`work` advances one bounded batch; repeat it or run cron until terminal. `database cancel JOB_ID` is for pre-cutover cancellation. `credentials issue` accepts `--database-read` and `--database-write`; secrets still go only to its private output file.

## Storage and lifecycle

Schema version 2 adds `wes_db_jobs`, `wes_db_chunks`, `wes_db_backups` and `wes_db_locks` after the site's prefix. Reserved `wes_t_<hash>_<index>{s,b,r,f}` tables hold staged rows, backup verification copies, previous live tables or failed imports. Database backups are not separately encrypted.

Encrypted chunk contexts bind job/table/sequence. Exports expire after 24 hours; hourly cleanup handles at most ten eligible jobs and 100 chunks per job. Restore points and abandoned staging tables are retained; automatic backup retention/delete UI is not implemented. Monitor quota and keep independent host backups.

Complete/recover active jobs before deactivation. Default uninstall retains data. Explicit destructive uninstall (`WES_DELETE_DATA_ON_UNINSTALL=true`) removes reserved snapshot/staging tables and metadata. Private exchange files remain operator-managed.

Files, cache/CDN invalidation, rewrite-rule refresh, commerce-aware merging, production promotion and disaster recovery are outside this milestone. Review permalink/content behavior after configuration imports and use WordPress permalink settings/cache tools as needed.

