# Troubleshooting

| Symptom | Check / action |
| --- | --- |
| Activation refuses | Single-site WordPress, PHP 8.1+, OpenSSL AES-256-GCM, and DB CREATE/ALTER/INDEX permissions. |
| Current environment says Production locally | Explicitly configure `WP_ENVIRONMENT_TYPE`; WordPress's default is Production. |
| Project mismatch | Set the same Project ID on both installations before issuing keys. Disconnect connections and revoke active credentials before changing a project. |
| The site URL changed | Reset identity in Settings, then re-pair. Preserve the shared Project ID; use a unique new Site ID. Revoke the old peer's credentials on remote installations. |
| Private file cannot be created | Use a new filename, existing private directory outside all web roots, and filesystem permissions for the PHP service account. Do not loosen permissions on a public directory. |
| Credential file import fails | Correct peer Site ID, environment, shared project and protocol; current expiry; valid JSON; maximum 16 KB; private file permissions. |
| Connection test fails | Exact canonical HTTPS URL and port 443; valid certificate; public IPv4 receiver; matching identities; unexpired/unrevoked key; user still has `wes_view`; clocks within 90 seconds; proxy preserves all signing headers. |
| Connection fails after token regeneration | Transfer and reimport the new private credential file on the initiator. The previous key is deliberately revoked. |
| Connection fails after salt rotation | Restore the previous independent encryption key if configured, or revoke/reissue/reimport credentials. Do not disable authenticated decryption. |
| Connection works with one user but is absent for another | Outbound credentials belong to the importing WordPress user. Each developer imports their own connection. |
| REST admin route returns 403 | A signed-in user, valid `X-WP-Nonce` and specific WES capability are all required. Remote tokens cannot administer local connections. |
| Signed request returns 401 | Check protocol metadata, nonce uniqueness, expiry, user permissions, peer binding, TLS and rate limiting. Errors intentionally do not disclose whether a key exists. |
| More than 120 requests/minute are denied | The limit is per direct network address; proxies can aggregate clients. Wait for the next minute and review your upstream rate policy. |
| Logs or expired nonces accumulate | Ensure WordPress cron runs; hourly cleanup is bounded, so a backlog takes multiple runs. |
| Database Sync or Backups menu is missing | Upgrade to 0.2.4 and check wes_manage_connections / wes_rollback capabilities. Database scopes must be explicitly issued. |
| Local machine cannot be reached from Staging | Local may still initiate HTTPS discovery of Staging. Future pull/push jobs are designed to be driven from Local without public callbacks. |

Connection tests record only safe status summaries. Use normal hosting TLS/DNS diagnostics for transport failures; do not enable request logging that records private credential files or server encryption keys. A successful discovery test is not a deployment readiness certification.

## Database jobs (0.2.4)

- **Old credential refuses database actions:** issue/import database_read for Pull or database_write for Push. Rotation preserves existing scopes.
- **Job stalls during maintenance:** verify external server cron, PHP extensions and its DB connection. Normal web-triggered cron cannot reliably start then; follow [worker setup](database-sync.md).
- **Another job owns the destination:** inspect it on the destination as an administrator. Resume/cancel before cutover or recover when indicated. Do not delete lock rows.
- **Schema/capacity refused:** check matching core/plugin schemas, engines, primary keys, foreign keys/triggers/generated columns and actual quota. Do not bypass validation.
- **recovery_required:** stop/drain writers again, preserve backup tables and use destination Recover database with its exact typed confirmation. See [recovery](database-sync.md).
- **Unsupported data:** prepare a supported selection or implement a tested adapter. Uppercase suffixes are refused on all hosts to protect case-insensitive databases.
- **Expired snapshot:** prepare a new export after 24 hours. Restore points are separate and do not expire automatically.
- **Completed with an attention message:** database validation committed; inspect completion hooks or temporary-table cleanup. Hook errors cannot reverse a committed import.
